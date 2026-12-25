<?php

declare(strict_types=1);

use App\Domain\Saas\Features;
use App\Filament\App\Pages\AdminReports;
use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Pages\GstReports;
use App\Filament\App\Pages\Reports;
use App\Filament\App\Support\PanelMenu;
use App\Models\Plan;
use Filament\Facades\Filament;

/** The company menu is Akash's list of 24 Dec, one heading open at a time (T-280). */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
});

it('lists exactly what Akash asked for, in that order', function () {
    $names = function (array $entries) use (&$names): array {
        $out = [];
        foreach ($entries as $label => $target) {
            is_array($target) && ! array_is_list($target) ? $out[$label] = $names($target) : $out[] = $label;
        }

        return $out;
    };
    $menu = $names(PanelMenu::tree());
    unset($menu['Other']);
    expect($menu)->toBe([
        'Masters' => ['Clients', 'Suppliers', 'Ledgers', 'Accounting Groups', 'Products', 'Product Categories', 'GST Tax Masters'],
        'Billing' => [
            'Sales' => ['Sales Invoice', 'Delivery Challan', 'Proforma Invoice'],
            'Purchase' => ['Purchase Invoice', 'Purchase Challan'],
            'Credit / Debit Note' => ['Credit Note with Stock', 'Debit Note with Stock'],
            0 => 'Stock Voucher',
            'E-Way Bill' => ['Generate E-Way Bill', 'Cancel E-Way Bill', 'E-Way Bill Register', 'Print E-Way Bill'],
            'E-Invoice' => ['Generate E-Invoice', 'Cancel E-Invoice', 'E-Invoice Register'],
        ],
        'Accounting Voucher' => ['Payment Voucher', 'Receipt Voucher', 'Journals' => ['Journal Voucher', 'Credit Note without Stock', 'Debit Note without Stock']],
        'GST Expenses Voucher' => ['GST Expenses Voucher', 'Fixed Asset GST Voucher'],
        'Reports' => [
            'Register' => [
                'Sales Register' => ['GST Sales Register', 'Product Wise Sales Register'],
                'Purchase Register' => ['GST Purchase Register', 'Product Wise Purchase Register'],
                0 => 'Cashbook Register', 1 => 'Bank Book Register', 2 => 'Journal Register',
            ],
            0 => 'Ledgers',
            'Stock Report' => ['Stock Categories Register', 'Stock Item Register', 'Stock Movement Register', 'HSN Summary'],
        ],
        'Admin Report' => [
            'Sales Report' => ['Customer Wise', 'Product Wise', 'Monthly', 'Salesmen Wise'],
            'Purchase Report' => ['Supplier Wise', 'Product Wise', 'Monthly'],
            'Outstanding Report' => ['Customer Outstanding', 'Supplier Outstanding', 'Bill Wise Outstanding'],
        ],
        'GST Utility' => ['GSTR 1 Return' => ['GSTR 1 Monthly Return', 'GSTR IFF Return'], 0 => 'GSTR 3B Return', 1 => 'GSTR 2A Return', 2 => 'GSTR 2B Return', 3 => 'GST ITC Register', 4 => 'GST Output Register'],
        'Financial Report' => ['Trial Balance', 'Balance Sheet', 'Trading & Profit Loss'],
        'Tools & Utilities' => [
            0 => 'Invoice and Voucher Numbering',
            'Data Import Export' => ['Data Export Excel', 'Data Export XML', 'Data Import Excel', 'Data Import XML'],
            'Data Backup & Restore' => ['Company Backup', 'Yearly Backup', 'Company Restore', 'Yearly Restore'],
            1 => 'E-Way Bill Login User Credential', 2 => 'E-Invoice Login User Credential',
        ],
    ]);
});

it('has every page, resource and report of the panel', function () {
    $panel = Filament::getPanel('app');
    $pages = array_filter([...$panel->getResources(), ...$panel->getPages()],
        fn (string $p): bool => $p !== Dashboard::class && ! is_a($p, Reports::class, true) && $p::shouldRegisterNavigation());
    // The bank book has its own page; the other quantity reports are tabs of Quantity Sold.
    $reports = array_diff(Reports::sectionKeys(), ['bank-book', 'quantity-monthly', 'quantity-category', 'quantity-total']);
    expect(array_diff([...$pages, ...$reports], PanelMenu::targets()))->toBe([]);
});

it('opens only the way to the current page', function () {
    $html = $this->get(AdminReports::getUrl(['report' => 'bill-wise']))->assertOk()->getContent();
    preg_match("/path: JSON\.parse\('(.+?)'\)/", $html, $m);
    expect(json_decode(json_decode('"'.$m[1].'"')))->toBe(['Admin Report', 'Admin Report/Outstanding Report'])
        ->and(substr_count($html, 'aria-current="page"'))->toBe(1)
        ->and($html)->not->toContain('fi-sidebar-group-btn');
});

it('shows the GSTR 1 monthly and IFF returns apart', function () {
    $active = function (array $q): string {
        $html = $this->get(GstReports::getUrl(['report' => 'gstr-1'] + $q))->assertOk()->getContent();
        preg_match('/aria-current="page".*?am-label">([^<]+)</s', $html, $m);

        return $m[1];
    };
    expect($active([]))->toBe('GSTR 1 Monthly Return')->and($active(['return_type' => 'iff']))->toBe('GSTR IFF Return');
});

it('leaves out what the plan does not have', function () {
    $labels = fn (): array => array_column(collect(PanelMenu::nodes())->firstWhere('label', 'Billing')['children'], 'label');
    expect($labels())->toContain('E-Way Bill');
    $plan = Plan::query()->firstOrFail();
    $plan->update(['limits' => ['features' => array_values(array_diff(array_keys(Features::ALL), ['eway_bill']))] + $plan->limits]);
    $this->user->account->forceFill(['plan_id' => $plan->id])->save();
    app()->forgetScopedInstances();
    $this->app['auth']->guard()->setUser($this->user->fresh());
    Filament::setTenant($this->company);
    expect($labels())->not->toContain('E-Way Bill')->toContain('Sales', 'E-Invoice');
});
