<?php

declare(strict_types=1);

namespace App\Filament\App\Pages\Tenancy;

use App\Actions\Masters\CompanyActions;
use App\Filament\App\Support\CompanyFields;
use App\Filament\Concerns\RunsDomainActions;
use App\Models\Company;
use App\Models\Voucher;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

/** Company details + settings (modules 03, 20; T-102). */
class EditCompany extends EditTenantProfile
{
    use RunsDomainActions;

    public static function getLabel(): string
    {
        return 'Company & settings';
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make()->tabs([
                Tab::make('Company')->schema(CompanyFields::details(creating: false)),
                Tab::make('Invoice & GST settings')->schema(CompanyFields::settings()),
                Tab::make('Logo')->schema([
                    Section::make()->schema([
                        FileUpload::make('logo_upload')->label('Logo (PNG/JPG/WEBP, max 1 MB)')->image()->disk('local')
                            ->directory('tmp-uploads')->maxSize((int) config('billing.logo_max_kb'))->dehydrated(true),
                        FileUpload::make('signature_upload')->label('Signature image')->image()->disk('local')
                            ->directory('tmp-uploads')->maxSize((int) config('billing.logo_max_kb'))->dehydrated(true),
                    ]),
                ]),
            ])->persistTabInQueryString(),
        ]);
    }

    /** Same rule as the app: a company can be deleted only while it has no vouchers (CompanyActions::delete). */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('deleteCompany')->label('Delete company')->color('danger')->icon('heroicon-o-trash')
                ->visible(fn () => ! Voucher::withoutGlobalScopes()->where('company_id', $this->tenant->getKey())->exists())
                ->requiresConfirmation()
                ->modalHeading('Delete this company?')
                ->modalDescription('This removes the company with its ledgers, products and settings. It has no vouchers yet. This cannot be undone.')
                ->modalSubmitActionLabel('Delete company')
                ->action(function () {
                    /** @var Company $company */
                    $company = $this->tenant;
                    $this->domain(fn () => app(CompanyActions::class)->delete($company));

                    $this->redirect(url(Filament::getPanel('app')->getPath()));
                }),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['settings'] = array_merge(config('billing.default_settings'), $data['settings'] ?? []);

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Company $record */
        $actions = app(CompanyActions::class);
        $settings = $data['settings'] ?? [];
        $uploads = ['logo_path' => $data['logo_upload'] ?? null, 'signature_path' => $data['signature_upload'] ?? null, 'invoice_qr_path' => $data['qr_upload'] ?? null];
        $removeQr = (bool) ($data['remove_qr'] ?? false);
        unset($data['settings'], $data['logo_upload'], $data['signature_upload'], $data['qr_upload'], $data['remove_qr']);

        return $this->domain(function () use ($actions, $record, $data, $settings, $uploads, $removeQr) {
            $record = $actions->update($record, $data);
            $record = $actions->updateSettings($record, $settings);
            if ($removeQr) {
                $record = $actions->removeImage($record, 'invoice_qr_path');
            }
            foreach ($uploads as $field => $tmp) {
                if (is_string($tmp) && $tmp !== '') {
                    $record = $actions->storeLocalFile($record, $tmp, $field);
                }
            }

            return $record;
        });
    }
}
