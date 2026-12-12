<?php

namespace Tests\Feature;

use App\Enums\TicketCategory;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Faq;
use App\Models\Setting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class EmployeePortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_portal_and_portal_renders_dynamic_data(): void
    {
        $this->get('/')->assertRedirect(route('filament.admin.auth.login'));

        Setting::set('site_name', 'مجموعة فواز الاختبارية', 'general', 'اسم النظام');
        Setting::query()->where('key', 'site_name')->update(['is_active' => true]);

        Setting::set('company_email', 'support@fawaz.test', 'general', 'البريد');
        Setting::query()->where('key', 'company_email')->update(['is_active' => true]);

        Setting::set('company_phone', '0500688150', 'general', 'الهاتف');
        Setting::query()->where('key', 'company_phone')->update(['is_active' => true]);

        Faq::create([
            'question' => 'السؤال الثاني',
            'answer' => 'إجابة السؤال الثاني',
            'sort_order' => 2,
            'is_active' => true,
        ]);

        Faq::create([
            'question' => 'السؤال الأول',
            'answer' => '<p>إجابة السؤال الأول</p><script>alert(1)</script>',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        Faq::create([
            'question' => 'سؤال معطل',
            'answer' => 'لا يجب أن يظهر',
            'sort_order' => 0,
            'is_active' => false,
        ]);

        $response = $this->get(route('filament.admin.auth.login'));

        $response->assertOk()
            ->assertSee('مجموعة فواز الاختبارية')
            ->assertSee('support@fawaz.test')
            ->assertSee('0500688150')
            ->assertSeeInOrder(['السؤال الأول', 'السؤال الثاني'])
            ->assertSee('<p>إجابة السؤال الأول</p>', false)
            ->assertDontSee('&lt;p&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('alert(1)', false)
            ->assertDontSee('سؤال معطل')
            ->assertDontSee('ساعات العمل')
            ->assertDontSee('d-lang')
            ->assertDontSee('فوزاز')
            ->assertSee('favicon.png')
            ->assertSee(__('portal.footer_copyright'));

        $this->assertStringContainsString('favicon.png', (string) Filament::getPanel('admin')->getFavicon());

        foreach (TicketCategory::cases() as $category) {
            $response->assertSee($category->value);
            $response->assertSee($category->getLabel());
        }
    }

    public function test_user_can_sign_in_with_email_or_phone_and_stays_on_portal(): void
    {
        $user = User::factory()->create([
            'name' => 'أحمد محمد',
            'email' => 'Ahmed.User@Fawaz.test',
            'phone' => '0551234567',
            'password' => Hash::make('secret123'),
            'user_type' => UserType::ADMIN,
            'status' => 'active',
        ]);

        // Login with case-insensitive email
        $emailResponse = $this->postJson(route('portal.login'), [
            'login' => 'ahmed.user@fawaz.test',
            'password' => 'secret123',
        ]);

        $emailResponse->assertOk()
            ->assertJson([
                'ok' => true,
                'user' => [
                    'name' => 'أحمد محمد',
                    'can_access_panel' => true,
                ],
                'dashboard_url' => url('/'),
            ])
            ->assertJsonStructure(['csrf_token']);

        $this->assertAuthenticatedAs($user);

        // Visiting /login while authenticated stays on the portal instead of redirecting
        $portalView = $this->get(route('filament.admin.auth.login'));
        $portalView->assertOk()
            ->assertSee(__('portal.greeting', ['name' => 'أحمد محمد']))
            ->assertSee(__('portal.actions.go_to_dashboard'))
            ->assertSee(__('portal.actions.sign_out'));

        // Logout and verify phone login (local & international formats)
        $this->postJson(route('portal.logout'))
            ->assertOk()
            ->assertJson(['ok' => true])
            ->assertJsonStructure(['csrf_token']);

        $this->assertGuest();

        $this->postJson(route('portal.login'), [
            'login' => '+966551234567',
            'password' => 'secret123',
        ])->assertOk()
            ->assertJsonPath('user.name', 'أحمد محمد');

        $this->assertAuthenticatedAs($user);
    }

    public function test_active_user_without_panel_access_hides_dashboard_button_but_can_submit_ticket(): void
    {
        $company = Company::create([
            'trade_name' => 'شركة البوابة للاختبار',
            'company_number' => 'COM-PORTAL-01',
            'status' => 'active',
        ]);

        $user = User::factory()->create([
            'name' => 'موظف بدون لوحة',
            'email' => 'no.panel@fawaz.test',
            'password' => Hash::make('secret123'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);

        $employee = Employee::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'employee_number' => 'EMP-PORTAL-01',
            'employment_type' => 'full_time',
            'hire_date' => now()->toDateString(),
            'status' => 'active',
        ]);
        $employee->delete();

        $loginResponse = $this->postJson(route('portal.login'), [
            'login' => 'no.panel@fawaz.test',
            'password' => 'secret123',
        ]);

        $loginResponse->assertOk()
            ->assertJson([
                'ok' => true,
                'user' => [
                    'name' => 'موظف بدون لوحة',
                    'can_access_panel' => false,
                ],
                'dashboard_url' => null,
            ]);

        $this->assertAuthenticatedAs($user);

        $html = $this->get(route('filament.admin.auth.login'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="portal-dashboard-btn"[^>]*\bhidden\b/', $html);

        $ticketResponse = $this->postJson(route('portal.tickets.store'), [
            'category' => TicketCategory::HR->value,
            'subject' => 'طلب تعريف بالراتب',
            'description' => 'أحتاج خطاب تعريف بالراتب موجه للبنك.',
        ]);

        $ticketResponse->assertCreated()
            ->assertJson(['ok' => true]);

        $ticketNumber = $ticketResponse->json('ticket_number');
        $this->assertMatchesRegularExpression('/^TCK-\d{4}-\d{4}$/', (string) $ticketNumber);

        $this->assertDatabaseHas('tickets', [
            'ticket_number' => $ticketNumber,
            'user_id' => $user->id,
            'category' => TicketCategory::HR->value,
            'priority' => TicketPriority::MEDIUM->value,
            'status' => TicketStatus::OPEN->value,
            'subject' => 'طلب تعريف بالراتب',
        ]);
    }

    public function test_inactive_user_and_invalid_credentials_and_rate_limit_are_rejected(): void
    {
        User::factory()->create([
            'email' => 'inactive@fawaz.test',
            'password' => Hash::make('secret123'),
            'user_type' => UserType::ADMIN,
            'status' => 'inactive',
        ]);

        $this->postJson(route('portal.login'), [
            'login' => 'inactive@fawaz.test',
            'password' => 'secret123',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['login']);

        $this->assertGuest();

        User::factory()->create([
            'email' => 'active@fawaz.test',
            'password' => Hash::make('correct-password'),
            'user_type' => UserType::ADMIN,
            'status' => 'active',
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(route('portal.login'), [
                'login' => 'active@fawaz.test',
                'password' => 'wrong-password',
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['login']);
        }

        $rateLimited = $this->postJson(route('portal.login'), [
            'login' => 'active@fawaz.test',
            'password' => 'correct-password',
        ]);

        $rateLimited->assertStatus(422)
            ->assertJsonValidationErrors(['login']);

        $this->assertGuest();
    }

    public function test_guest_cannot_submit_ticket_and_authenticated_ticket_validation_works(): void
    {
        $this->postJson(route('portal.tickets.store'), [
            'category' => TicketCategory::TECHNICAL->value,
            'subject' => 'مشكلة دخول',
            'description' => 'تفاصيل المشكلة',
        ])->assertUnauthorized();

        $company = Company::create([
            'trade_name' => 'شركة التذاكر للاختبار',
            'company_number' => 'COM-PORTAL-02',
            'status' => 'active',
        ]);

        $user = User::factory()->create([
            'email' => 'staff@fawaz.test',
            'password' => Hash::make('secret123'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);

        Employee::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'employee_number' => 'EMP-PORTAL-02',
            'employment_type' => 'full_time',
            'hire_date' => now()->toDateString(),
            'status' => 'active',
        ]);

        $this->actingAs($user);

        $this->postJson(route('portal.tickets.store'), [
            'category' => 'invalid_category',
            'subject' => '',
            'description' => '',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['category', 'subject', 'description']);

        $response = $this->postJson(route('portal.tickets.store'), [
            'category' => TicketCategory::TECHNICAL->value,
            'subject' => 'مشكلة في البصمة',
            'description' => 'جهاز البصمة لا يسجل الحضور اليوم.',
        ]);

        $response->assertCreated()
            ->assertJson(['ok' => true]);

        $this->assertDatabaseHas('tickets', [
            'ticket_number' => $response->json('ticket_number'),
            'user_id' => $user->id,
            'company_id' => $company->id,
            'category' => TicketCategory::TECHNICAL->value,
            'subject' => 'مشكلة في البصمة',
        ]);
    }
}
