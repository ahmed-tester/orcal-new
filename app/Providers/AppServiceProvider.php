<?php

namespace App\Providers;

use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Filament\Navigation\OrderedNavigationManager;
use App\Filament\Support\DatePickerPaste;
use App\Interfaces\SmsServiceInterface;
use App\Models\Attendance;
use App\Models\AttendanceDevice;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\DailyJournal;
use App\Models\Debt;
use App\Models\DebtCollection;
use App\Models\Department;
use App\Models\Directives\Directive;
use App\Models\Directives\DirectiveCategory;
use App\Models\Employee;
use App\Models\EmployeeReward;
use App\Models\Faq;
use App\Models\ForeignEmployee;
use App\Models\Installment;
use App\Models\InstallmentPayment;
use App\Models\InstallmentType;
use App\Models\Invoice;
use App\Models\InvoiceType;
use App\Models\JobTitle;
use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\LoanFundMemberPayment;
use App\Models\Mail\MailAccount;
use App\Models\Mail\MailAttachment;
use App\Models\Mail\MailCategory;
use App\Models\Mail\MailConversation;
use App\Models\Mail\MailExclusionKeyword;
use App\Models\Mail\MailImportanceKeyword;
use App\Models\Mail\MailMessage;
use App\Models\Mail\MailTrustedDomain;
use App\Models\Mail\MailTrustedEmail;
use App\Models\Offer;
use App\Models\OfficialLetter;
use App\Models\Owner;
use App\Models\PaymentCollectionItem;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\FinancialApprovalRequestLog;
use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\PerformanceEscalation;
use App\Models\PosDevice;
use App\Models\SaudiEmployee;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\Setting;
use App\Models\SupervisionShift;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\TemporaryEmployee;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Models\WeeklyNote;
use App\Notifications\BaseSystemNotification;
use App\Observers\CompanyAuthorizationCacheObserver;
use App\Policies\AttendanceDevicePolicy;
use App\Policies\AttendancePolicy;
use App\Policies\BranchPolicy;
use App\Policies\CompanyPolicy;
use App\Policies\CustomerPolicy;
use App\Policies\DailyJournalPolicy;
use App\Policies\DebtCollectionPolicy;
use App\Policies\DebtPolicy;
use App\Policies\DepartmentPolicy;
use App\Policies\DirectiveCategoryPolicy;
use App\Policies\DirectivePolicy;
use App\Policies\EmployeePolicy;
use App\Policies\EmployeeRewardPolicy;
use App\Policies\FaqPolicy;
use App\Policies\ForeignEmployeePolicy;
use App\Policies\InstallmentPaymentPolicy;
use App\Policies\InstallmentPolicy;
use App\Policies\InstallmentTypePolicy;
use App\Policies\InvoicePolicy;
use App\Policies\InvoiceTypePolicy;
use App\Policies\JobTitlePolicy;
use App\Policies\LeavePolicy;
use App\Policies\LeaveTypePolicy;
use App\Policies\LoanFundMemberPaymentPolicy;
use App\Policies\Mail\MailAccountPolicy;
use App\Policies\Mail\MailAttachmentPolicy;
use App\Policies\Mail\MailCategoryPolicy;
use App\Policies\Mail\MailConversationPolicy;
use App\Policies\Mail\MailMessagePolicy;
use App\Policies\Mail\MailRulePolicy;
use App\Policies\OfferPolicy;
use App\Policies\OfficialLetterPolicy;
use App\Policies\OwnerPolicy;
use App\Policies\PaymentCollectionItemPolicy;
use App\Policies\PayrollRecordPolicy;
use App\Policies\PerformanceEscalationPolicy;
use App\Policies\PosDevicePolicy;
use App\Policies\RolePolicy;
use App\Policies\SaudiEmployeePolicy;
use App\Policies\ServicePolicy;
use App\Policies\ServiceTransactionPolicy;
use App\Policies\SettingPolicy;
use App\Policies\SupervisionShiftPolicy;
use App\Policies\TaskAssignmentPolicy;
use App\Policies\TaskPolicy;
use App\Policies\TemporaryEmployeePolicy;
use App\Policies\TreasuryTransactionPolicy;
use App\Policies\UserPolicy;
use App\Policies\WeeklyNotePolicy;
use App\Services\Authorization\AuthorizationContextResolver;
use App\Services\Authorization\AuthorizationRequestCache;
use App\Services\Authorization\LivePermissionReader;
use App\Services\CompanyAuthorizationService;
use App\Services\HijriDateService;
use App\Services\Layer3CompanySupervisionService;
use App\Services\Notifications\OperationsNotificationDiagnostics;
use App\Services\Notifications\SmsService;
use App\Services\Panel\DashboardAccessService;
use App\Services\Panel\SidebarBadgeService;
use App\Services\Performance\PerformanceDashboardDiagnostics;
use Filament\Actions\DeleteBulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Navigation\NavigationManager;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Opcodes\LogViewer\Facades\LogViewer;
use Opcodes\LogViewer\LogViewerServiceProvider;
use Spatie\Permission\Events\PermissionAttached;
use Spatie\Permission\Events\PermissionDetached;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(
            SmsServiceInterface::class,
            SmsService::class
        );

        $this->app->scoped(DashboardAccessService::class);
        $this->app->scoped(AuthorizationRequestCache::class);
        $this->app->scoped(LivePermissionReader::class);
        $this->app->scoped(AuthorizationContextResolver::class);
        $this->app->scoped(Layer3CompanySupervisionService::class);
        $this->app->scoped(CompanyAuthorizationService::class);

        $this->app->scoped(
            NavigationManager::class,
            OrderedNavigationManager::class,
        );

        $this->app->scoped(
            NavigationManager::class,
            OrderedNavigationManager::class,
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function run(): void
    {
        //
    }

    public function boot(): void
    {
        Event::listen(QueryExecuted::class, function (QueryExecuted $event): void {
            PerformanceDashboardDiagnostics::current()?->recordQuery((float) $event->time);
        });

        Event::listen(
            NotificationSent::class,
            function (NotificationSent $event): void {
                if ($event->notification instanceof BaseSystemNotification && $event->channel === 'database') {
                    OperationsNotificationDiagnostics::notification('database_saved', $event->notification, [
                        'recipient_id' => $event->notifiable->getKey(),
                    ]);
                }
            },
        );

        Event::listen(
            [
                'eloquent.created: *',
                'eloquent.deleted: *',
                'eloquent.restored: *',
                'eloquent.forceDeleted: *',
            ],
            static function (string $eventName, array $data): void {
                $model = $data[0] ?? null;

                if ($model instanceof Model) {
                    SidebarBadgeService::invalidateForModel($model);
                }
            },
        );

        // if (request()->is('*upload-file*')) {
        //     $file = request()->file('files.0') ?? request()->file('uploaded_file');
        //     logger()->info('Upload diagnostic', [
        //         'file_exists' => $file !== null,
        //         'is_valid' => $file?->isValid(),
        //         'error_code' => $file?->getError(),
        //         'error_message' => $file?->getErrorMessage(),
        //         'upload_max_filesize' => ini_get('upload_max_filesize'),
        //         'post_max_size' => ini_get('post_max_size'),
        //         'upload_tmp_dir' => ini_get('upload_tmp_dir'),
        //         'temp_dir' => sys_get_temp_dir(),
        //     ]);
        // }

        // Super Admin has full bypass (except global Treasury hard-denies and Mail/Department exceptions);
        // company management authorization for Owners and Layer 3 supervisors is enforced in Policies via CompanyAuthorizationService.
        Gate::before(function ($user, $ability, $arguments = []) {
            if ($ability === 'deletePermanently') {
                return null;
            }

            if (in_array($ability, [
                'view_mail_inbox', 'reply_mail', 'manage_mail_rules', 'manage_mail_accounts',
                'run_mail_sync', 'review_mail', 'delete_mail',
            ], true)) {
                return null;
            }

            $subject = $arguments[0] ?? null;
            $subjectClass = is_object($subject) ? $subject::class : $subject;
            if ($subjectClass === Department::class) {
                return null;
            }
            if (is_string($subjectClass) && str_starts_with($subjectClass, 'App\\Models\\Mail\\')) {
                return null;
            }

            if (! $user instanceof User) {
                return null;
            }

            if (TreasuryTransactionPolicy::isGloballyHardDenied($ability, $subject)
                || InvoicePolicy::isGloballyHardDenied($ability, $subject)
                || TaskAssignmentPolicy::isGloballyHardDenied($ability, $subject)) {
                return false;
            }

            if ($user->isSuperAdmin()) {
                return true;
            }

            return null;
        });

        DeleteBulkAction::configureUsing(function (DeleteBulkAction $action): void {
            $action->authorizeIndividualRecords('delete');
        });

        // Role permission sync changes the pivot without saving the role, even for an empty sync.
        Event::listen([PermissionAttached::class, PermissionDetached::class], static function (PermissionAttached|PermissionDetached $event): void {
            if ($event->model instanceof Role && app()->resolved(AuthorizationRequestCache::class)) {
                app(AuthorizationRequestCache::class)->invalidate();
            }
        });

        // Register Policies
        Role::observe(CompanyAuthorizationCacheObserver::class);
        Permission::observe(CompanyAuthorizationCacheObserver::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(Company::class, CompanyPolicy::class);
        Gate::policy(Branch::class, BranchPolicy::class);
        Gate::policy(Department::class, DepartmentPolicy::class);
        Gate::policy(JobTitle::class, JobTitlePolicy::class);
        Gate::policy(Owner::class, OwnerPolicy::class);
        Gate::policy(SaudiEmployee::class, SaudiEmployeePolicy::class);
        Gate::policy(ForeignEmployee::class, ForeignEmployeePolicy::class);
        Gate::policy(TemporaryEmployee::class, TemporaryEmployeePolicy::class);
        Gate::policy(Attendance::class, AttendancePolicy::class);
        Gate::policy(Leave::class, LeavePolicy::class);
        Gate::policy(LeaveType::class, LeaveTypePolicy::class);
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(Service::class, ServicePolicy::class);
        Gate::policy(Invoice::class, InvoicePolicy::class);
        Gate::policy(InvoiceType::class, InvoiceTypePolicy::class);
        Gate::policy(Offer::class, OfferPolicy::class);
        Gate::policy(Task::class, TaskPolicy::class);
        Gate::policy(TaskAssignment::class, TaskAssignmentPolicy::class);
        Gate::policy(WeeklyNote::class, WeeklyNotePolicy::class);
        Gate::policy(Setting::class, SettingPolicy::class);

        // Finance & Treasury Policies
        Gate::policy(PaymentCollectionItem::class, PaymentCollectionItemPolicy::class);
        Gate::policy(PosDevice::class, PosDevicePolicy::class);
        Gate::policy(TreasuryTransaction::class, TreasuryTransactionPolicy::class);
        Gate::policy(DailyJournal::class, DailyJournalPolicy::class);
        Gate::policy(EmployeeReward::class, EmployeeRewardPolicy::class);

        // Installments & Payroll Policies
        Gate::policy(Installment::class, InstallmentPolicy::class);
        Gate::policy(InstallmentPayment::class, InstallmentPaymentPolicy::class);
        Gate::policy(InstallmentType::class, InstallmentTypePolicy::class);
        Gate::policy(AttendanceDevice::class, AttendanceDevicePolicy::class);
        Gate::policy(PayrollRecord::class, PayrollRecordPolicy::class);

        $legacyPayrollAliases = [
            'App\\Models\\PayrollRecord' => PayrollRecord::class,
            'App\\Models\\PayrollPayment' => PayrollPayment::class,
            'App\\Models\\FinancialApprovalRequest' => FinancialApprovalRequest::class,
            'App\\Models\\FinancialApprovalRequestItem' => FinancialApprovalRequestItem::class,
            'App\\Models\\FinancialApprovalRequestLog' => FinancialApprovalRequestLog::class,
            'App\\Enums\\FinancialApprovalStatus' => FinancialApprovalStatus::class,
            'App\\Enums\\FinancialApprovalItemStatus' => FinancialApprovalItemStatus::class,
        ];
        foreach ($legacyPayrollAliases as $legacyClass => $currentClass) {
            if (! class_exists($legacyClass, false)) {
                class_alias($currentClass, $legacyClass);
            }
        }

        // FAQ Policy
        Gate::policy(Faq::class, FaqPolicy::class);

        // Core Employee & Additional Module Policies
        Gate::policy(Employee::class, EmployeePolicy::class);
        Gate::policy(Debt::class, DebtPolicy::class);
        Gate::policy(DebtCollection::class, DebtCollectionPolicy::class);
        Gate::policy(ServiceTransaction::class, ServiceTransactionPolicy::class);
        Gate::policy(SupervisionShift::class, SupervisionShiftPolicy::class);
        Gate::policy(OfficialLetter::class, OfficialLetterPolicy::class);
        Gate::policy(PerformanceEscalation::class, PerformanceEscalationPolicy::class);
        Gate::policy(LoanFundMemberPayment::class, LoanFundMemberPaymentPolicy::class);

        // Mail Inbox Policies
        Gate::policy(MailAccount::class, MailAccountPolicy::class);
        Gate::policy(MailMessage::class, MailMessagePolicy::class);
        Gate::policy(MailConversation::class, MailConversationPolicy::class);
        Gate::policy(MailAttachment::class, MailAttachmentPolicy::class);
        Gate::policy(MailTrustedEmail::class, MailRulePolicy::class);
        Gate::policy(MailTrustedDomain::class, MailRulePolicy::class);
        Gate::policy(MailImportanceKeyword::class, MailRulePolicy::class);
        Gate::policy(MailExclusionKeyword::class, MailRulePolicy::class);
        Gate::policy(MailCategory::class, MailCategoryPolicy::class);
        Gate::policy(Directive::class, DirectivePolicy::class);
        Gate::policy(DirectiveCategory::class, DirectiveCategoryPolicy::class);

        // Global Select Searchable Configuration for all Filament Forms and Tables
        Select::configureUsing(function (Select $select): void {
            $select->searchable()->preload();
        });

        SelectFilter::configureUsing(function (SelectFilter $filter): void {
            $filter->searchable()->preload();
        });

        // Global Automatic Hijri Date Hint for all DatePickers in the entire system
        DatePicker::configureUsing(function (DatePicker $datePicker): void {
            $datePicker->hint(function ($state) {
                if (blank($state)) {
                    return null;
                }
                try {
                    return '📅 هـ: '.HijriDateService::toHijri($state);
                } catch (\Throwable $e) {
                    return null;
                }
            })->hintColor('primary');

            DatePickerPaste::configure($datePicker);
        });

        // Authorize LogViewer for Super Admins and Owners
        rescue(function () {
            if (app()->bound('log-viewer') || class_exists(LogViewerServiceProvider::class)) {
                LogViewer::auth(function ($request) {
                    $user = $request->user();

                    return $user && ($user->isSuperAdmin() || $user->hasRole('super_admin'));
                });
            }
        }, null, false);
    }
}
