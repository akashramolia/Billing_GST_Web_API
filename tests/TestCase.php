<?php

declare(strict_types=1);

namespace Tests;

use App\Domain\Accounting\CompanyProvisioner;
use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherService;
use App\Domain\Inventory\FifoStockService;
use App\Domain\Saas\AccountProvisioner;
use App\Enums\VoucherType;
use App\Models\AccountGroup;
use App\Models\Company;
use App\Models\Ledger;
use App\Models\Plan;
use App\Models\Product;
use App\Models\State;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected bool $seed = true;

    protected function makeUser(?string $email = null): User
    {
        $user = app(AccountProvisioner::class)->register([
            'name' => 'Owner', 'business_name' => 'Biz', 'email' => $email ?? 'u'.uniqid().'@example.com', 'password' => 'password123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        // Every feature, no limits; what each plan allows is in PlansTest.
        $user->account?->update(['plan_id' => Plan::query()->where('code', 'ultimate')->value('id')]);

        return $user;
    }

    protected function makeCompany(User $user, string $stateCode = '24', array $attrs = []): Company
    {
        $company = app(CompanyProvisioner::class)->create($user->account, $attrs + [
            'name' => 'ABC Traders', 'state_id' => $this->state($stateCode), 'books_begin_date' => '2026-04-01',
        ]);
        app(CurrentCompany::class)->set($company);

        return $company;
    }

    protected function state(string $code): int
    {
        return (int) State::query()->where('gst_code', $code)->value('id');
    }

    protected function party(string $name, string $type = 'customer', string $stateCode = '24'): Ledger
    {
        return Ledger::query()->create([
            'name' => $name,
            'group_id' => AccountGroup::idForKey($type === 'customer' ? 'sundry_debtors' : 'sundry_creditors'),
            'party_type' => $type,
            'state_id' => $this->state($stateCode),
            'maintain_bill_by_bill' => true,
        ]);
    }

    protected function product(string $name = 'Widget', string $gst = '18', string $openingQty = '0', string $openingRate = '0'): Product
    {
        $product = Product::query()->create([
            'name' => $name, 'unit_id' => Unit::query()->where('code', 'PCS')->value('id'), 'gst_rate' => $gst,
            'sales_rate' => '100', 'opening_qty' => $openingQty, 'opening_rate' => $openingRate,
        ]);
        app(FifoStockService::class)->syncOpening($product, '2026-04-01');

        return $product;
    }

    /** @param array<string, mixed> $data */
    protected function voucher(VoucherType $type, array $data, ?User $user = null): Voucher
    {
        $company = app(CurrentCompany::class)->require();

        return app(VoucherService::class)->create($company, VoucherInput::fromArray($type, $data), $user);
    }
}
