<?php

// ─── Test, Demo & Setup Routes ───────────────────────────────────────────
// Registered through bootstrap/app.php with web and EnsureTestRouteAccess.

use App\Filament\Pages\CompanyDepartmentPerformance;
use App\Filament\Pages\SupervisorPerformance;
use App\Filament\Resources\PerformanceEscalations\PerformanceEscalationResource;
use App\Http\Middleware\EnsureTestRouteAccess;
use App\Models\Employee;
use App\Models\User;
use App\Services\Operations\OperationsPermissionService;
use App\Services\Performance\InstallmentCollectionDiagnostics;
use App\Services\Performance\PerformancePagePreviewService;
use Database\Seeders\DepartmentPerformanceDemoSeeder;
use Database\Seeders\OperationsDemoSeeder;
use Database\Seeders\PerformanceDashboardDemoSeeder;
use Database\Seeders\PerformanceEscalationDemoSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SupervisorPerformanceDemoSeeder;
use Database\Seeders\TicketsDemoSeeder;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

if (! EnsureTestRouteAccess::enabled()) {
    return;
}

// Operations Demo Seeder Route (for automated browser testing & manual UAT)
$seedOperationsDemoHandler = function () {
    // 1. Seed all system roles and base permissions
    (new RolesAndPermissionsSeeder)->run();

    // 2. Sync all operational workflow permissions (receipt, handover, disbursement, etc.)
    $opsPermissionsResult = OperationsPermissionService::syncPermissions();

    // 3. Seed demo organization, branch, accounts, supervision shift, customer, and services catalog
    $seeder = new OperationsDemoSeeder;
    $result = $seeder->run();

    // 4. Reset Spatie cached permissions
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    return response()->json([
        'status' => 'success',
        'message' => 'تم تجهيز بيئة اختبار الخدمات والموظفين والصلاحيات بنجاح. يمكنك تسجيل الدخول بالبيانات أدناه وبدء اختبار الخدمات مباشرة.',
        'uat_test_service' => [
            'name' => 'خدمة تجريبية لاختبار الدورة المالية (UAT 500/300)',
            'price' => 500,
            'default_gov_fee' => 300,
            'target_type' => 'employee (خدمة موظف)',
        ],
        'seeded_accounts' => [
            [
                'role_label' => 'المنفذ (موظف سعودي)',
                'email' => 'operator@orcal.test',
                'password' => 'password',
                'role' => 'موظف',
                'testing_step' => 'إنشاء المعاملة + قبض أولي نقد 500 + طلب توريد النقد واستخراج كود PIN + متابعة الأداء في «لوحتي»',
            ],
            [
                'role_label' => 'أمين الخزنة والمحاسب',
                'email' => 'finance@orcal.test',
                'password' => 'password',
                'role' => 'محاسب مالي',
                'testing_step' => 'تأكيد سند القبض المعلق + استلام وتأكيد النقد في الخزنة برقم الوصل وكود PIN (+500)',
            ],
            [
                'role_label' => 'مدير العمليات',
                'email' => 'ops.manager@orcal.test',
                'password' => 'password',
                'role' => 'مدير عمليات',
                'testing_step' => 'سداد الرسوم المباشر من الخزنة (-300) + فحص المطابقة وإكمال المعاملة + اعتماد مطالبات السداد الشخصي',
            ],
            [
                'role_label' => 'مشرف النوبة الميداني',
                'email' => 'ops.supervisor@orcal.test',
                'password' => 'password',
                'role' => 'مشرف عمليات',
                'testing_step' => 'مراجعة أداء المنفذ (نوبة إشراف نشطة ومربوطة بالمنفذ للشهر الحالي)',
            ],
            [
                'role_label' => 'الموظف المستفيد',
                'email' => 'beneficiary@orcal.test',
                'password' => 'password',
                'role' => 'موظف',
                'testing_step' => 'اختياره كـ «موظف مستفيد» في المعاملة للتأكد من فصل إنجاز المنفذ عن المستفيد',
            ],
            [
                'role_label' => 'مدير النظام الرئيسي',
                'email' => 'admin@admin.com',
                'password' => 'password',
                'role' => 'مدير عام / Super Admin',
                'testing_step' => 'الرقابة الشاملة وإدارة الصلاحيات والإعدادات',
            ],
        ],
        'quick_uat_workflow' => [
            'step_1' => 'سجل دخول بـ operator@orcal.test وافتح «الخدمات والمتابعة ← إنشاء»، اختر خدمة موظف والخدمة التجريبية (500/300) والمستفيد beneficiary، فعّل القبض عند الإنشاء (500 نقد) وطلب التوريد.',
            'step_2' => 'سجل دخول بـ finance@orcal.test وأكد سند القبض المعلق، ثم من «الخزنة ← استلام وتأكيد النقد» استلم النقد برقم الوصل وكود PIN المنفذ (+500 حركة خزنة).',
            'step_3' => 'سجل دخول بـ ops.manager@orcal.test وسدد الرسوم المباشرة (300) من الخزنة (-300 حركة خزنة)، واضغط «إعادة فحص المطابقة» لتكتمل المعاملة.',
            'step_4' => 'افتح «لوحتي» بـ operator@orcal.test لتجد المعاملة في المكتملة والنواقص محلولة، وافتح أداء المنفذ بـ ops.supervisor@orcal.test للتأكد من ظهورها في نوبة الإشراف.',
        ],
        'data' => $result,
    ]);
};

