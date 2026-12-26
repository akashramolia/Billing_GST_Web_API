<?php

declare(strict_types=1);

namespace App\Actions\Masters;

use App\Domain\Accounting\Audit;
use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\GstinValidator;
use App\Enums\PartyType;
use App\Models\AccountGroup;
use App\Models\Ledger;
use App\Models\State;
use Illuminate\Support\Facades\DB;

/** Ledger master + client/supplier masters (modules 05, 06). */
final class LedgerActions
{
    /** @param array<string, mixed> $data */
    public function save(array $data, ?Ledger $ledger = null, ?PartyType $partyType = null): Ledger
    {
        $ledger ??= new Ledger;
        $before = $ledger->exists ? Audit::snapshot($ledger) : null;

        // Empty optional fields arrive as null from the app/web; these columns have defaults.
        if (array_key_exists('opening_balance', $data) && ($data['opening_balance'] === null || $data['opening_balance'] === '')) {
            $data['opening_balance'] = '0';
        }
        foreach (['opening_type', 'maintain_bill_by_bill', 'is_active'] as $k) {
            if (array_key_exists($k, $data) && $data[$k] === null) {
                unset($data[$k]);
            }
        }

        if ($partyType !== null) {
            $data['party_type'] = $partyType->value;
            $data['group_id'] ??= $ledger->group_id ?? AccountGroup::idForKey($partyType === PartyType::Customer ? 'sundry_debtors' : 'sundry_creditors');
            $data['maintain_bill_by_bill'] ??= $ledger->exists ? $ledger->maintain_bill_by_bill : true;
            $data['opening_type'] ??= $ledger->exists ? $ledger->opening_type?->value : ($partyType === PartyType::Customer ? 'dr' : 'cr');
            $data['gst_applicable'] = ! empty($data['gstin']);
        }

        $group = AccountGroup::query()->find($data['group_id'] ?? $ledger->group_id);
        if ($group === null) {
            throw new DomainException('Choose a valid group.', 'VALIDATION_FAILED', ['group_id' => ['Choose a valid group.']]);
        }
        if ($ledger->is_system && $ledger->group_id !== $group->id) {
            throw new DomainException('System ledgers cannot be moved to another group.', 'VALIDATION_FAILED');
        }

        $data['gstin'] = GstinValidator::normalize($data['gstin'] ?? null);
        if (! empty($data['gstin'])) {
            $stateCode = isset($data['state_id']) ? State::query()->whereKey($data['state_id'])->value('gst_code') : null;
            $errors = GstinValidator::errors($data['gstin'], $stateCode);
            if ($errors !== []) {
                throw new DomainException($errors[0], 'VALIDATION_FAILED', ['gstin' => $errors]);
            }
            if (empty($data['pan'])) {
                $data['pan'] = GstinValidator::panFrom($data['gstin']);
            }
        }
        if (! empty($data['pan'])) {
            $data['pan'] = strtoupper((string) $data['pan']);
        }
        if (! empty($data['ifsc'])) {
            $data['ifsc'] = strtoupper((string) $data['ifsc']);
            if (! preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $data['ifsc'])) {
                throw new DomainException('IFSC code is invalid.', 'VALIDATION_FAILED', ['ifsc' => ['IFSC code is invalid.']]);
            }
        }

        $duplicate = Ledger::withTrashed()->where('name', $data['name'] ?? $ledger->name)->when($ledger->exists, fn ($q) => $q->whereKeyNot($ledger->id))->exists();
        if ($duplicate) {
            throw new DomainException('A ledger with this name already exists.', 'VALIDATION_FAILED', ['name' => ['A ledger with this name already exists.']]);
        }

        unset($data['is_system'], $data['system_key'], $data['company_id']);
        if (array_key_exists('whatsapp_opt_in', $data)) {
            $data['whatsapp_opt_in'] = (bool) $data['whatsapp_opt_in']; // module 33; null from a form means no
        }
        $ledger->fill(array_intersect_key($data, array_flip($ledger->getFillable())));
        $ledger->save();
        Audit::saved($ledger, $before);

        return $ledger;
    }

    public function delete(Ledger $ledger): void
    {
        if ($ledger->is_system) {
            throw new DomainException('System ledgers cannot be deleted.', 'LEDGER_IN_USE');
        }
        if ($ledger->isUsed()) {
            throw new DomainException('Ledger has transactions; deactivate it instead.', 'LEDGER_IN_USE');
        }
        DB::transaction(function () use ($ledger): void {
            Audit::deleted($ledger);
            $ledger->forceDelete();
        });
    }
}
