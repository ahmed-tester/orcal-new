<?php

namespace Tests\Feature;

use App\Enums\AssetFundStatus;
use App\Enums\AssetFundVoucherType;
use App\Enums\UserType;
use App\Filament\Pages\AssetFundStatement;
use App\Models\AssetFund;
use App\Models\AssetFundVoucher;
use App\Models\Company;
use App\Models\User;
use App\Services\Financial\Funds\AssetFundStatementService as Statement;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use Tests\TestCase;

class AssetFundStatementSortTest extends TestCase
{
    public function test_sort_uses_display_values_and_stable_keys(): void
    {
        $rows = collect();
        foreach ([3 => 20, 2 => 100, 1 => 20] as $id => $amount) {
            $row = new AssetFundVoucher(['gross_amount' => $amount, 'total_amount' => 200 - $amount, 'tax_invoice_number' => 'INV-'.$amount]);
            $row->id = $id;
            $row->setRelation('company', new Company(['trade_name' => $id === 2 ? 'بدر' : 'سعيد']));
            $rows->push($row);
        }
        $rows->first()->party_name = 'أحمد';
        $this->assertSame([1, 3, 2], Statement::sortVouchers($rows, 'deposit', 'gross_amount:asc')->pluck('id')->all());
        $this->assertSame([2, 1, 3], Statement::sortVouchers($rows, 'withdrawal', 'gross_amount:asc')->pluck('id')->all());
        $this->assertSame([3, 2, 1], Statement::sortVouchers($rows, 'deposit', 'company_name:asc')->pluck('id')->all());
        $this->assertSame([1, 3, 2], Statement::sortVouchers($rows, 'deposit', 'invoice_no:asc')->pluck('id')->all());
        $this->assertSame([1, 2, 3], Statement::sortVouchers($rows, 'deposit', null)->pluck('id')->all());
        foreach (['serial:asc', 'notes:asc', 'date:bad', ['date:asc']] as $invalid) {
            $this->assertNull(Statement::resolveSort($invalid, ['serial', 'date']));
        }
    }

    public function test_livewire_export_preserves_both_tables_in_generated_pdf(): void
    {
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame('sqlite', config('database.default'));
        $this->artisan('migrate')->assertExitCode(0);
        $this->actingAs(User::create([
            'name' => 'Sort Test', 'email' => 'sort@test.local',
            'password' => bcrypt('password'), 'user_type' => UserType::SUPER_ADMIN,
        ]));
        $fund = AssetFund::create([
            'fund_name' => 'Test Statement', 'established_date' => '2026-01-01',
            'status' => AssetFundStatus::ACTIVE->value,
        ]);
        foreach ([AssetFundVoucherType::DEPOSIT, AssetFundVoucherType::WITHDRAWAL] as $type) {
            foreach ([1 => 100, 2 => 20, 3 => 50] as $day => $amount) {
                AssetFundVoucher::create([
                    'asset_fund_id' => $fund->id, 'type' => $type->value, 'voucher_date' => '2026-01-0'.$day,
                    'gross_amount' => $amount, 'total_amount' => $amount, 'amount_without_tax' => $amount,
                    'notes' => $type->value.'-note-'.$day,
                ]);
            }
        }

        $page = Livewire::test(AssetFundStatement::class)->set('fund_id', $fund->id)
            ->assertSeeInOrder(['deposit-note-1', 'deposit-note-2', 'deposit-note-3'])
            ->call('sortTable', 'deposit', 'gross_amount')
            ->assertSeeInOrder(['deposit-note-2', 'deposit-note-3', 'deposit-note-1'])
            ->call('sortTable', 'withdrawal', 'date')
            ->call('sortTable', 'withdrawal', 'date')
            ->assertSeeInOrder(['deposit-note-2', 'deposit-note-3', 'deposit-note-1', 'withdrawal-note-3', 'withdrawal-note-2', 'withdrawal-note-1'])
            ->call('exportPdf');

        $this->assertSame(1, preg_match("~window.open\\('([^']+)'~", json_encode($page->effects, JSON_UNESCAPED_SLASHES), $matches));
        $printed = [];
        View::composer('pdf.asset-fund-statement', function ($view) use (&$printed) {
            foreach (['depositVouchers', 'withdrawalVouchers'] as $key) {
                $printed[$key] = $view->getData()[$key]->pluck('notes')->all();
            }
        });
        $pdf = $this->get($matches[1])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertSame(['deposit-note-2', 'deposit-note-3', 'deposit-note-1'], $printed['depositVouchers']);
        $this->assertSame(['withdrawal-note-3', 'withdrawal-note-2', 'withdrawal-note-1'], $printed['withdrawalVouchers']);
        $page->call('sortTable', 'withdrawal', 'date')->assertSet('withdrawalSort', null)
            ->assertSeeInOrder(['withdrawal-note-1', 'withdrawal-note-2', 'withdrawal-note-3']);
    }
}