Route::get('/system/seed-operations-demo', $seedOperationsDemoHandler)->name('system.seed-operations-demo');
Route::get('/seed-operations-demo', $seedOperationsDemoHandler)->name('seed-operations-demo');

Route::match(['get', 'post'], '/system/seed-performance-demo', function (Request $request) {
    abort_unless(PerformanceDashboardDemoSeeder::isAvailable(), 404);

    if (! $request->user()) {
        return redirect()->guest(Filament::getPanel('admin')->getLoginUrl());
    }

    abort_unless($request->user()->isSuperAdmin(), 403);

    return view('system.seed-performance-demo', [
        'companies' => $request->isMethod('post') ? app(PerformanceDashboardDemoSeeder::class)->run() : [],
        'dashboardUrl' => CompanyDepartmentPerformance::getUrl(panel: 'admin'),
    ]);
})->name('system.seed-performance-demo');

Route::match(['get', 'post'], '/system/seed-department-performance-demo', function (Request $request) {
    abort_unless(PerformanceDashboardDemoSeeder::isAvailable(), 404);

    if (! $request->user()) {
        return redirect()->guest(Filament::getPanel('admin')->getLoginUrl());
    }

    abort_unless($request->user()->isSuperAdmin(), 403);

    try {
        $companies = $request->isMethod('post') ? app(DepartmentPerformanceDemoSeeder::class)->run() : [];
    } catch (DomainException $exception) {
        return redirect()->route('system.seed-department-performance-demo')->withErrors($exception->getMessage());
    }

    return view('system.seed-performance-demo', [
        'companies' => $companies,
        'dashboardUrl' => CompanyDepartmentPerformance::getUrl(panel: 'admin'),
        'translation' => 'performance.department_demo',
        'submitRoute' => 'system.seed-department-performance-demo',
    ]);
})->name('system.seed-department-performance-demo');

Route::match(['get', 'post'], '/system/seed-supervisor-performance-demo', function (Request $request) {
    abort_unless(PerformanceDashboardDemoSeeder::isAvailable(), 404);

    if (! $request->user()) {
        return redirect()->guest(Filament::getPanel('admin')->getLoginUrl());
    }

    abort_unless($request->user()->isSuperAdmin(), 403);

    try {
        $results = $request->isMethod('post') ? app(SupervisorPerformanceDemoSeeder::class)->run() : [];
    } catch (DomainException $exception) {
        return redirect()->route('system.seed-supervisor-performance-demo')->withErrors($exception->getMessage());
    }

    return view('system.seed-performance-demo', [
        'companies' => array_map(fn (array $result) => [
            'label' => __('supervisor_performance.demo.result', $result),
            'url' => SupervisorPerformance::getUrl([
                'companyId' => $result['companyId'],
                'supervisorId' => $result['supervisorId'],
                'month' => $result['month'],
            ], panel: 'admin'),
        ], $results),
        'dashboardUrl' => SupervisorPerformance::getUrl(panel: 'admin'),
        'dashboardLabel' => __('supervisor_performance.navigation'),
        'translation' => 'supervisor_performance.demo',
        'submitRoute' => 'system.seed-supervisor-performance-demo',
    ]);
})->name('system.seed-supervisor-performance-demo');

