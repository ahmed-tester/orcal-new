<?php

namespace Tests\Feature;

use App\Enums\UserType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PageHeaderUtilityLayoutTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $_ENV['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = ':memory:';
        $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_SERVER['DB_DATABASE'] = ':memory:';

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function createSuperAdmin(): User
    {
        $role = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'active',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function bindRequestForPath(string $path): void
    {
        $request = Request::create($path, 'GET');
        $route = app('router')->getRoutes()->match($request);
        $request->setRouteResolver(fn () => $route);
        app()->instance('request', $request);
    }

    public function test_utility_actions_view_renders_combined_wrapper_on_non_dashboard_routes(): void
    {
        $user = $this->createSuperAdmin();
        $this->actingAs($user);
        $this->bindRequestForPath('/departments');

        $html = view('filament.page-header-utility-actions')->render();

        $this->assertStringContainsString('fi-header-utility-actions', $html);
        $this->assertStringContainsString('fi-header-back-button-wrap', $html);
        $this->assertStringContainsString('fi-header-favorite-button-wrap', $html);
    }

    public function test_utility_actions_view_renders_nothing_on_dashboard_route(): void
    {
        $user = $this->createSuperAdmin();
        $this->actingAs($user);
        $this->bindRequestForPath('/');

        $html = trim(view('filament.page-header-utility-actions')->render());

        $this->assertSame('', $html);
    }

    public function test_custom_sidebar_includes_unified_page_header_grid_css(): void
    {
        $user = $this->createSuperAdmin();
        $this->actingAs($user);

        $html = view('filament.custom-sidebar')->render();

        $this->assertStringContainsString('.fi-page-header-main-ctn > .fi-header', $html);
        $this->assertStringContainsString('.fi-header-utility-actions', $html);
        $this->assertStringContainsString('justify-content: flex-start !important;', $html);
    }
}
