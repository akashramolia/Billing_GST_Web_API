<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Actions\Backup\RestoreActions;
use App\Domain\Access\Permissions;
use App\Domain\Exceptions\DomainException;
use App\Filament\App\Support\LimitedPage;
use App\Filament\Support\Records;
use App\Models\Company;
use App\Models\Import;
use App\Models\User;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Url;
use UnitEnum;

/** Company restore (module 20, T-244): a backup ZIP becomes a new company beside the present ones. RestoreYear is the same page for a year. */
class RestoreCompany extends Page implements HasForms
{
    use InteractsWithForms;
    use LimitedPage;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?string $navigationParentItem = 'Data backup & restore';

    protected static ?string $navigationLabel = 'Company restore';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Company restore';

    protected static ?string $slug = 'restore';

    protected string $view = 'filament.app.pages.restore-company';

    /** @var array<string, mixed> */
    public array $data = [];

    #[Url(as: 'restore')]
    public ?int $importId = null;

    public string $name = '';

    public static function roleNeeds(): string
    {
        return Permissions::OWNER;
    }

    public function mount(): void
    {
        $this->getSchema('form')?->fill();
        $this->name = (string) ($this->getImport()->summary['name'] ?? '');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            FileUpload::make('file')->label('Backup file (.zip)')->required()->disk('local')->directory('tmp-uploads')
                ->storeFileNamesIn('file_name')
                ->acceptedFileTypes(['application/zip', 'application/x-zip-compressed', 'application/octet-stream', '.zip'])
                ->maxSize((int) config('billing.restore_max_kb'))
                ->helperText('The ZIP file you downloaded from Company backup or Yearly backup.'),
        ]);
    }

    public function check(RestoreActions $actions): void
    {
        $tmp = (string) ($this->getSchema('form')?->getState()['file'] ?? '');
        $path = 'imports/'.Records::company()->id.'/'.bin2hex(random_bytes(12)).'.zip';
        Storage::disk('local')->move($tmp, $path);
        $this->getSchema('form')?->fill();
        try {
            $import = $actions->check(Records::as(auth()->user(), User::class), $path);
            $this->importId = $import->id;
            $this->name = (string) $import->summary['name'];
        } catch (DomainException $e) {
            $this->importId = null;
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
        }
    }

    public function restore(RestoreActions $actions): void
    {
        $import = $this->getImport();
        if ($import === null) {
            return;
        }
        try {
            $actions->start($import, Records::as(auth()->user(), User::class), $this->name);
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }
    }

    public function another(): void
    {
        $this->reset('importId', 'name');
    }

    public function getImport(): ?Import
    {
        return $this->importId === null ? null : Import::query()->where('type', RestoreActions::TYPE)->find($this->importId);
    }

    /** Address of the new company, once it is there. */
    public function newCompanyUrl(Import $import): ?string
    {
        $company = Company::query()->where('account_id', Records::company()->account_id)->find($import->summary['company_id'] ?? 0);

        return $company === null ? null : Dashboard::getUrl(tenant: $company);
    }

    /** @return Collection<int, Import> */
    public function earlier(): Collection
    {
        return Import::query()->where('type', RestoreActions::TYPE)->where('status', '<>', RestoreActions::CHECKED)->latest('id')->limit(10)->get();
    }
}
