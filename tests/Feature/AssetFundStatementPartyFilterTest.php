<?php

namespace Tests\Feature;

use App\Enums\AssetFundSourceType;
use App\Enums\AssetFundStatus;
use App\Enums\AssetFundVoucherType;
use App\Enums\UserType;
use App\Filament\Pages\AssetFundStatement;
use App\Models\AssetFund;
use App\Models\AssetFundVoucher;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use Tests\TestCase;

class AssetFundStatementPartyFilterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame('sqlite', config('database.default'));
        $this->artisan('migrate')->assertExitCode(0);

        $this->actingAs(User::create([
            'name' => 'Filter Test Admin',
            'email' => 'filter-admin@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SUPER_ADMIN,
        ]));
    }

    public function test_filters_auto_show_by_fund_type_and_are_mutually_exclusive(): void
    {
        $contractorFund = AssetFund::create([
            'fund_name' => 'صندوق المقاولين',
            'established_date' => '2026-01-01',
            'status' => AssetFundStatus::ACTIVE->value,
        ]);

        AssetFundVoucher::create([
            'asset_fund_id' => $contractorFund->id,
            'type' => AssetFundVoucherType::DEPOSIT->value,
            'voucher_date' => '2026-01-05',
            'source_type' => AssetFundSourceType::FREE->value,
            'contractor_name' => 'مسئول الموقع / صديق الاسلام',
            'gross_amount' => 1000,
            'total_amount' => 1000,
        ]);

        $company = Company::create([
            'trade_name' => 'شركة بصمة الشام للمقاولات',
            'commercial_register' => 'CR-1001',
        ]);

        $companyFund = AssetFund::create([
            'fund_name' => 'صندوق المنشآت',
            'established_date' => '2026-01-01',
            'status' => AssetFundStatus::ACTIVE->value,
        ]);

        AssetFundVoucher::create([
            'asset_fund_id' => $companyFund->id,
            'type' => AssetFundVoucherType::DEPOSIT->value,
            'voucher_date' => '2026-01-06',
            'source_type' => AssetFundSourceType::COMPANY->value,
            'company_id' => $company->id,
            'gross_amount' => 2000,
            'total_amount' => 2000,
        ]);

        $mixedFund = AssetFund::create([
            'fund_name' => 'صندوق مختلط',
            'established_date' => '2026-01-01',
            'status' => AssetFundStatus::ACTIVE->value,
        ]);

        AssetFundVoucher::create([
            'asset_fund_id' => $mixedFund->id,
            'type' => AssetFundVoucherType::DEPOSIT->value,
            'voucher_date' => '2026-01-07',
            'source_type' => AssetFundSourceType::COMPANY->value,
            'company_id' => $company->id,
            'contractor_name' => 'مسئول الموقع / طريق الاسلام',
            'gross_amount' => 3000,
            'total_amount' => 3000,
        ]);

        $page = Livewire::test(AssetFundStatement::class)
            ->set('fund_id', $contractorFund->id);

        $this->assertSame([], $page->get('company_filter_options'));
        $this->assertArrayHasKey('مسئول الموقع / صديق الاسلام', $page->get('contractor_filter_options'));
        $page->assertSee('af-select-contractor-'.$contractorFund->id)
            ->assertDontSee('af-select-company-'.$contractorFund->id);

        $page->set('fund_id', $companyFund->id);
        $this->assertSame([], $page->get('contractor_filter_options'));
        $this->assertArrayHasKey('company:'.$company->id, $page->get('company_filter_options'));
        $page->assertSee('af-select-company-'.$companyFund->id)
            ->assertDontSee('af-select-contractor-'.$companyFund->id);

        $page->set('fund_id', $mixedFund->id)
            ->set('company_filter', 'company:'.$company->id)
            ->assertSet('company_filter', 'company:'.$company->id)
            ->assertSet('contractor_filter', null)
            ->set('contractor_filter', 'مسئول الموقع / طريق الاسلام')
            ->assertSet('contractor_filter', 'مسئول الموقع / طريق الاسلام')
            ->assertSet('company_filter', null)
            ->set('fund_id', $contractorFund->id)
            ->assertSet('company_filter', null)
            ->assertSet('contractor_filter', null);
    }

    public function test_contractor_and_company_filters_match_direct_and_linked_vouchers_only_excluding_notes(): void
    {
        $companyA = Company::create([
            'trade_name' => 'شركة بصمة الشام للمقاولات',
            'commercial_register' => 'CR-2001',
        ]);
        $companyB = Company::create([
            'trade_name' => 'شركة مداد الشرقية العقارية',
            'commercial_register' => 'CR-2002',
        ]);

        $fund = AssetFund::create([
            'fund_name' => 'صندوق أصول المشاريع',
            'established_date' => '2026-01-01',
            'status' => AssetFundStatus::ACTIVE->value,
        ]);

        $depA = AssetFundVoucher::create([
            'asset_fund_id' => $fund->id,
            'type' => AssetFundVoucherType::DEPOSIT->value,
            'voucher_date' => '2026-01-02',
            'source_type' => AssetFundSourceType::COMPANY->value,
            'company_id' => $companyA->id,
            'contractor_name' => 'مسئول الموقع / صديق الاسلام',
            'gross_amount' => 5000,
            'total_amount' => 5000,
            'notes' => 'DEP-A',
        ]);

        $depB = AssetFundVoucher::create([
            'asset_fund_id' => $fund->id,
            'type' => AssetFundVoucherType::DEPOSIT->value,
            'voucher_date' => '2026-01-03',
            'source_type' => AssetFundSourceType::COMPANY->value,
            'company_id' => $companyB->id,
            'contractor_name' => 'مسئول الموقع / طريق الاسلام',
            'gross_amount' => 4000,
            'total_amount' => 4000,
            'notes' => 'DEP-B',
        ]);

        // Direct payee match for contractor A (notes mention company B, should NOT match company B!)
        AssetFundVoucher::create([
            'asset_fund_id' => $fund->id,
            'type' => AssetFundVoucherType::WITHDRAWAL->value,
            'voucher_date' => '2026-01-04',
            'source_type' => AssetFundSourceType::FREE->value,
            'party_name' => 'مسئول الموقع / صديق الاسلام',
            'amount_without_tax' => 500,
            'total_amount' => 500,
            'notes' => 'شركة مداد الشرقية العقارية',
        ]);

        // Linked withdrawal to depA with a different payee name
        AssetFundVoucher::create([
            'asset_fund_id' => $fund->id,
            'type' => AssetFundVoucherType::WITHDRAWAL->value,
            'disbursement_type' => 'linked_deposit',
            'linked_deposit_voucher_id' => $depA->id,
            'voucher_date' => '2026-01-05',
            'source_type' => AssetFundSourceType::FREE->value,
            'party_name' => 'مورد مواد خارجي',
            'amount_without_tax' => 700,
            'total_amount' => 700,
            'notes' => 'WDR-LINKED-A',
        ]);

        // Direct company withdrawal for company B
        AssetFundVoucher::create([
            'asset_fund_id' => $fund->id,
            'type' => AssetFundVoucherType::WITHDRAWAL->value,
            'voucher_date' => '2026-01-06',
            'source_type' => AssetFundSourceType::COMPANY->value,
            'company_id' => $companyB->id,
            'amount_without_tax' => 300,
            'total_amount' => 300,
            'notes' => 'WDR-COMP-B',
        ]);

        // Filter by contractor A: gets depA + direct payee withdrawal + linked withdrawal to depA
        $page = Livewire::test(AssetFundStatement::class)
            ->set('fund_id', $fund->id)
            ->set('contractor_filter', 'مسئول الموقع / صديق الاسلام');

        $this->assertSame(['DEP-A'], $page->get('deposit_vouchers')->pluck('notes')->all());
        $this->assertSame(
            ['شركة مداد الشرقية العقارية', 'WDR-LINKED-A'],
            $page->get('withdrawal_vouchers')->pluck('notes')->all()
        );

        // Filter by company B: gets depB + direct company B withdrawal, NOT the withdrawal that only has company B in notes
        $page->set('company_filter', 'company:'.$companyB->id);
        $this->assertSame(['DEP-B'], $page->get('deposit_vouchers')->pluck('notes')->all());
        $this->assertSame(['WDR-COMP-B'], $page->get('withdrawal_vouchers')->pluck('notes')->all());

        // Export PDF preserves active filter and renders filter header
        $page->call('exportPdf');
        $this->assertSame(
            1,
            preg_match("~window.open\\('([^']+)'~", json_encode($page->effects, JSON_UNESCAPED_SLASHES), $matches)
        );
        $this->assertStringContainsString('company_filter=company%3A'.$companyB->id, $matches[1]);

        $captured = [];
        View::composer('pdf.asset-fund-statement', function ($view) use (&$captured) {
            $data = $view->getData();
            $captured['deposits'] = $data['depositVouchers']->pluck('notes')->all();
            $captured['withdrawals'] = $data['withdrawalVouchers']->pluck('notes')->all();
            $captured['party_filter'] = $data['filters']['party_filter'] ?? null;
        });

        $pdf = $this->get($matches[1])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertSame(['DEP-B'], $captured['deposits']);
        $this->assertSame(['WDR-COMP-B'], $captured['withdrawals']);
        $this->assertSame([
            'type' => 'company',
            'label' => 'شركة مداد الشرقية العقارية',
        ], $captured['party_filter']);
    }

    public function test_contractor_and_company_deposit_columns_are_toggleable_on_screen_and_pdf(): void
    {
        $company = Company::create([
            'trade_name' => 'شركة الاختبار للمقاولات',
            'commercial_register' => 'CR-3001',
        ]);

        $fund = AssetFund::create([
            'fund_name' => 'صندوق الأعمدة الاختيارية',
            'established_date' => '2026-01-01',
            'status' => AssetFundStatus::ACTIVE->value,
        ]);

        AssetFundVoucher::create([
            'asset_fund_id' => $fund->id,
            'type' => AssetFundVoucherType::DEPOSIT->value,
            'voucher_date' => '2026-01-10',
            'source_type' => AssetFundSourceType::COMPANY->value,
            'company_id' => $company->id,
            'contractor_name' => 'المقاول التجريبي',
            'gross_amount' => 1500,
            'total_amount' => 1500,
        ]);

        $page = Livewire::test(AssetFundStatement::class)
            ->set('fund_id', $fund->id);

        $options = $page->get('deposit_column_options');
        $this->assertArrayHasKey('contractor', $options);
        $this->assertArrayHasKey('company_name', $options);
        $this->assertContains('contractor', $page->get('selected_deposit_columns'));
        $this->assertContains('company_name', $page->get('selected_deposit_columns'));

        // Uncheck contractor, keep company_name
        $page->set('deposit_columns', ['company_name', 'gross_amount']);
        $this->assertNotContains('contractor', $page->get('selected_deposit_columns'));
        $this->assertContains('company_name', $page->get('selected_deposit_columns'));

        $page->call('exportPdf');
        $this->assertSame(
            1,
            preg_match("~window.open\\('([^']+)'~", json_encode($page->effects, JSON_UNESCAPED_SLASHES), $matches)
        );

        $pdfCols = [];
        View::composer('pdf.asset-fund-statement', function ($view) use (&$pdfCols) {
            $pdfCols = $view->getData()['depositColumns'];
        });

        $this->get($matches[1])->assertOk();
        $this->assertNotContains('contractor', $pdfCols);
        $this->assertContains('company_name', $pdfCols);

        // Uncheck company_name, keep contractor
        $page->set('deposit_columns', ['contractor', 'gross_amount']);
        $this->assertContains('contractor', $page->get('selected_deposit_columns'));
        $this->assertNotContains('company_name', $page->get('selected_deposit_columns'));
    }
}