Route::match(['get', 'post'], '/system/seed-performance-escalation-demo', function (Request $request) {
    abort_unless(PerformanceEscalationDemoSeeder::isAvailable(), 404);

    if (! $request->user()) {
        return redirect()->guest(Filament::getPanel('admin')->getLoginUrl());
    }

    abort_unless($request->user()->isSuperAdmin(), 403);

    return view('system.seed-performance-demo', [
        'companies' => $request->isMethod('post') ? app(PerformanceEscalationDemoSeeder::class)->run() : [],
        'dashboardUrl' => CompanyDepartmentPerformance::getUrl(panel: 'admin'),
        'escalationsUrl' => PerformanceEscalationResource::getUrl(panel: 'admin'),
        'translation' => 'performance.escalation_demo',
        'submitRoute' => 'system.seed-performance-escalation-demo',
    ]);
})->name('system.seed-performance-escalation-demo');

Route::match(['get', 'post'], '/system/seed-tickets-demo', function (Request $request) {
    if (! $request->user()) {
        return redirect()->guest(Filament::getPanel('admin')->getLoginUrl());
    }

    abort_unless($request->user()->isSuperAdmin(), 403);

    return view('system.seed-performance-demo', [
        'companies' => $request->isMethod('post') ? app(TicketsDemoSeeder::class)->run() : [],
        'dashboardUrl' => CompanyDepartmentPerformance::getUrl(panel: 'admin'),
        'translation' => 'performance.tickets_demo',
        'submitRoute' => 'system.seed-tickets-demo',
    ]);
})->name('system.seed-tickets-demo');

// Operations Workflow Permissions & Roles Sync Routes
Route::get('/system/sync-operations-permissions', function () {
    $result = OperationsPermissionService::syncPermissions();

    return response()->json([
        'status' => 'success',
        'message' => __('services_tracking.permissions.sync_success'),
        'details' => $result,
    ]);
})->name('system.sync-operations-permissions');

// Route::get('/system/sync-supervise-task-team-permission', function () {
//     abort_unless(auth()->user()?->isSuperAdmin(), 403);

//     $permission = \Spatie\Permission\Models\Permission::firstOrCreate([
//         'name' => \App\Services\Tasks\EmployeePerformanceAccessService::SUPERVISE_PERMISSION,
//         'guard_name' => 'web',
//     ]);

//     app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

//     return response()->json([
//         'status' => 'success',
//         'permission' => $permission->name,
//         'created' => $permission->wasRecentlyCreated,
//     ]);
// })->name('system.sync-supervise-task-team-permission');

Route::get('/sync-operations-permissions', function () {
    (new RolesAndPermissionsSeeder)->run();
    $result = OperationsPermissionService::syncPermissions();

    return response()->json([
        'status' => 'success',
        'message' => 'All system roles and operations permissions seeded successfully',
        'details' => $result,
    ]);
})->name('sync-operations-permissions');

// Notification Test Route
Route::get('/test-notification', function () {
    $user = auth()->user()
        ?? User::where('email', 'finance@orcal.test')->first()
        ?? User::where('email', 'admin@admin.com')->first();

    if (! $user) {
        return response()->json(['status' => 'error', 'message' => 'No user found']);
    }

    Notification::make()
        ->title(__('services_tracking.notifications.test_title'))
        ->body(__('services_tracking.notifications.test_body'))
        ->icon('heroicon-o-bell-alert')
        ->status('success')
        ->sendToDatabase($user);

    return response()->json([
        'status' => 'success',
        'message' => 'Test notification sent to user: '.$user->email,
        'user_id' => $user->id,
    ]);
})->name('test-notification');

Route::get('/system/seed-directives-permissions', function () {
    abort_unless(auth()->user()?->isSuperAdmin(), 403);

    $permissions = [
        'view_any_directive',
        'create_directive',
        'update_directive',
        'delete_directive',
        'view_any_directive_category',
        'create_directive_category',
        'update_directive_category',
        'delete_directive_category',
    ];

    $results = [];
    foreach ($permissions as $name) {
        $permission = Permission::firstOrCreate([
            'name' => $name,
            'guard_name' => 'web',
        ]);

        $results[$name] = $permission->wasRecentlyCreated ? 'created' : 'exists';
    }

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return response()->json([
        'status' => 'success',
        'message' => 'Directives permissions synced successfully.',
        'permissions' => $results,
    ]);
})->name('system.seed-directives-permissions');

