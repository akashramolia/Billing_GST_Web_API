<?php

declare(strict_types=1);

namespace App\Actions\Masters;

use App\Domain\Accounting\Audit;
use App\Domain\Accounting\CompanyProvisioner;
use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\GstinValidator;
use App\Domain\Saas\PlanGate;
use App\Models\Account;
use App\Models\Company;
use App\Models\State;
use App\Models\Voucher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Company master (module 03). */
final class CompanyActions
{
    public function __construct(private readonly CompanyProvisioner $provisioner, private readonly PlanGate $gate) {}

    /** @param array<string, mixed> $data */
    public function create(Account $account, array $data): Company
    {
        if (! $this->gate->allows($account, 'create_company')) {
            throw new DomainException('Your plan does not allow more companies.', 'PLAN_LIMIT');
        }

        $data = $this->clean($data);
        $this->requireGstinIfRegistered($data, null);

        return $this->provisioner->create($account, $data);
    }

    /** @param array<string, mixed> $data */
    public function update(Company $company, array $data): Company
    {
        // Partial updates (API PUT with only some fields) keep the other identity fields.
        $data = $this->clean(array_merge($company->only(['name', 'state_id', 'gstin', 'pan']), $data));
        unset($data['books_begin_date']);
        $this->requireGstinIfRegistered($data, $company);
        if (isset($data['settings'])) {
            $data['settings'] = array_merge($company->settings ?? [], array_intersect_key($data['settings'], config('billing.default_settings')));
        }
        $before = Audit::snapshot($company);
        $company->fill($data)->save();
        Audit::saved($company, $before);

        return $company;
    }

    /** @param array<string, mixed> $settings */
    public function updateSettings(Company $company, array $settings): Company
    {
        $before = Audit::snapshot($company);
        $company->settings = array_merge(config('billing.default_settings'), $company->settings ?? [], array_intersect_key($settings, config('billing.default_settings')));
        $company->save();
        Audit::saved($company, $before);

        return $company;
    }

    public function delete(Company $company): void
    {
        if (Voucher::withoutGlobalScopes()->where('company_id', $company->id)->exists()) {
            throw new DomainException('This company has vouchers. Deactivate it instead.', 'COMPANY_IN_USE');
        }
        // Masters reference each other with restrict keys (sub-groups, ledgers → groups, products → units,
        // opening stock → products), so a plain delete of the company row fails. Remove them in order.
        DB::transaction(function () use ($company): void {
            $id = $company->id;
            DB::table('stock_fifo_layers')->where('company_id', $id)->delete();
            DB::table('stock_movements')->where('company_id', $id)->delete();
            DB::table('products')->where('company_id', $id)->delete();
            DB::table('product_categories')->where('company_id', $id)->update(['parent_id' => null]);
            DB::table('product_categories')->where('company_id', $id)->delete();
            DB::table('units')->where('company_id', $id)->delete();
            DB::table('ledgers')->where('company_id', $id)->delete();
            DB::table('account_groups')->where('company_id', $id)->update(['parent_id' => null]);
            DB::table('account_groups')->where('company_id', $id)->delete();
            $company->forceDelete();
        });
        Storage::disk('local')->deleteDirectory('companies/'.$company->id);
    }

    public function storeLogo(Company $company, UploadedFile $file, string $field = 'logo_path'): Company
    {
        return $this->storeImage($company, (string) file_get_contents($file->getRealPath()), $field);
    }

    /** Web panel upload: a file Filament put on the local disk; it is re-encoded then removed. */
    public function storeLocalFile(Company $company, string $tmpPath, string $field = 'logo_path'): Company
    {
        if (! str_starts_with($tmpPath, 'tmp-uploads/') || ! Storage::disk('local')->exists($tmpPath)) {
            throw new DomainException('Upload failed. Please try again.', 'VALIDATION_FAILED');
        }
        $contents = (string) Storage::disk('local')->get($tmpPath);
        Storage::disk('local')->delete($tmpPath);

        return $this->storeImage($company, $contents, $field);
    }

    /** Remove an uploaded company image (T-075: invoice QR). */
    public function removeImage(Company $company, string $field): Company
    {
        if (! in_array($field, ['logo_path', 'signature_path', 'invoice_qr_path'], true)) {
            throw new \InvalidArgumentException('Unknown image field.');
        }
        if ($company->{$field}) {
            Storage::disk('local')->delete($company->{$field});
        }
        $company->{$field} = null;
        $company->save();

        return $company;
    }

    private function storeImage(Company $company, string $contents, string $field): Company
    {
        if (! in_array($field, ['logo_path', 'signature_path', 'invoice_qr_path'], true)) {
            throw new \InvalidArgumentException('Unknown image field.');
        }
        // Re-encode through GD to strip any payload (SECURITY §4).
        $image = @imagecreatefromstring($contents);
        if ($image === false) {
            throw new DomainException('Upload a PNG, JPG or WEBP image.', 'VALIDATION_FAILED', ['logo' => ['Upload a PNG, JPG or WEBP image.']]);
        }
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        $path = 'companies/'.$company->id.'/'.(['signature_path' => 'signature', 'invoice_qr_path' => 'qr'][$field] ?? 'logo').'-'.bin2hex(random_bytes(6)).'.png';
        Storage::disk('local')->put($path, $png);
        if ($company->{$field}) {
            Storage::disk('local')->delete($company->{$field});
        }
        $company->{$field} = $path;
        $company->save();

        return $company;
    }

    /**
     * A GST registered (regular) company needs a GSTIN (module 03). Checked when a company is
     * created or switched to regular, or when its GSTIN is removed. Older regular companies
     * saved without a GSTIN can still be edited until one of those happens.
     *
     * @param  array<string, mixed>  $data  cleaned data
     */
    private function requireGstinIfRegistered(array $data, ?Company $company): void
    {
        $type = $data['gst_registration_type'] ?? $company?->gst_registration_type;
        if ($type !== 'regular' || ! empty($data['gstin'])) {
            return;
        }
        $explicit = array_key_exists('gst_registration_type', $data);
        $turningOn = $company === null ? $explicit : ($explicit && $company->gst_registration_type !== 'regular');
        $removing = $company !== null && ! empty($company->gstin);
        if ($turningOn || $removing) {
            $message = 'Enter the GSTIN, or set GST registration to Unregistered.';

            throw new DomainException($message, 'VALIDATION_FAILED', ['gstin' => [$message]]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function clean(array $data): array
    {
        unset($data['account_id'], $data['slug'], $data['logo_path'], $data['signature_path']);
        $data['gstin'] = GstinValidator::normalize($data['gstin'] ?? null);
        if (! empty($data['gstin'])) {
            $code = State::query()->whereKey($data['state_id'] ?? 0)->value('gst_code');
            $errors = GstinValidator::errors($data['gstin'], $code);
            if ($errors !== []) {
                throw new DomainException($errors[0], 'VALIDATION_FAILED', ['gstin' => $errors]);
            }
            $data['pan'] = empty($data['pan']) ? GstinValidator::panFrom($data['gstin']) : strtoupper((string) $data['pan']);
        }

        return $data;
    }
}
