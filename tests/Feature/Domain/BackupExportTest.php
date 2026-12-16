<?php

declare(strict_types=1);

use App\Domain\Backup\TableSheet;
use App\Filament\App\Pages\BackupExport;
use App\Jobs\BuildCompanyBackup;
use App\Models\Export;
use App\Models\Ledger;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** Company data ZIP (module 20): the app's Backup & export button and the web Tools → Backup & export page. */
beforeEach(function () {
    Storage::fake('local');
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
});

function runBackupJob(int $exportId): void
{
    app()->call([new BuildCompanyBackup($exportId), 'handle']);
}

it('builds the ZIP from the app and gives a 24 hour signed link', function () {
    Queue::fake();
    Sanctum::actingAs($this->user);
    $this->party('=HYPERLINK("http://x")');
    $this->product('Bolt', '18', '10', '50');

    $id = $this->postJson('/api/v1/companies/'.$this->company->id.'/backup-export')
        ->assertStatus(202)
        ->assertJsonPath('data.status', 'pending')
        ->json('data.export_id');
    Queue::assertPushed(BuildCompanyBackup::class);

    // A second tap while it is being built returns the same export.
    $this->postJson('/api/v1/companies/'.$this->company->id.'/backup-export')->assertJsonPath('data.export_id', $id);

    runBackupJob($id);

    $url = $this->getJson('/api/v1/exports/'.$id)
        ->assertOk()
        ->assertJsonPath('data.status', 'done')
        ->json('data.url');
    expect($url)->toContain('signature=');

    $export = Export::query()->findOrFail($id);
    $zip = new ZipArchive;
    expect($zip->open(Storage::disk('local')->path((string) $export->file_path)))->toBeTrue();
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }
    $summary = json_decode((string) $zip->getFromName('company.json'), true);
    $zip->close();

    expect($names)->toContain('ledgers.xlsx', 'products.xlsx', 'vouchers.xlsx', 'voucher-lines.xlsx', 'ledger-entries.xlsx', 'company.json', 'README.txt')
        ->and($summary['company']['name'])->toBe('ABC Traders')
        ->and($summary['rows']['products'])->toBe(1)
        ->and($summary['rows']['ledgers'])->toBe(Ledger::query()->count());

    $this->get($url)->assertOk()->assertDownload();
    $this->get(route('export.download', ['export' => $id]))->assertForbidden();
});

it('keeps text that looks like a formula as text in the sheets', function () {
    $sheet = new TableSheet(DB::table('ledgers'), ['name', 'opening_balance']);

    expect($sheet->map((object) ['name' => '=cmd|calc', 'opening_balance' => '-25.00']))->toBe(["'=cmd|calc", '-25.00']);
});

it('does not show another account\'s export', function () {
    Queue::fake();
    Sanctum::actingAs($this->user);
    $id = $this->postJson('/api/v1/companies/'.$this->company->id.'/backup-export')->json('data.export_id');

    $stranger = $this->makeUser();
    Sanctum::actingAs($stranger);
    $this->getJson('/api/v1/exports/'.$id)->assertNotFound();
});

it('removes the file once the link has expired', function () {
    Queue::fake();
    Sanctum::actingAs($this->user);
    $id = $this->postJson('/api/v1/companies/'.$this->company->id.'/backup-export')->json('data.export_id');
    runBackupJob($id);
    $export = Export::query()->findOrFail($id);
    $export->update(['expires_at' => now()->subMinute()]);

    $this->getJson('/api/v1/exports/'.$id)->assertJsonPath('data.status', 'expired')->assertJsonPath('data.url', null);

    $this->artisan('model:prune', ['--model' => [Export::class]])->assertSuccessful();

    expect(Export::withoutGlobalScopes()->find($id))->toBeNull()
        ->and(Storage::disk('local')->exists((string) $export->file_path))->toBeFalse();
});

it('starts a download from the web page', function () {
    Queue::fake();
    /** @var User $user */
    $user = $this->user;
    $this->actingAs($user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);

    Livewire::test(BackupExport::class)->assertOk()->callAction('export');

    expect(Export::query()->where('type', Export::TYPE_COMPANY_BACKUP)->count())->toBe(1);
    Queue::assertPushed(BuildCompanyBackup::class);
});