Route::get('/system/sync-document-renewal-permissions', function () {
    abort_unless(auth()->user()?->isSuperAdmin(), 403);

    $synced = \App\Services\Tasks\Renewals\RenewalDocumentRegistry::syncPermissionDefinitions();

    return response()->json([
        'status' => 'success',
        'message' => 'Document renewal permission definitions synced successfully (not auto-assigned to roles).',
        'permissions' => $synced,
    ]);
})->name('system.sync-document-renewal-permissions');

Route::get('/system/sync-solidarity-fund-statement-permissions', function () {
    abort_unless(auth()->user()?->isSuperAdmin(), 403);

    $results = [];
    foreach (['view_loan_fund_statement', 'view_rosca_fund_statement'] as $name) {
        $permission = Permission::firstOrCreate([
            'name' => $name,
            'guard_name' => 'web',
        ]);
        $results[$name] = $permission->wasRecentlyCreated ? 'created' : 'exists';
    }

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return response()->json([
        'status' => 'success',
        'message' => 'Solidarity and savings fund statement permissions synced successfully (not auto-assigned to roles).',
        'permissions' => $results,
    ]);
})->name('system.sync-solidarity-fund-statement-permissions');

// ─── Reverse Cleanup Routes (Super Admin Only, for Testing/Demo Cleanup) ─────

$cleanupOrphanApprovalRequests = function (array $requestIds): int {
    $deleted = 0;
    foreach (array_unique(array_filter($requestIds)) as $reqId) {
        $isPayroll = DB::table('financial_approval_requests')
            ->where('id', $reqId)
            ->where('source_type', 'payroll')
            ->exists();
        if (! $isPayroll) {
            continue;
        }

        $stillHas = DB::table('financial_approval_request_items')->where('request_id', $reqId)->exists()
            || DB::table('financial_approval_request_companies')->where('request_id', $reqId)->exists();
        if (! $stillHas) {
            $deleted += DB::table('financial_approval_requests')->where('id', $reqId)->delete();
        }
    }

    return $deleted;
};

$deleteServiceTransactionCascade = function (int $txId): array {
    $deleted = [];

    $receiptIds = Schema::hasTable('financial_receipts') && Schema::hasColumn('financial_receipts', 'service_transaction_id')
        ? DB::table('financial_receipts')->where('service_transaction_id', $txId)->pluck('id')->all()
        : [];

    if (! empty($receiptIds) && Schema::hasTable('cash_handover_items')) {
        $handoverIds = DB::table('cash_handover_items')->whereIn('financial_receipt_id', $receiptIds)->pluck('cash_handover_id')->unique()->all();
        $deleted['cash_handover_items'] = DB::table('cash_handover_items')->whereIn('financial_receipt_id', $receiptIds)->delete();
        foreach ($handoverIds as $handoverId) {
            if (! DB::table('cash_handover_items')->where('cash_handover_id', $handoverId)->exists()) {
                $deleted['cash_handovers'] = ($deleted['cash_handovers'] ?? 0) + DB::table('cash_handovers')->where('id', $handoverId)->delete();
            }
        }
    }

    if (Schema::hasTable('financial_disbursements') && Schema::hasColumn('financial_disbursements', 'service_transaction_id')) {
        $deleted['financial_disbursements'] = DB::table('financial_disbursements')->where('service_transaction_id', $txId)->delete();
    }

    if (! empty($receiptIds)) {
        $deleted['financial_receipts'] = DB::table('financial_receipts')->whereIn('id', $receiptIds)->delete();
    }

    if (Schema::hasTable('batch_deposit_items') && Schema::hasColumn('batch_deposit_items', 'service_transaction_id')) {
        $deleted['batch_deposit_items'] = DB::table('batch_deposit_items')->where('service_transaction_id', $txId)->delete();
    }
    if (Schema::hasTable('suspense_deposits') && Schema::hasColumn('suspense_deposits', 'allocated_service_transaction_id')) {
        DB::table('suspense_deposits')->where('allocated_service_transaction_id', $txId)->update(['allocated_service_transaction_id' => null]);
    }
    if (Schema::hasTable('unified_deficiency_tasks')) {
        $deleted['unified_deficiency_tasks'] = DB::table('unified_deficiency_tasks')->where('service_transaction_id', $txId)->delete();
    }
    if (Schema::hasTable('unified_audit_logs')) {
        $deleted['unified_audit_logs'] = DB::table('unified_audit_logs')->where('service_transaction_id', $txId)->delete();
    }
    if (Schema::hasTable('invoices') && Schema::hasColumn('invoices', 'service_transaction_id')) {
        $deleted['invoices'] = DB::table('invoices')->where('service_transaction_id', $txId)->delete();
    }
    if (Schema::hasTable('debts') && Schema::hasColumn('debts', 'service_transaction_id')) {
        $deleted['debts'] = DB::table('debts')->where('service_transaction_id', $txId)->delete();
    }

    $deleted['service_transactions'] = DB::table('service_transactions')->where('id', $txId)->delete();

    return array_filter($deleted);
};

