<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\UserType;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Resources\Invoices\Schemas\InvoiceForm;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Owner;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Notifications\BaseSystemNotification;
use App\Services\CompanyAuthorizationService;
use App\Services\Layer3CompanySupervisionService;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Notifications\NotificationRecipientService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class Phase1ReviewFixesVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(CompanyAuthorizationService::class)->invalidateCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'create_invoice',
            'update_invoice',
            'view_any_invoice',
        ] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }

    public function test_invoice_form_create_and_edit_enforce_destination_company_and_live_revocation(): void
    {
        [$companyA, $branchA, $companyB, $branchB, $ownerB, $supervisorB, $layer3B] = $this->createOrgScenario();

        $this->actingAs($supervisorB);

        // 1. InvoiceForm company options only include Company B (NOT Company A where supervisor lacks create_invoice)
        $createCompanyIds = InvoiceForm::scopeCompanyOptions(Company::query(), null)->pluck('id')->all();
        $this->assertSame([$companyB->id], $createCompanyIds);

        // 2. CreateInvoice denies saving into Company A even if company_id is tampered in request payload
        $createPage = new class extends CreateInvoice
        {
            public function runMutate(array $data): array
            {
                return $this->mutateFormDataBeforeCreate($data);
            }
        };

        try {
            $createPage->runMutate(['company_id' => $companyA->id, 'branch_id' => $branchA->id]);
            $this->fail('Expected AuthorizationException when creating invoice in unauthorized Company A.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // Allowed for supervised Company B
        $allowedData = $createPage->runMutate(['company_id' => $companyB->id, 'branch_id' => $branchB->id]);
        $this->assertSame($companyB->id, $allowedData['company_id']);

        // 3. EditInvoice denies moving an invoice from Company B into unauthorized Company A
        $invoiceB = Invoice::query()->create([
            'company_id' => $companyB->id,
            'branch_id' => $branchB->id,
            'invoice_number' => 'INV-EDIT-'.Str::random(5),
            'issue_date' => now()->toDateString(),
            'total_amount' => 300,
        ]);

        $editPage = new class extends EditInvoice
        {
            public function runMutate(array $data): array
            {
                return $this->mutateFormDataBeforeSave($data);
            }
        };
        $editPage->record = $invoiceB;

        try {
            $editPage->runMutate(['company_id' => $companyA->id, 'branch_id' => $branchA->id]);
            $this->fail('Expected AuthorizationException when moving invoice to unauthorized Company A.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $savedSame = $editPage->runMutate(['company_id' => $companyB->id, 'branch_id' => $branchB->id]);
        $this->assertSame($companyB->id, $savedSame['company_id']);

        // 4. Live revocation immediately blocks CreateInvoice and EditInvoice without manual cache clear
        $layer3B->companies()->sync([]);

        try {
            $createPage->runMutate(['company_id' => $companyB->id, 'branch_id' => $branchB->id]);
            $this->fail('Expected AuthorizationException after live supervision revocation on CreateInvoice.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        try {
            $editPage->runMutate(['company_id' => $companyB->id, 'branch_id' => $branchB->id]);
            $this->fail('Expected AuthorizationException after live supervision revocation on EditInvoice.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
    }

    public function test_notification_recipient_resolution_has_no_n_plus_one_queries(): void
    {
        [$companyA, $branchA, $companyB, $branchB, $ownerB, $supervisorB] = $this->createOrgScenario();

        $invoiceB = Invoice::query()->create([
            'company_id' => $companyB->id,
            'branch_id' => $branchB->id,
            'invoice_number' => 'INV-PERF-'.Str::random(5),
            'issue_date' => now()->toDateString(),
            'total_amount' => 400,
        ]);

        // Seed 1 non-privileged user in baseline so Spatie permission cache is warmed once
        $this->createEmployee($companyA, $branchA, 'Baseline Staff');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $smallRecipients = NotificationRecipientService::getQualifiedRecipients($invoiceB);
        $smallQueryCount = count(DB::getQueryLog());

        // Add 20 extra active non-privileged users
        for ($i = 1; $i <= 20; $i++) {
            $this->createEmployee($companyA, $branchA, 'Extra User '.$i);
        }

        DB::flushQueryLog();
        $largeRecipients = NotificationRecipientService::getQualifiedRecipients($invoiceB);
        $largeQueryCount = count(DB::getQueryLog());

        $this->assertEqualsCanonicalizing([$ownerB->id, $supervisorB->id], $smallRecipients->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$ownerB->id, $supervisorB->id], $largeRecipients->pluck('id')->all());
        // Query count must stay O(1) (no N+1 growth) as active users grow from 3 to 23
        $this->assertLessThanOrEqual($smallQueryCount, $largeQueryCount);
        $this->assertLessThanOrEqual(16, $largeQueryCount);
    }

    public function test_scenario_26_full_dispatch_deduplication_protection_and_deferred_revocation(): void
    {
        [$companyA, $branchA, $companyB, $branchB, $ownerB, $supervisorB, $layer3B] = $this->createOrgScenario();

        // Make ownerB ALSO a Layer 3 supervisor of Company B to test deduplication
        $dualEmp = Employee::query()->create([
            'user_id' => $ownerB->id,
            'company_id' => $companyA->id,
            'branch_id' => $branchA->id,
            'department_id' => $layer3B->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);
        EmployeeDetail::query()->create(['employee_id' => $dualEmp->id, 'nationality' => 'Saudi']);

        $ordinaryStaffA = $this->createEmployee($companyA, $branchA, 'Ordinary A');
        $empB = $this->createEmployee($companyB, $branchB, 'Emp B');

        $invoiceB = Invoice::query()->create([
            'company_id' => $companyB->id,
            'branch_id' => $branchB->id,
            'invoice_number' => 'INV-S26-'.Str::random(5),
            'issue_date' => now()->toDateString(),
            'total_amount' => 500,
        ]);

        $ownerRecordB = Owner::query()->where('user_id', $ownerB->id)->where('company_id', $companyB->id)->firstOrFail();
        $assignmentB = TaskAssignment::query()->create([
            'company_id' => $companyB->id,
            'employee_id' => $empB->id,
            'assignment_date' => now()->toDateString(),
        ]);

        // 1. Operational notification via NotificationDispatcher::send() with Notification::fake()
        Notification::fake();
        $notification = new BaseSystemNotification(eventKey: 'InvoiceCreated', customTitle: 'New Invoice', customMessage: 'Body');
        NotificationDispatcher::send($invoiceB, $notification);

        Notification::assertSentToTimes($ownerB, BaseSystemNotification::class, 1);
        Notification::assertSentToTimes($supervisorB, BaseSystemNotification::class, 1);
        Notification::assertNotSentTo($ordinaryStaffA->user, BaseSystemNotification::class);

        // 2. Ownership notification stays restricted to real owner (NOT supervisor)
        Notification::fake();
        NotificationDispatcher::send($ownerRecordB, new BaseSystemNotification(eventKey: 'OwnerUpdated', customTitle: 'Owner', customMessage: 'Body'));
        Notification::assertSentToTimes($ownerB, BaseSystemNotification::class, 1);
        Notification::assertNotSentTo($supervisorB, BaseSystemNotification::class);

        // 3. Protected TaskAssignment notification stays restricted (NOT supervisor)
        Notification::fake();
        NotificationDispatcher::send($assignmentB, new BaseSystemNotification(
            eventKey: 'TaskAssigned',
            customTitle: 'Task',
            customMessage: 'Body',
            context: ['routing_mode' => 'task_assignment_targeted', 'expected_employee_id' => $empB->id],
        ));
        Notification::assertSentToTimes($ownerB, BaseSystemNotification::class, 1);
        Notification::assertSentToTimes($empB->user, BaseSystemNotification::class, 1);
        Notification::assertNotSentTo($supervisorB, BaseSystemNotification::class);

        // 4. Deferred notification re-checks live eligibility in BaseSystemNotification::shouldSend()
        $deferredNotification = new BaseSystemNotification(
            eventKey: 'InvoiceCreated',
            customTitle: 'New Invoice',
            customMessage: 'Body',
            recordType: Invoice::class,
            recordId: $invoiceB->id,
        );
        $this->assertTrue($deferredNotification->shouldSend($supervisorB, 'database'));

        // Revoke supervision without manual cache clear -> deferred delivery is blocked immediately
        $layer3B->companies()->sync([]);
        $this->assertFalse($deferredNotification->shouldSend($supervisorB, 'database'));
    }

    public function test_invoice_form_employee_options_require_authorized_company_branch_and_revalidate_on_save(): void
    {
        [$companyA, $branchA, $companyB, $branchB, $ownerB, $supervisorB] = $this->createOrgScenario();
        $companyC = Company::query()->create(['trade_name' => 'Company C', 'status' => 'active']);
        $branchC = Branch::query()->create(['company_id' => $companyC->id, 'name' => 'Branch C1', 'status' => 'active']);
        $branchB2 = Branch::query()->create(['company_id' => $companyB->id, 'name' => 'Branch B2', 'status' => 'active']);

        $empB1 = $this->createEmployee($companyB, $branchB, 'Emp B1');
        $empB2 = $this->createEmployee($companyB, $branchB2, 'Emp B2');
        $empC = $this->createEmployee($companyC, $branchC, 'Emp C');

        // Staff restricted to Company B + Branch B1 with create_invoice & update_invoice
        $branchStaffB1 = $empB1->user;
        $branchStaffB1->givePermissionTo(['create_invoice', 'update_invoice']);
        $this->actingAs($branchStaffB1);

        // 1. Before selecting company -> empty options (never leaks Company C or Company B employees)
        $this->assertSame([], InvoiceForm::getEmployeeOptions(null));
        $this->assertSame([], InvoiceForm::getCreatorOptions(null));

        // 2. Selecting unauthorized Company C -> empty options
        $this->assertSame([], InvoiceForm::getEmployeeOptions($companyC->id));

        // 3. Selecting authorized Company B -> restricted to Branch B1 only (Branch B2 excluded)
        $optionsB = InvoiceForm::getEmployeeOptions($companyB->id);
        $this->assertArrayHasKey($empB1->id, $optionsB);
        $this->assertArrayNotHasKey($empB2->id, $optionsB);
        $this->assertArrayNotHasKey($empC->id, $optionsB);

        // 4. Selecting another branch (Branch B2) by branch-restricted user -> empty options
        $this->assertSame([], InvoiceForm::getEmployeeOptions($companyB->id, $branchB2->id));

        // 5. CreateInvoice save re-validates employee_id against company & branch scope
        $createPage = new class extends CreateInvoice
        {
            public function runMutate(array $data): array
            {
                return $this->mutateFormDataBeforeCreate($data);
            }
        };

        try {
            $createPage->runMutate([
                'company_id' => $companyB->id,
                'branch_id' => $branchB->id,
                'employee_id' => $empC->id,
            ]);
            $this->fail('Expected AuthorizationException when saving invoice with out-of-company employee_id.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        try {
            $createPage->runMutate([
                'company_id' => $companyB->id,
                'branch_id' => $branchB->id,
                'employee_id' => $empB2->id,
            ]);
            $this->fail('Expected AuthorizationException when saving invoice with out-of-branch employee_id.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $validPayload = $createPage->runMutate([
            'company_id' => $companyB->id,
            'branch_id' => $branchB->id,
            'employee_id' => $empB1->id,
        ]);
        $this->assertSame($empB1->id, $validPayload['employee_id']);
    }

    public function test_layer3_supervision_batch_and_live_eligibility_rules_are_identical(): void
    {
        [$companyA, $branchA, $companyB, $branchB, $ownerB, $supervisorB, $layer3B] = $this->createOrgScenario();

        // Case 1: Temporary employee via employment_type = TEMPORARY (is_temporary = false)
        $tempEmp = $this->createEmployee($companyA, $branchA, 'Temp Supervisor');
        $tempEmp->update([
            'department_id' => $layer3B->id,
            'employment_type' => EmploymentType::TEMPORARY,
            'is_temporary' => false,
        ]);

        // Case 2: Foreign employee account with conflicting Saudi nationality detail
        $foreignUser = User::query()->create([
            'name' => 'Foreign Conflicting',
            'email' => 'foreign-conflict-'.Str::random(5).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::FOREIGN_EMPLOYEE,
            'company_id' => $companyA->id,
            'branch_id' => $branchA->id,
            'status' => 'active',
        ]);
        $foreignEmp = Employee::query()->create([
            'user_id' => $foreignUser->id,
            'company_id' => $companyA->id,
            'branch_id' => $branchA->id,
            'department_id' => $layer3B->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);
        EmployeeDetail::query()->create(['employee_id' => $foreignEmp->id, 'nationality' => 'Saudi']);

        // Case 3: Supervisor in structurally invalid hierarchy (Layer 2 is_global = false via legacy/DB state)
        $badLayer1 = Department::query()->create(['name' => 'Bad Group', 'is_global' => true, 'status' => 'active']);
        $badLayer2 = Department::query()->create(['name' => 'Bad Main', 'parent_id' => $badLayer1->id, 'is_global' => true, 'status' => 'active']);
        $badLayer3 = Department::query()->create(['name' => 'Bad Sub', 'parent_id' => $badLayer2->id, 'is_global' => false, 'status' => 'active']);
        $badLayer3->companies()->sync([$companyB->id]);
        DB::table('departments')->where('id', $badLayer2->id)->update(['is_global' => false]);
        $badHierarchyEmp = $this->createEmployee($companyA, $branchA, 'Bad Hierarchy Sup');
        $badHierarchyEmp->update(['department_id' => $badLayer3->id]);

        $supervision = app(Layer3CompanySupervisionService::class);
        $auth = app(CompanyAuthorizationService::class);

        $batchSupervisors = $supervision->resolveSupervisorUserIdsForCompany($companyB->id);

        // Eligible Saudi supervisor -> both batch and live allow
        $this->assertTrue(isset($batchSupervisors[$supervisorB->id]));
        $this->assertTrue($auth->managesCompany($supervisorB, $companyB->id, fresh: true));

        // All 3 ineligible cases -> BOTH batch and live deny
        foreach ([$tempEmp->user, $foreignUser, $badHierarchyEmp->user] as $ineligibleUser) {
            $this->assertFalse(isset($batchSupervisors[$ineligibleUser->id]), 'Batch check must reject '.$ineligibleUser->name);
            $this->assertFalse($auth->managesCompany($ineligibleUser, $companyB->id, fresh: true), 'Live check must reject '.$ineligibleUser->name);
        }

        // NotificationRecipientService::getQualifiedRecipients matches live eligibility
        $invoiceB = Invoice::query()->create([
            'company_id' => $companyB->id,
            'branch_id' => $branchB->id,
            'invoice_number' => 'INV-PARITY-'.Str::random(5),
            'issue_date' => now()->toDateString(),
            'total_amount' => 250,
        ]);
        $recipientIds = NotificationRecipientService::getQualifiedRecipients($invoiceB)->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$ownerB->id, $supervisorB->id], $recipientIds);
    }

    public function test_notification_recipient_resolution_has_no_n_plus_one_for_users_with_update_invoice_permission(): void
    {
        [$companyA, $branchA, $companyB, $branchB, $ownerB, $supervisorB] = $this->createOrgScenario();

        $invoiceB = Invoice::query()->create([
            'company_id' => $companyB->id,
            'branch_id' => $branchB->id,
            'invoice_number' => 'INV-N1-PERM-'.Str::random(5),
            'issue_date' => now()->toDateString(),
            'total_amount' => 600,
        ]);

        // Seed 1 permitted staff in Company B and 1 permitted staff in Company A
        $staffB0 = $this->createEmployee($companyB, $branchB, 'Perm Staff B0');
        $staffB0->user->givePermissionTo('update_invoice');
        $staffA0 = $this->createEmployee($companyA, $branchA, 'Perm Staff A0');
        $staffA0->user->givePermissionTo('update_invoice');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $smallRecipients = NotificationRecipientService::getQualifiedRecipients($invoiceB);
        $smallQueryCount = count(DB::getQueryLog());

        // Add 20 MORE staff users who actually hold update_invoice (10 in Company B, 10 in Company A)
        $expectedBIds = [$ownerB->id, $supervisorB->id, $staffB0->user->id];
        for ($i = 1; $i <= 10; $i++) {
            $empB = $this->createEmployee($companyB, $branchB, 'Perm Staff B'.$i);
            $empB->user->givePermissionTo('update_invoice');
            $expectedBIds[] = $empB->user->id;

            $empA = $this->createEmployee($companyA, $branchA, 'Perm Staff A'.$i);
            $empA->user->givePermissionTo('update_invoice');
        }

        DB::flushQueryLog();
        $largeRecipients = NotificationRecipientService::getQualifiedRecipients($invoiceB);
        $largeQueryCount = count(DB::getQueryLog());

        $this->assertEqualsCanonicalizing([$ownerB->id, $supervisorB->id, $staffB0->user->id], $smallRecipients->pluck('id')->all());
        $this->assertEqualsCanonicalizing($expectedBIds, $largeRecipients->pluck('id')->all());

        // Query count must stay O(1) as permitted users scale by +20
        $this->assertLessThanOrEqual($smallQueryCount, $largeQueryCount);
        $this->assertLessThanOrEqual(20, $largeQueryCount);
    }

    public function test_edit_invoice_livewire_rejects_company_change_without_saving_items(): void
    {
        [$companyA, $branchA, $companyB, $branchB, $ownerB, $supervisorB, $layer3B] = $this->createOrgScenario();

        $invoiceB = Invoice::query()->create([
            'company_id' => $companyB->id,
            'branch_id' => $branchB->id,
            'invoice_number' => 'INV-LW-'.Str::random(5),
            'issue_date' => now()->toDateString(),
            'total_amount' => 100,
        ]);

        $item = InvoiceItem::query()->create([
            'invoice_id' => $invoiceB->id,
            'item_name' => 'Original Service',
            'quantity' => 1,
            'unit_price' => 100,
            'tax_rate' => 0,
        ]);

        $this->actingAs($supervisorB);

        // 1. Tampering company_id to unauthorized Company A while editing items must not persist items
        $livewire = Livewire::test(EditInvoice::class, ['record' => $invoiceB->getRouteKey()])
            ->set('data.company_id', $companyA->id)
            ->set('data.branch_id', $branchA->id)
            ->set("data.items.record-{$item->id}.item_name", 'Tampered Service')
            ->set("data.items.record-{$item->id}.unit_price", 999);

        try {
            $livewire->call('save');
        } catch (AuthorizationException) {
            // Rejected by beforeSave authorization
        }

        $invoiceB->refresh();
        $item->refresh();
        $this->assertSame($companyB->id, (int) $invoiceB->company_id);
        $this->assertSame($branchB->id, (int) $invoiceB->branch_id);
        $this->assertSame('Original Service', $item->item_name);
        $this->assertSame(100.0, (float) $item->unit_price);
        $this->assertSame(1, $invoiceB->items()->count());

        // 2. Live supervision revocation AFTER form mount and BEFORE save() must fail in beforeSave()
        //    with full DB transaction rollback and ZERO partial item persistence
        $livewireRevoked = Livewire::test(EditInvoice::class, ['record' => $invoiceB->getRouteKey()])
            ->set("data.items.record-{$item->id}.item_name", 'Revoked Tampered Service')
            ->set("data.items.record-{$item->id}.unit_price", 777);

        $layer3B->companies()->sync([]);

        $livewireRevoked->call('save')->assertForbidden();

        $invoiceB->refresh();
        $item->refresh();
        $this->assertSame('Original Service', $item->item_name);
        $this->assertSame(100.0, (float) $item->unit_price);
        $this->assertSame(1, $invoiceB->items()->count());
    }

    public function test_branchless_invoice_and_branchless_employee_match_live_and_dropdown_rules(): void
    {
        [$companyA, $branchA, $companyB, $branchB, $ownerB, $supervisorB] = $this->createOrgScenario();

        // 1. Branch-restricted staff with update_invoice + branchless invoice -> BOTH batch & live deny
        $branchStaff = $this->createEmployee($companyB, $branchB, 'Branch Staff B1');
        $branchStaff->user->givePermissionTo('update_invoice');

        $branchlessInvoice = Invoice::query()->create([
            'company_id' => $companyB->id,
            'branch_id' => null,
            'invoice_number' => 'INV-NOBR-'.Str::random(5),
            'issue_date' => now()->toDateString(),
            'total_amount' => 150,
        ]);

        $batchRecipientIds = NotificationRecipientService::getQualifiedRecipients($branchlessInvoice)->pluck('id')->all();
        $this->assertNotContains($branchStaff->user->id, $batchRecipientIds);

        $deferredNotification = new BaseSystemNotification(
            eventKey: 'InvoiceCreated',
            customTitle: 'Branchless Invoice',
            customMessage: 'Body',
            recordType: Invoice::class,
            recordId: $branchlessInvoice->id,
        );
        $this->assertFalse($deferredNotification->shouldSend($branchStaff->user, 'database'));

        // 2. Branchless employee in Company B must NOT appear in branch-filtered options AND must be rejected on save
        $branchlessUser = User::query()->create([
            'name' => 'Branchless Emp B',
            'email' => 'branchless-b-'.Str::random(5).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'company_id' => $companyB->id,
            'branch_id' => null,
            'status' => 'active',
        ]);
        $branchlessEmp = Employee::query()->create([
            'user_id' => $branchlessUser->id,
            'company_id' => $companyB->id,
            'branch_id' => null,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);

        $this->actingAs($supervisorB);
        $branchOptions = InvoiceForm::getEmployeeOptions($companyB->id, $branchB->id);
        $this->assertArrayNotHasKey($branchlessEmp->id, $branchOptions);

        try {
            InvoiceForm::assertEmployeeBelongsToScope($branchlessEmp->id, $companyB->id, $branchB->id, $supervisorB);
            $this->fail('Expected AuthorizationException when saving branchless employee on branch-bound invoice.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // 3. CompanyAuthorizationService::hasExplicitPermission() reuses unified request cache
        //    and invalidates immediately when permissions/roles are revoked or re-granted in the same request
        $auth = app(CompanyAuthorizationService::class);
        $this->assertTrue($auth->hasExplicitPermission($branchStaff->user, 'update_invoice'));
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertTrue($auth->hasExplicitPermission($branchStaff->user, 'update_invoice'));
        $this->assertCount(0, DB::getQueryLog());

        $branchStaff->user->revokePermissionTo('update_invoice');
        $this->assertFalse($auth->hasExplicitPermission($branchStaff->user, 'update_invoice'));
        $this->assertFalse($auth->hasExplicitPermission($branchStaff->user, 'update_invoice', fresh: true));

        $branchStaff->user->givePermissionTo('update_invoice');
        $this->assertTrue($auth->hasExplicitPermission($branchStaff->user, 'update_invoice'));
    }

    /**
     * @return array{0: Company, 1: Branch, 2: Company, 3: Branch, 4: User, 5: User, 6: Department}
     */
    private function createOrgScenario(): array
    {
        $companyA = Company::query()->create(['trade_name' => 'Company A', 'status' => 'active']);
        $companyB = Company::query()->create(['trade_name' => 'Company B', 'status' => 'active']);

        $branchA = Branch::query()->create(['company_id' => $companyA->id, 'name' => 'Branch A1', 'status' => 'active']);
        $branchB = Branch::query()->create(['company_id' => $companyB->id, 'name' => 'Branch B1', 'status' => 'active']);

        $layer1 = Department::query()->create(['name' => 'Group', 'is_global' => true, 'status' => 'active']);
        $layer2 = Department::query()->create(['name' => 'Main', 'parent_id' => $layer1->id, 'is_global' => true, 'status' => 'active']);
        $layer3B = Department::query()->create(['name' => 'Sub B', 'parent_id' => $layer2->id, 'is_global' => true, 'status' => 'active']);
        $layer3B->companies()->sync([$companyB->id]);

        $ownerB = User::query()->create([
            'name' => 'Owner B',
            'email' => 'owner-b-'.Str::random(5).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::OWNER,
            'status' => 'active',
        ]);
        Owner::query()->create([
            'user_id' => $ownerB->id,
            'company_id' => $companyB->id,
            'ownership_percentage' => 100,
            'status' => 'active',
        ]);

        $supervisorB = User::query()->create([
            'name' => 'Supervisor B',
            'email' => 'sup-b-'.Str::random(5).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'company_id' => $companyA->id,
            'branch_id' => $branchA->id,
            'status' => 'active',
        ]);
        $supEmp = Employee::query()->create([
            'user_id' => $supervisorB->id,
            'company_id' => $companyA->id,
            'branch_id' => $branchA->id,
            'department_id' => $layer3B->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);
        EmployeeDetail::query()->create(['employee_id' => $supEmp->id, 'nationality' => 'Saudi']);

        return [$companyA, $branchA, $companyB, $branchB, $ownerB, $supervisorB, $layer3B];
    }

    private function createEmployee(Company $company, Branch $branch, string $name): Employee
    {
        $user = User::query()->create([
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::random(5).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'status' => 'active',
        ]);

        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);

        EmployeeDetail::query()->create(['employee_id' => $employee->id, 'nationality' => 'Saudi']);

        return $employee;
    }
}
