<?php

declare(strict_types=1);

namespace App\Domain\Accounting;

use App\Models\AccountGroup;
use App\Models\AccountRole;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\State;
use App\Models\Unit;
use App\Models\Voucher;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;
use Throwable;

/**
 * Readable history of a voucher or master (T-140, Akash 18 Dec): who did what and when, and for an
 * edit the fields that changed with their old and new values. Same output for the web History
 * modal and GET .../history (vouchers) or .../audit (masters).
 */
final class AuditTrail
{
    /** Columns that are bookkeeping, not something the user changed. */
    private const SKIP = [
        'id', 'company_id', 'account_id', 'user_id', 'created_at', 'updated_at', 'deleted_at', 'created_by', 'updated_by',
        'client_uuid', 'number_seq', 'series_id', 'financial_year_id', 'items', 'gst_applicable', 'is_system',
        'system_key', 'sort', 'cancelled_at', 'voucher_id', 'line_no', 'logo_path', 'signature_path', 'qr_path',
        'theme', 'last_login_at', 'email_verified_at', 'is_platform_admin', 'is_owner', 'removed_at',
    ];

    private const LABELS = [
        'account_role_id' => 'Role',
        'party_ledger_id' => 'Party', 'cash_bank_ledger_id' => 'Cash / bank', 'main_ledger_id' => 'Ledger',
        'group_id' => 'Group', 'parent_id' => 'Under', 'category_id' => 'Category', 'unit_id' => 'Unit',
        'state_id' => 'State', 'place_of_supply_state_id' => 'Place of supply', 'original_voucher_id' => 'Against voucher',
        'voucher_number' => 'Number', 'date' => 'Date', 'gstin' => 'GSTIN', 'pan' => 'PAN', 'ifsc' => 'IFSC',
        'hsn_sac' => 'HSN/SAC', 'gst_rate' => 'GST rate', 'is_interstate' => 'Inter-state', 'grand_total' => 'Total',
        'taxable_total' => 'Taxable value', 'cgst_total' => 'CGST', 'sgst_total' => 'SGST', 'igst_total' => 'IGST',
        'round_off' => 'Round off', 'billing_gstin' => 'Billing GSTIN', 'reference_no' => 'Reference no.',
        'cheque_no' => 'Cheque no.', 'account_no' => 'Account no.', 'is_active' => 'Active',
        'min_stock_alert' => 'Min stock alert', 'opening_qty' => 'Opening qty', 'opening_type' => 'Opening Dr/Cr',
        'maintain_bill_by_bill' => 'Bill-by-bill', 'rates_include_tax' => 'Rates include GST', 'template' => 'Invoice design',
    ];

    /** Foreign keys shown by name: column => [model, name column]. */
    private const REFS = [
        'party_ledger_id' => [Ledger::class, 'name'], 'cash_bank_ledger_id' => [Ledger::class, 'name'],
        'main_ledger_id' => [Ledger::class, 'name'], 'ledger_id' => [Ledger::class, 'name'],
        'group_id' => [AccountGroup::class, 'name'], 'category_id' => [ProductCategory::class, 'name'],
        'product_id' => [Product::class, 'name'], 'unit_id' => [Unit::class, 'code'],
        'state_id' => [State::class, 'name'], 'place_of_supply_state_id' => [State::class, 'name'],
        'original_voucher_id' => [Voucher::class, 'voucher_number'], 'account_role_id' => [AccountRole::class, 'name'],
    ];

    private const EVENTS = ['created' => 'Created', 'updated' => 'Edited', 'cancelled' => 'Cancelled', 'deleted' => 'Deleted',
        'month_locked' => 'Month locked', 'month_unlocked' => 'Month unlocked'];

    /** @var array<string, ?string> */
    private array $names = [];

    /**
     * Audit entries of a record, newest first.
     *
     * @return Collection<int, Activity>
     */
    public static function of(Model $model): Collection
    {
        return Activity::query()->where('subject_type', $model::class)->where('subject_id', $model->getKey())
            ->with('causer')->latest('id')->get();
    }

    /** @return list<array<string, mixed>> */
    public static function present(Model $model): array
    {
        $self = new self;

        return self::of($model)->map(fn (Activity $a) => $self->entry($a, $model))->values()->all();
    }

