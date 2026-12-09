<?php

namespace Tests\Feature;

use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Owner;
use App\Models\User;
use App\Services\AI\Tools\CreateOwnerTool;
use App\Services\CompanyDeletionService;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OwnerPercentageAndCompanyDeletionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect('sqlite');
        DB::statement('PRAGMA foreign_keys = ON');
        CompanyDeletionService::clearTableCache();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('password')->nullable();
            $table->string('user_type')->default(UserType::OWNER->value);
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable();
            $table->string('trade_name');
            $table->string('company_number')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('owners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->foreignId('company_id');
            $table->string('nationality')->nullable();
            $table->string('national_id')->nullable();
            $table->date('employment_date')->nullable();
            $table->decimal('ownership_percentage', 5, 2)->default(100);
            $table->string('status')->default(GeneralStatus::ACTIVE->value);
            $table->string('address')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('cash_handover_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function test_active_owners_of_same_company_cannot_exceed_100_percent(): void
    {
        $company = Company::create(['trade_name' => 'Orcal Est']);
        $u1 = User::create(['name' => 'Owner 1']);
        $u2 = User::create(['name' => 'Owner 2']);
        $u3 = User::create(['name' => 'Owner 3']);

        $owner1 = Owner::create([
            'user_id' => $u1->id,
            'company_id' => $company->id,
            'ownership_percentage' => 60,
            'status' => GeneralStatus::ACTIVE,
        ]);

        $this->assertSame(40.0, Owner::getRemainingOwnershipPercentage($company->id));

        // Second owner taking 40% succeeds (total = 100%)
        $owner2 = Owner::create([
            'user_id' => $u2->id,
            'company_id' => $company->id,
            'ownership_percentage' => 40,
            'status' => GeneralStatus::ACTIVE,
        ]);

        $this->assertSame(0.0, Owner::getRemainingOwnershipPercentage($company->id));

        // Third active owner with 1% is rejected
        try {
            Owner::create([
                'user_id' => $u3->id,
                'company_id' => $company->id,
                'ownership_percentage' => 1,
                'status' => GeneralStatus::ACTIVE,
            ]);
            $this->fail('Expected ValidationException when exceeding 100% ownership.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ownership_percentage', $e->errors());
        }

        // Updating owner2 from 40% to 41% is rejected
        try {
            $owner2->update(['ownership_percentage' => 41]);
            $this->fail('Expected ValidationException when updating above 100% total.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ownership_percentage', $e->errors());
        }

        // Inactive owner does not consume the active 100% cap
        $inactiveOwner = Owner::create([
            'user_id' => $u3->id,
            'company_id' => $company->id,
            'ownership_percentage' => 50,
            'status' => GeneralStatus::INACTIVE,
        ]);
        $this->assertNotNull($inactiveOwner->id);

        // Editing unrelated fields on a legacy over-allocated record still works
        DB::table('owners')->where('id', $owner1->id)->update(['ownership_percentage' => 100]);
        $owner1->refresh();
        $owner1->update(['address' => 'Riyadh']);
        $this->assertSame('Riyadh', $owner1->fresh()->address);
    }

    public function test_deleting_company_with_linked_cash_handover_items_throws_integrity_constraint(): void
    {
        $company = Company::create(['trade_name' => 'Linked Company']);
        DB::table('cash_handover_items')->insert(['company_id' => $company->id]);

        try {
            $company->delete();
            $this->fail('Expected QueryException for foreign key constraint.');
        } catch (QueryException $e) {
            $this->assertSame('23000', (string) $e->getCode());
        }

        $this->assertNotNull(Company::find($company->id));
    }

    public function test_company_deletion_service_blocks_companies_with_cascade_linked_records(): void
    {
        $emptyCompany = Company::create(['trade_name' => 'Empty Company']);
        $this->assertFalse(CompanyDeletionService::hasLinkedRecords($emptyCompany));

        $invoicedCompany = Company::create(['trade_name' => 'Invoiced Company']);
        DB::table('invoices')->insert(['company_id' => $invoicedCompany->id]);
        $this->assertTrue(CompanyDeletionService::hasLinkedRecords($invoicedCompany));

        $parentCompany = Company::create(['trade_name' => 'Parent Company']);
        DB::table('companies')->insert([
            'parent_id' => $parentCompany->id,
            'trade_name' => 'Child Company',
        ]);
        $this->assertTrue(CompanyDeletionService::hasLinkedRecords($parentCompany));
    }

    public function test_negative_and_over_100_ownership_percentages_are_rejected_at_model_level(): void
    {
        $company = Company::create(['trade_name' => 'Range Company']);
        $user = User::create(['name' => 'Owner']);

        foreach ([-10, -0.01, 100.01, 150] as $invalid) {
            try {
                Owner::create([
                    'user_id' => $user->id,
                    'company_id' => $company->id,
                    'ownership_percentage' => $invalid,
                    'status' => GeneralStatus::ACTIVE,
                ]);
                $this->fail("Expected ValidationException for ownership_percentage={$invalid}");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('ownership_percentage', $e->errors());
            }
        }

        // Negative percentage is also rejected even for inactive owners
        try {
            Owner::create([
                'user_id' => $user->id,
                'company_id' => $company->id,
                'ownership_percentage' => -5,
                'status' => GeneralStatus::INACTIVE,
            ]);
            $this->fail('Expected ValidationException for negative inactive owner percentage.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ownership_percentage', $e->errors());
        }
    }

    public function test_delete_if_empty_deletes_empty_company_and_preserves_invoiced_company_atomically(): void
    {
        $emptyCompany = Company::create(['trade_name' => 'Empty To Delete']);
        $this->assertTrue(CompanyDeletionService::deleteIfEmpty($emptyCompany));
        $this->assertNull(Company::find($emptyCompany->id));

        $invoicedCompany = Company::create(['trade_name' => 'Protected Company']);
        $invoiceId = DB::table('invoices')->insertGetId(['company_id' => $invoicedCompany->id]);

        $this->assertFalse(CompanyDeletionService::deleteIfEmpty($invoicedCompany));
        $this->assertNotNull(Company::find($invoicedCompany->id));
        $this->assertTrue(DB::table('invoices')->where('id', $invoiceId)->exists());
    }

    public function test_create_owner_tool_rolls_back_user_creation_when_percentage_is_rejected(): void
    {
        $company = Company::create(['trade_name' => 'Tool Company']);
        $existingUser = User::create(['name' => 'Existing Owner']);
        Owner::create([
            'user_id' => $existingUser->id,
            'company_id' => $company->id,
            'ownership_percentage' => 100,
            'status' => GeneralStatus::ACTIVE,
        ]);

        $usersBefore = User::count();
        $tool = new CreateOwnerTool;

        $negativeResult = $tool->execute([
            'company_id' => $company->id,
            'name' => 'Negative Owner',
            'national_id' => '1111111111',
            'ownership_percentage' => -10,
        ]);
        $this->assertFalse($negativeResult['success']);
        $this->assertSame($usersBefore, User::count());

        $overCapResult = $tool->execute([
            'company_id' => $company->id,
            'name' => 'Over Cap Owner',
            'national_id' => '2222222222',
            'ownership_percentage' => 25,
        ]);
        $this->assertFalse($overCapResult['success']);
        $this->assertSame($usersBefore, User::count());
    }
}