$deleteUnusedUsers = function (array $userIds): int {
    if (empty($userIds)) {
        return 0;
    }

    $stillLinked = DB::table('employees')->whereIn('user_id', $userIds)->pluck('user_id')->all();
    $deletable = array_values(array_diff($userIds, $stillLinked));
    if (empty($deletable)) {
        return 0;
    }

    DB::table('model_has_roles')->where('model_type', User::class)->whereIn('model_id', $deletable)->delete();
    DB::table('model_has_permissions')->where('model_type', User::class)->whereIn('model_id', $deletable)->delete();

    return DB::table('users')->whereIn('id', $deletable)->delete();
};

Route::prefix('system/cleanup')->group(function () use ($cleanupOrphanApprovalRequests, $deleteServiceTransactionCascade, $deleteUnusedUsers) {
    Route::get('/service-transaction/{id}', function (int $id) use ($deleteServiceTransactionCascade) {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        abort_unless(DB::table('service_transactions')->where('id', $id)->exists(), 404, 'Service transaction not found.');

        $deleted = DB::transaction(fn () => $deleteServiceTransactionCascade($id));

        return response()->json(['status' => 'deleted', 'type' => 'service_transaction', 'id' => $id, 'deleted' => $deleted]);
    })->whereNumber('id')->name('system.cleanup.service-transaction');

    Route::get('/cash-handover/{id}', function (int $id) {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        abort_unless(DB::table('cash_handovers')->where('id', $id)->exists(), 404, 'Cash handover not found.');

        $deleted = DB::transaction(function () use ($id): array {
            $counts = [];
            $counts['cash_handover_items'] = DB::table('cash_handover_items')->where('cash_handover_id', $id)->delete();
            $counts['cash_handovers'] = DB::table('cash_handovers')->where('id', $id)->delete();

            return array_filter($counts);
        });

        return response()->json(['status' => 'deleted', 'type' => 'cash_handover', 'id' => $id, 'deleted' => $deleted]);
    })->whereNumber('id')->name('system.cleanup.cash-handover');

    Route::get('/payroll-record/{id}', function (int $id) use ($cleanupOrphanApprovalRequests) {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        abort_unless(DB::table('payroll_records')->where('id', $id)->exists(), 404, 'Payroll record not found.');

        $deleted = DB::transaction(function () use ($id, $cleanupOrphanApprovalRequests): array {
            $counts = [];
            $reqIds = DB::table('financial_approval_request_items')->where('payroll_record_id', $id)->pluck('request_id')->all();
            $counts['financial_approval_request_items'] = DB::table('financial_approval_request_items')->where('payroll_record_id', $id)->delete();
            $counts['financial_approval_requests'] = $cleanupOrphanApprovalRequests($reqIds);
            $counts['payroll_records'] = DB::table('payroll_records')->where('id', $id)->delete();

            return array_filter($counts);
        });

        return response()->json(['status' => 'deleted', 'type' => 'payroll_record', 'id' => $id, 'deleted' => $deleted]);
    })->whereNumber('id')->name('system.cleanup.payroll-record');

    Route::get('/approval-request/{id}', function (int $id) {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        abort_unless(DB::table('financial_approval_requests')->where('id', $id)->exists(), 404, 'Approval request not found.');

        $deleted = DB::transaction(function () use ($id): array {
            $counts = [];
            $counts['financial_approval_request_items'] = DB::table('financial_approval_request_items')->where('request_id', $id)->delete();
            $counts['financial_approval_request_companies'] = DB::table('financial_approval_request_companies')->where('request_id', $id)->delete();
            $counts['financial_approval_request_logs'] = DB::table('financial_approval_request_logs')->where('request_id', $id)->delete();
            $counts['financial_approval_requests'] = DB::table('financial_approval_requests')->where('id', $id)->delete();

            return array_filter($counts);
        });

        return response()->json(['status' => 'deleted', 'type' => 'approval_request', 'id' => $id, 'deleted' => $deleted]);
    })->whereNumber('id')->name('system.cleanup.approval-request');

    Route::get('/employee/{id}', function (int $id) use ($cleanupOrphanApprovalRequests, $deleteServiceTransactionCascade, $deleteUnusedUsers) {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $emp = DB::table('employees')->where('id', $id)->first();
        abort_unless($emp !== null, 404, 'Employee not found.');

        $deleted = DB::transaction(function () use ($id, $emp, $cleanupOrphanApprovalRequests, $deleteServiceTransactionCascade, $deleteUnusedUsers): array {
            $counts = [];
            $txIds = DB::table('service_transactions')->where('employee_id', $id)->orWhere('executed_by', $id)->pluck('id')->all();
            foreach ($txIds as $txId) {
                foreach ($deleteServiceTransactionCascade($txId) as $tbl => $cnt) {
                    $counts[$tbl] = ($counts[$tbl] ?? 0) + $cnt;
                }
            }

            $reqIds = DB::table('financial_approval_request_items')->where('employee_id', $id)->pluck('request_id')->all();
            $counts['financial_approval_request_items'] = ($counts['financial_approval_request_items'] ?? 0) + DB::table('financial_approval_request_items')->where('employee_id', $id)->delete();
            $counts['financial_approval_requests'] = ($counts['financial_approval_requests'] ?? 0) + $cleanupOrphanApprovalRequests($reqIds);
            $counts['payroll_records'] = DB::table('payroll_records')->where('employee_id', $id)->delete();
            $counts['invoices'] = ($counts['invoices'] ?? 0) + DB::table('invoices')->where('employee_id', $id)->delete();
            $counts['debts'] = ($counts['debts'] ?? 0) + DB::table('debts')->where('employee_id', $id)->delete();
            $counts['employee_details'] = DB::table('employee_details')->where('employee_id', $id)->delete();
            $counts['employees'] = DB::table('employees')->where('id', $id)->delete();

            if ($emp->user_id) {
                $counts['users'] = $deleteUnusedUsers([(int) $emp->user_id]);
            }

            return array_filter($counts);
        });

        return response()->json(['status' => 'deleted', 'type' => 'employee', 'id' => $id, 'deleted' => $deleted]);
    })->whereNumber('id')->name('system.cleanup.employee');

    Route::get('/company/{id}', function (int $id) use ($cleanupOrphanApprovalRequests, $deleteServiceTransactionCascade, $deleteUnusedUsers) {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        abort_unless(DB::table('companies')->where('id', $id)->exists(), 404, 'Company not found.');

        $deleted = DB::transaction(function () use ($id, $cleanupOrphanApprovalRequests, $deleteServiceTransactionCascade, $deleteUnusedUsers): array {
            $counts = [];
            $empIds = DB::table('employees')->where('company_id', $id)->pluck('id')->all();
            $userIds = DB::table('employees')->where('company_id', $id)->whereNotNull('user_id')->pluck('user_id')->all();

            $txIds = DB::table('service_transactions')->where('company_id', $id)->pluck('id')->all();
            foreach ($txIds as $txId) {
                foreach ($deleteServiceTransactionCascade($txId) as $tbl => $cnt) {
                    $counts[$tbl] = ($counts[$tbl] ?? 0) + $cnt;
                }
            }

            $reqIds = DB::table('financial_approval_request_companies')->where('company_id', $id)->pluck('request_id')
                ->merge(DB::table('financial_approval_request_items')->where('company_id', $id)->pluck('request_id'))
                ->unique()->values()->all();
            $counts['financial_approval_request_items'] = ($counts['financial_approval_request_items'] ?? 0) + DB::table('financial_approval_request_items')->where('company_id', $id)->delete();
            $counts['financial_approval_request_companies'] = DB::table('financial_approval_request_companies')->where('company_id', $id)->delete();
            $counts['financial_approval_requests'] = ($counts['financial_approval_requests'] ?? 0) + $cleanupOrphanApprovalRequests($reqIds);

            $counts['cash_handover_items'] = ($counts['cash_handover_items'] ?? 0) + DB::table('cash_handover_items')->where('company_id', $id)->delete();
            $counts['cash_handovers'] = ($counts['cash_handovers'] ?? 0) + DB::table('cash_handovers')->where('company_id', $id)->delete();
            $counts['invoices'] = ($counts['invoices'] ?? 0) + DB::table('invoices')->where('company_id', $id)->delete();
            $counts['debts'] = ($counts['debts'] ?? 0) + DB::table('debts')->where('company_id', $id)->delete();
            $counts['payroll_records'] = DB::table('payroll_records')->where('company_id', $id)->delete();
            $counts['financial_receipts'] = ($counts['financial_receipts'] ?? 0) + DB::table('financial_receipts')->where('company_id', $id)->delete();

            $counts['unified_deficiency_tasks'] = ($counts['unified_deficiency_tasks'] ?? 0) + DB::table('unified_deficiency_tasks')->where('company_id', $id)->delete();
            $counts['unified_audit_logs'] = ($counts['unified_audit_logs'] ?? 0) + DB::table('unified_audit_logs')->where('company_id', $id)->delete();
            $counts['company_attachments'] = DB::table('company_attachments')->where('company_id', $id)->delete();
            $counts['company_department'] = DB::table('company_department')->where('company_id', $id)->delete();

            if (! empty($empIds)) {
                $counts['employee_details'] = DB::table('employee_details')->whereIn('employee_id', $empIds)->delete();
            }
            $counts['employees'] = DB::table('employees')->where('company_id', $id)->delete();
            $counts['departments'] = DB::table('departments')->where('company_id', $id)->delete();
            $counts['users'] = $deleteUnusedUsers($userIds);
            $counts['companies'] = DB::table('companies')->where('id', $id)->delete();

            return array_filter($counts);
        });

        return response()->json(['status' => 'deleted', 'type' => 'company', 'id' => $id, 'deleted' => $deleted]);
    })->whereNumber('id')->name('system.cleanup.company');
});