    /** @return array<string, mixed> */
    public function entry(Activity $a, ?Model $subject = null): array
    {
        $old = is_array($a->properties['old'] ?? null) ? $a->properties['old'] : null;
        $new = is_array($a->properties['attributes'] ?? null) ? $a->properties['attributes'] : null;
        $event = (string) ($a->event ?: $a->description);
        $changes = in_array($event, ['updated', 'cancelled'], true) && $old !== null && $new !== null ? $this->changes($old, $new) : [];
        $causer = $a->causer;

        return [
            'id' => $a->id,
            'event' => $event,
            'event_label' => self::EVENTS[$event] ?? ucfirst(str_replace('_', ' ', $event)),
            'user' => $causer?->getAttribute('name'),
            'user_id' => $causer?->getKey(),
            'at' => $a->created_at?->toIso8601String(),
            'ip' => $a->properties['ip'] ?? null,
            'summary' => $this->summary($event, $changes, $new),
            'changes' => $changes,
            // Raw snapshots, kept for older app builds.
            'old' => $old,
            'new' => $new,
        ];
    }

    /**
     * Field-by-field differences, with names for ids and voucher lines compared by position.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return list<array{field: string, label: string, from: ?string, to: ?string}>
     */
    public function changes(array $old, array $new): array
    {
        $out = [];
        $flatOld = self::flatten($old);
        $flatNew = self::flatten($new);
        foreach (array_unique(array_merge(array_keys($flatOld), array_keys($flatNew))) as $field) {
            $root = explode('.', $field)[0];
            if (in_array($root, self::SKIP, true) || ! array_key_exists($field, $flatNew)) {
                continue;
            }
            $from = $flatOld[$field] ?? null;
            $to = $flatNew[$field];
            if ($this->same($from, $to)) {
                continue;
            }
            $out[] = ['field' => $field, 'label' => self::label($field), 'from' => $this->show($field, $from), 'to' => $this->show($field, $to)];
        }
        if (isset($old['items'], $new['items']) && is_array($old['items']) && is_array($new['items'])) {
            array_push($out, ...$this->lineChanges(array_values($old['items']), array_values($new['items'])));
        }

        return $out;
    }

    /**
     * @param  list<mixed>  $old
     * @param  list<mixed>  $new
     * @return list<array{field: string, label: string, from: ?string, to: ?string}>
     */
    private function lineChanges(array $old, array $new): array
    {
        $out = [];
        for ($i = 0, $n = max(count($old), count($new)); $i < $n; $i++) {
            $from = is_array($old[$i] ?? null) ? $this->lineText($old[$i]) : null;
            $to = is_array($new[$i] ?? null) ? $this->lineText($new[$i]) : null;
            if ($from === $to) {
                continue;
            }
            $label = 'Line '.($i + 1).($from === null ? ' added' : ($to === null ? ' removed' : ''));
            $out[] = ['field' => 'items.'.$i, 'label' => $label, 'from' => $from, 'to' => $to];
        }

        return $out;
    }

    /** "Cement 50kg: 10 × 350.00 = 4,130.00" or "Cash: 500.00 Dr". @param array<string, mixed> $line */
    private function lineText(array $line): string
    {
        $name = null;
        if (! empty($line['product_id'])) {
            $name = $this->name('product_id', $line['product_id']);
        } elseif (! empty($line['ledger_id'])) {
            $name = $this->name('ledger_id', $line['ledger_id']);
        }
        $name ??= (string) ($line['description'] ?? 'Line');
        $qty = (string) ($line['qty'] ?? '0');
        if (is_numeric($qty) && ! Money::of($qty)->isZero()) {
            $qtyText = rtrim(rtrim(Money::str($qty, 3), '0'), '.');
            $text = "{$name}: {$qtyText} × ".Money::format((string) ($line['rate'] ?? '0'));
            if (! empty($line['discount_pct']) && ! Money::of((string) $line['discount_pct'])->isZero()) {
                $text .= ' less '.rtrim(rtrim((string) $line['discount_pct'], '0'), '.').'%';
            }
            if (! empty($line['gst_rate']) && ! Money::of((string) $line['gst_rate'])->isZero()) {
                $text .= ' + GST '.rtrim(rtrim((string) $line['gst_rate'], '0'), '.').'%';
            }

            return $text.' = '.Money::format((string) ($line['line_total'] ?? '0'));
        }
        $drCr = isset($line['dr_cr']) && is_string($line['dr_cr']) ? ' '.ucfirst($line['dr_cr']) : '';

        return "{$name}: ".Money::format((string) ($line['line_total'] ?? '0')).$drCr;
    }

