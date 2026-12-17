<?php

namespace Tests\Feature;

use App\Enums\AssetFundSourceType;
use App\Enums\AssetFundStatus;
use App\Enums\AssetFundVoucherType;
use App\Enums\UserType;
use App\Filament\Resources\AssetFundVouchers\AssetFundVoucherResource;
use App\Filament\Resources\AssetFundVouchers\Pages\ListAssetFundVouchers;
use App\Models\AssetFund;
use App\Models\AssetFundVoucher;
use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Tables\Enums\FiltersLayout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AssetFundVoucherSearchTest extends TestCase
{
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite.database' => ':memory:']);
        config(['cache.default' => 'array']);
        config(['queue.default' => 'sync']);
        Notification::fake();
        DB::purge();
        DB::reconnect('sqlite');

        $this->artisan('migrate')->assertExitCode(0);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = $this->createSuperAdmin();
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_searching_asset_fund_vouchers_matches_party_contractor_company_and_linked_deposit_without_sql_errors(): void
    {
        $fund = AssetFund::create([
            'fund_name' => 'صندوق المقاولات الربع الرابع 2026',
            'established_date' => now()->toDateString(),
            'status' => AssetFundStatus::ACTIVE->value,
        ]);

        $nawasCompany = Company::create([
            'trade_name' => 'مؤسسة نواس للمقاولات العامة',
            'trade_name_en' => 'Al-Nawas General Contracting',
        ]);

        $otherCompany = Company::create([
            'trade_name' => 'شركة البناء الحديثة',
            'trade_name_en' => 'Modern Build Co',
        ]);

        $matchingPartyVoucher = AssetFundVoucher::create([
            'asset_fund_id' => $fund->id,
            'type' => AssetFundVoucherType::WITHDRAWAL->value,
            'voucher_date' => now()->toDateString(),
            'source_type' => AssetFundSourceType::FREE->value,
            'party_name' => 'مسؤول الموقع / صديق الاسلام',
            'total_amount' => 500,
        ]);

        $otherPartyVoucher = AssetFundVoucher::create([
            'asset_fund_id' => $fund->id,
            'type' => AssetFundVoucherType::WITHDRAWAL->value,
            'voucher_date' => now()->toDateString(),
            'source_type' => AssetFundSourceType::FREE->value,
            'party_name' => 'مسؤول الموقع / طريق الاسلام',
            'total_amount' => 300,
        ]);

        $contractorCompanyDeposit = AssetFundVoucher::create([
            'asset_fund_id' => $fund->id,
            'type' => AssetFundVoucherType::DEPOSIT->value,
            'voucher_date' => now()->toDateString(),
            'source_type' => AssetFundSourceType::COMPANY->value,
            'company_id' => $nawasCompany->id,
            'contractor_name' => 'صديق الاسلام',
            'gross_amount' => 1000,
            'total_amount' => 1000,
        ]);

        $linkedWithdrawal = AssetFundVoucher::create([
            'asset_fund_id' => $fund->id,
            'type' => AssetFundVoucherType::WITHDRAWAL->value,
            'disbursement_type' => 'linked_deposit',
            'linked_deposit_voucher_id' => $contractorCompanyDeposit->id,
            'voucher_date' => now()->toDateString(),
            'source_type' => AssetFundSourceType::COMPANY->value,
            'company_id' => $otherCompany->id,
            'total_amount' => 250,
        ]);

        Livewire::test(ListAssetFundVouchers::class)
            ->searchTable('صديق')
            ->assertCanSeeTableRecords([$matchingPartyVoucher, $contractorCompanyDeposit])
            ->assertCanNotSeeTableRecords([$otherPartyVoucher, $linkedWithdrawal])
            ->searchTable('نواس')
            ->assertCanSeeTableRecords([$contractorCompanyDeposit])
            ->assertCanNotSeeTableRecords([$matchingPartyVoucher, $otherPartyVoucher, $linkedWithdrawal])
            ->searchTable('Al-Nawas')
            ->assertCanSeeTableRecords([$contractorCompanyDeposit])
            ->assertCanNotSeeTableRecords([$matchingPartyVoucher, $otherPartyVoucher, $linkedWithdrawal])
            ->searchTable($contractorCompanyDeposit->voucher_number)
            ->assertCanSeeTableRecords([$contractorCompanyDeposit, $linkedWithdrawal])
            ->assertCanNotSeeTableRecords([$matchingPartyVoucher, $otherPartyVoucher]);
    }

    public function test_http_search_on_asset_fund_vouchers_with_arabic_query_succeeds(): void
    {
        $fund = AssetFund::create([
            'fund_name' => 'صندوق الأصول الرئيسي',
            'established_date' => now()->toDateString(),
            'status' => AssetFundStatus::ACTIVE->value,
        ]);

        $voucher = AssetFundVoucher::create([
            'asset_fund_id' => $fund->id,
            'type' => AssetFundVoucherType::WITHDRAWAL->value,
            'voucher_date' => now()->toDateString(),
            'source_type' => AssetFundSourceType::FREE->value,
            'party_name' => 'مسؤول الموقع / صديق الاسلام',
            'total_amount' => 150,
        ]);

        $url = AssetFundVoucherResource::getUrl('index', ['search' => 'صديق']);

        $this->get($url)
            ->assertOk()
            ->assertSee($voucher->voucher_number)
            ->assertSee('صديق');
    }

    public function test_filters_are_displayed_above_table_and_filter_records_immediately(): void
    {
        $firstFund = AssetFund::create([
            'fund_name' => 'صندوق الأصول الأول',
            'established_date' => now()->toDateString(),
            'status' => AssetFundStatus::ACTIVE->value,
        ]);

        $secondFund = AssetFund::create([
            'fund_name' => 'صندوق الأصول الثاني',
            'established_date' => now()->toDateString(),
            'status' => AssetFundStatus::ACTIVE->value,
        ]);

        $depositVoucher = AssetFundVoucher::create([
            'asset_fund_id' => $firstFund->id,
            'type' => AssetFundVoucherType::DEPOSIT->value,
            'voucher_date' => now()->toDateString(),
            'source_type' => AssetFundSourceType::FREE->value,
            'party_name' => 'جهة إيداع',
            'gross_amount' => 500,
            'total_amount' => 500,
        ]);

        $linkedWithdrawal = AssetFundVoucher::create([
            'asset_fund_id' => $firstFund->id,
            'type' => AssetFundVoucherType::WITHDRAWAL->value,
            'disbursement_type' => 'linked_deposit',
            'linked_deposit_voucher_id' => $depositVoucher->id,
            'voucher_date' => now()->toDateString(),
            'source_type' => AssetFundSourceType::FREE->value,
            'party_name' => 'صرف مرتبط',
            'total_amount' => 200,
        ]);

        $generalWithdrawal = AssetFundVoucher::create([
            'asset_fund_id' => $secondFund->id,
            'type' => AssetFundVoucherType::WITHDRAWAL->value,
            'disbursement_type' => 'general',
            'voucher_date' => now()->toDateString(),
            'source_type' => AssetFundSourceType::FREE->value,
            'party_name' => 'صرف عام',
            'total_amount' => 100,
        ]);

        $this->get(AssetFundVoucherResource::getUrl('index'))
            ->assertOk()
            ->assertSee(__('asset_funds.asset_fund_vouchers.fields.type'))
            ->assertSee(__('asset_funds.asset_fund_vouchers.fields.disbursement_type'))
            ->assertSee(__('asset_funds.asset_fund_vouchers.fields.fund'));

        $component = Livewire::test(ListAssetFundVouchers::class);
        $table = $component->instance()->getTable();

        $this->assertSame(FiltersLayout::AboveContent, $table->getFiltersLayout());
        $this->assertFalse($table->hasDeferredFilters());
        $this->assertSame(['default' => 1, 'md' => 3], $table->getFiltersFormColumns());

        $component
            ->filterTable('type', AssetFundVoucherType::DEPOSIT->value)
            ->assertCanSeeTableRecords([$depositVoucher])
            ->assertCanNotSeeTableRecords([$linkedWithdrawal, $generalWithdrawal])
            ->removeTableFilter('type')
            ->filterTable('disbursement_type', 'linked_deposit')
            ->assertCanSeeTableRecords([$linkedWithdrawal])
            ->assertCanNotSeeTableRecords([$depositVoucher, $generalWithdrawal])
            ->removeTableFilter('disbursement_type')
            ->filterTable('asset_fund_id', $secondFund->id)
            ->assertCanSeeTableRecords([$generalWithdrawal])
            ->assertCanNotSeeTableRecords([$depositVoucher, $linkedWithdrawal]);
    }

    private function createSuperAdmin(): User
    {
        $this->seq++;

        return User::create([
            'name' => "Admin {$this->seq}",
            'email' => "asset-fund-search-admin{$this->seq}@test.local",
            'password' => bcrypt('password'),
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'active',
        ]);
    }
}
