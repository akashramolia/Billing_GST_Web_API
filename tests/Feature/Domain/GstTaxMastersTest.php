<?php

declare(strict_types=1);

use App\Domain\Backup\CompanyBackup;
use App\Domain\Backup\CompanyRestore;
use App\Domain\Reports\ReportRegistry;
use App\Enums\VoucherType as T;
use App\Filament\App\Resources\GstRates\Pages\ManageGstRates;
use App\Filament\App\Resources\Products\Pages\EditProduct;
use App\Models\GstRate;
use App\Support\Tenancy\CurrentCompany;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** GST tax masters (T-246): each company's own GST rates, 40% included. */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    $this->base = '/api/v1/companies/'.$this->company->id;
});

it('starts with the usual rates and bills 40%', function () {
    expect(GstRate::options())->toBe([0 => '0%', 5 => '5%', 12 => '12%', 18 => '18%', 28 => '28%', 40 => '40%']);
    $car = $this->product('Car', '40', '5', '500');
    $v = $this->voucher(T::Sales, ['date' => '2026-12-01', 'party_ledger_id' => $this->party('A')->id, 'items' => [['product_id' => $car->id, 'qty' => '1', 'rate' => '1000']]]);
    expect($v->grand_total)->toBe('1400.00')->and($v->cgst_total)->toBe('200.00');
    $rows = collect(ReportRegistry::make('gst-rate-wise')->run([])[0])->keyBy('rate');
    expect($rows['40%']['total_gst'])->toBe('400.00')->and($rows->keys()->all())->toBe(['0%', '5%', '12%', '18%', '28%', '40%']);
});

it('adds, changes and guards rates over the API, per company', function () {
    Sanctum::actingAs($this->user);
    $party = $this->party('A');
    $gold = $this->product('Gold', '3', '50', '50');
    $sale = fn () => $this->postJson($this->base.'/sales-invoices', ['date' => '2026-12-01', 'party_ledger_id' => $party->id, 'items' => [['product_id' => $gold->id, 'qty' => '1', 'rate' => '100']]]);
    $sale()->assertUnprocessable();
    $id = $this->postJson($this->base.'/gst-rates', ['rate' => '3', 'name' => 'Gold'])->assertCreated()->assertJsonPath('data.rate', '3.00')->json('data.id');
    $sale()->assertCreated()->assertJsonPath('data.grand_total', '103.00');

    $this->postJson($this->base.'/gst-rates', ['rate' => '3.00'])->assertUnprocessable()->assertJsonPath('errors.rate.0', '3% is already in the list.');
    foreach (['101', '-1', '1.255', 'x'] as $bad) {
        $this->postJson($this->base.'/gst-rates', ['rate' => $bad])->assertUnprocessable();
    }
    $this->putJson($this->base.'/gst-rates/'.$id, ['rate' => '4'])->assertUnprocessable();
    $this->deleteJson($this->base.'/gst-rates/'.$id)->assertUnprocessable()->assertJsonPath('code', 'GST_RATE_IN_USE');
    $this->putJson($this->base.'/gst-rates/'.$id, ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
    $this->getJson($this->base.'/gst-rates?active=1')->assertOk()->assertJsonPath('meta.totals.count', 6);
    $sale()->assertCreated(); // an inactive rate still works for what already uses it

    $free = GstRate::query()->where('rate', '12')->sole()->id;
    $this->deleteJson($this->base.'/gst-rates/'.$free)->assertNoContent();

    $other = $this->makeUser();
    $theirs = $this->makeCompany($other);
    app(CurrentCompany::class)->set(null);
    Sanctum::actingAs($other);
    $this->getJson($this->base.'/gst-rates')->assertNotFound();
    $this->putJson('/api/v1/companies/'.$theirs->id.'/gst-rates/'.$id, ['name' => 'x'])->assertNotFound();
    $this->deleteJson('/api/v1/companies/'.$theirs->id.'/gst-rates/'.$id)->assertNotFound();
    $this->getJson('/api/v1/companies/'.$theirs->id.'/gst-rates')->assertJsonPath('meta.totals.count', 6);
});

it('works on the web, and an old product keeps its inactive rate in the form', function () {
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    $page = Livewire::test(ManageGstRates::class)->assertSee('GST tax masters')->assertSee('40%')
        ->callAction('create', ['rate' => '0.25', 'name' => 'Rough diamonds', 'is_active' => true])->assertHasNoActionErrors();
    $rate = GstRate::query()->where('rate', '0.25')->sole();
    $page->callTableAction('edit', $rate, ['rate' => '0.25', 'name' => 'Diamonds', 'is_active' => false]);
    expect($rate->fresh()->name)->toBe('Diamonds')->and($rate->fresh()->is_active)->toBeFalse()->and(GstRate::options())->not->toHaveKey('0.25');
    $stone = $this->product('Stone', '0.25');
    Livewire::test(EditProduct::class, ['record' => $stone->id])->assertFormSet(['gst_rate' => '0.25'])->call('save')->assertHasNoFormErrors();
    expect($stone->fresh()->gst_rate)->toBe('0.25');
    $page->callTableAction('delete', $rate);
    expect(GstRate::query()->whereKey($rate->id)->exists())->toBeTrue();
});

it('goes along in a backup', function () {
    Storage::fake('local');
    GstRate::query()->create(['rate' => '3', 'name' => 'Gold']);
    $new = app(CompanyRestore::class)->restore(Storage::disk('local')->path(app(CompanyBackup::class)->build($this->company)), $this->user, 'Copy');
    app(CurrentCompany::class)->runAs($new, fn () => expect(GstRate::query()->count())->toBe(7)->and(GstRate::query()->where('rate', '3')->sole()->name)->toBe('Gold'));
});