    /** @param list<array<string, mixed>> $changes @param array<string, mixed>|null $new */
    private function summary(string $event, array $changes, ?array $new): string
    {
        return match ($event) {
            'created' => 'Created',
            'deleted' => 'Deleted',
            'month_locked' => ($new['month'] ?? 'Month').' locked',
            'month_unlocked' => ($new['month'] ?? 'Month').' unlocked',
            'cancelled' => 'Cancelled'.(! empty($new['cancel_reason']) ? ': '.$new['cancel_reason'] : ''),
            'updated' => match (count($changes)) {
                0 => 'Saved with no changes',
                1 => $changes[0]['label'].' changed',
                default => implode(', ', array_slice(array_map(fn ($c) => $c['label'], $changes), 0, 3)).(count($changes) > 3 ? ' and '.(count($changes) - 3).' more' : '').' changed',
            },
            default => ucfirst(str_replace('_', ' ', $event)),
        };
    }

    /**
     * Nested arrays (company settings) become "settings.key". @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function flatten(array $data, string $prefix = ''): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if ($k === 'items' && $prefix === '') {
                continue;
            }
            if (is_array($v) && $v !== [] && ! array_is_list($v)) {
                $out += self::flatten($v, $prefix.$k.'.');
            } else {
                $out[$prefix.$k] = $v;
            }
        }

        return $out;
    }

    private static function label(string $field): string
    {
        if (isset(self::LABELS[$field])) {
            return self::LABELS[$field];
        }
        $last = (string) preg_replace('/_id$/', '', str_contains($field, '.') ? substr($field, strrpos($field, '.') + 1) : $field);

        return ucfirst(str_replace('_', ' ', $last));
    }

    private function same(mixed $a, mixed $b): bool
    {
        if (($a === null || $a === '') && ($b === null || $b === '')) {
            return true;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return Money::of((string) $a)->isEqualTo(Money::of((string) $b));
        }
        if (is_bool($a) || is_bool($b)) {
            return (bool) $a === (bool) $b;
        }

        return self::scalar($a) === self::scalar($b);
    }

    private function show(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (isset(self::REFS[$field]) && is_numeric($value)) {
            return $this->name($field, $value) ?? '#'.$value;
        }
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}([T ][\d:.]+(Z|[+-]\d{2}:?\d{2})?)?$/', $value)) {
            try {
                $at = Carbon::parse($value)->setTimezone((string) config('app.timezone'));

                return $at->format($at->format('H:i:s') === '00:00:00' ? 'd-m-Y' : 'd-m-Y h:i A');
            } catch (Throwable) {
                return $value;
            }
        }

        $last = str_contains($field, '.') ? substr($field, strrpos($field, '.') + 1) : $field;
        if (is_numeric($value) && $last !== 'gst_rate' && preg_match('/(total|amount|rate|balance|limit|round_off)$/', $last)) {
            return Money::format((string) $value);
        }
        if (is_string($value) && preg_match('/^-?\d+\.\d{3,}$/', $value)) {
            // 100.0000 → 100.00, 1.2500 → 1.25, 0.125 stays.
            return (string) preg_replace('/(\.\d\d\d*?)0+$/', '$1', $value);
        }

        return self::scalar($value);
    }

    private function name(string $field, mixed $id): ?string
    {
        [$class, $column] = self::REFS[$field];
        $key = $class.':'.$id;
        if (! array_key_exists($key, $this->names)) {
            $query = $class::query();
            if (method_exists($class, 'bootSoftDeletes')) {
                $query->withTrashed();
            }
            $value = $query->whereKey($id)->value($column);
            $this->names[$key] = $value === null ? null : (string) $value;
        }

        return $this->names[$key];
    }

    private static function scalar(mixed $value): string
    {
        if (is_array($value)) {
            return implode(', ', array_map(fn ($v) => is_scalar($v) ? (string) $v : (string) json_encode($v), $value));
        }

        return is_scalar($value) ? (string) $value : (string) json_encode($value);
    }
}