$authorizePerformancePreview = function (Request $request) {
    if (! $request->user()) {
        if ($request->expectsJson()) {
            abort(401);
        }

        return redirect()->guest(Filament::getPanel('admin')->getLoginUrl());
    }

    abort_unless($request->user()->isSuperAdmin() && $request->user()->status === 'active', 403);

    return null;
};

Route::get('/system/diagnose-installment-collections', function (Request $request, InstallmentCollectionDiagnostics $diagnostics) use ($authorizePerformancePreview) {
    if ($redirect = $authorizePerformancePreview($request)) {
        return $redirect;
    }

    $request->merge([
        'date_from' => $request->input('date_from', today()->startOfMonth()->toDateString()),
        'date_to' => $request->input('date_to', today()->endOfMonth()->toDateString()),
        'company_id' => $request->filled('company_id') ? (array) $request->input('company_id') : [],
    ]);
    $filters = $request->validate([
        'date_from' => ['required', 'date_format:Y-m-d'],
        'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        'company_id' => ['array'],
        'company_id.*' => ['integer', 'distinct', 'exists:companies,id'],
        'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        'group' => ['nullable', Rule::in(InstallmentCollectionDiagnostics::GROUPS)],
        'vouchers' => ['sometimes', 'integer', 'min:1'],
        'contracts' => ['sometimes', 'integer', 'min:1'],
    ]);

    return response()->view('performance-preview.installment-collections', $diagnostics->report($filters))
        ->header('Cache-Control', 'private, no-store')
        ->header('X-Robots-Tag', 'noindex, nofollow');
})->name('system.diagnose-installment-collections');

$renderPerformancePreview = function (Request $request, User $targetUser, array $lookupMeta) {
    $filters = array_filter([
        'date_from' => $request->query('date_from'),
        'date_to' => $request->query('date_to'),
        'company_id' => $request->query('company_id'),
        'branch_id' => $request->query('branch_id'),
        'search' => $request->query('search'),
    ], fn ($value): bool => $value !== null && $value !== '');

    $departmentId = $request->filled('department_id') ? (int) $request->query('department_id') : null;
    $includeData = $request->has('include_data')
        ? filter_var($request->query('include_data'), FILTER_VALIDATE_BOOLEAN)
        : true;

    $html = $request->acceptsHtml() && ! $request->expectsJson() && $request->query('format') !== 'json';
    $report = $html ? $request->validate([
        'section' => ['sometimes', 'string', 'max:40'],
        'focus' => ['sometimes', 'integer', 'min:1'],
        'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
    ]) : null;

    $preview = PerformancePagePreviewService::inspectForUser(
        $targetUser,
        $filters,
        $departmentId,
        $includeData,
        $report,
    );

    if ($html) {
        $view = isset($report['section']) ? 'performance-preview.details' : 'performance-preview.report';

        return response()->view($view, $preview, 200, ['Cache-Control' => 'private, no-store', 'Vary' => 'Accept']);
    }

    return response()->json(['lookup' => $lookupMeta] + $preview, 200, [], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
};

Route::get('/system/performance-preview/employee/{employeeId}', function (Request $request, int $employeeId) use ($authorizePerformancePreview, $renderPerformancePreview) {
    if ($redirect = $authorizePerformancePreview($request)) {
        return $redirect;
    }

    $employee = Employee::query()
        ->withTrashed()
        ->with(['user.roles.permissions', 'user.permissions', 'user.employee.department', 'user.employee.branch', 'user.owners'])
        ->find($employeeId);

    if (! $employee || ! $employee->user) {
        return response()->json([
            'status' => 'error',
            'message' => 'Employee or linked user not found.',
            'employee_id' => $employeeId,
        ], 404, [], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    return $renderPerformancePreview($request, $employee->user, [
        'resolved_by' => 'employee_id',
        'requested_id' => $employeeId,
        'resolved_user_id' => $employee->user->id,
        'resolved_employee_id' => $employee->id,
    ]);
})->whereNumber('employeeId')->name('system.performance-preview.employee');

Route::get('/system/performance-preview/{userId}', function (Request $request, int $userId) use ($authorizePerformancePreview, $renderPerformancePreview) {
    if ($redirect = $authorizePerformancePreview($request)) {
        return $redirect;
    }

    $targetUser = User::query()
        ->with(['roles.permissions', 'permissions', 'employee.department', 'employee.branch', 'owners'])
        ->find($userId);

    if ($targetUser) {
        $lookup = [
            'resolved_by' => 'user_id',
            'requested_id' => $userId,
            'resolved_user_id' => $targetUser->id,
            'resolved_employee_id' => $targetUser->employee?->id,
        ];

        $otherEmployee = Employee::query()
            ->withTrashed()
            ->with('user:id,name')
            ->whereKey($userId)
            ->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', '!=', $targetUser->id))
            ->first();

        if ($otherEmployee) {
            $lookup['different_employee_with_same_id'] = [
                'employee_id' => $otherEmployee->id,
                'user_id' => $otherEmployee->user_id,
                'name' => $otherEmployee->user?->name,
                'employee_preview_url' => route('system.performance-preview.employee', ['employeeId' => $otherEmployee->id]),
            ];
        }

        return $renderPerformancePreview($request, $targetUser, $lookup);
    }

    $fallbackEmployee = Employee::query()
        ->withTrashed()
        ->with(['user.roles.permissions', 'user.permissions', 'user.employee.department', 'user.employee.branch', 'user.owners'])
        ->find($userId);

    if ($fallbackEmployee?->user) {
        return $renderPerformancePreview($request, $fallbackEmployee->user, [
            'resolved_by' => 'employee_id_fallback',
            'requested_id' => $userId,
            'resolved_user_id' => $fallbackEmployee->user->id,
            'resolved_employee_id' => $fallbackEmployee->id,
        ]);
    }

    return response()->json([
        'status' => 'error',
        'message' => 'User or employee not found.',
        'requested_id' => $userId,
        'user_id' => $userId,
    ], 404, [], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
})->whereNumber('userId')->name('system.performance-preview');
