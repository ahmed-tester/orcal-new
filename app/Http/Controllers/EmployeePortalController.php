<?php

namespace App\Http\Controllers;

use App\Enums\TicketCategory;
use App\Models\Faq;
use App\Models\Setting;
use App\Models\User;
use App\Services\Portal\EmployeePortalAuthService;
use App\Services\Portal\EmployeePortalTicketService;
use Filament\Facades\Filament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EmployeePortalController extends Controller
{
    public function __construct(
        private readonly EmployeePortalAuthService $authService,
        private readonly EmployeePortalTicketService $ticketService,
    ) {}

    /**
     * Render the employee portal landing and login view.
     */
    public function show(Request $request): View
    {
        $user = Filament::auth()->user();
        $panel = Filament::getPanel('admin');
        $canAccessPanel = $user instanceof User && $user->canAccessPanel($panel);

        $siteName = rescue(
            fn () => Setting::getActive('site_name') ?: Setting::getActive('system_name'),
            null,
            false
        ) ?: __('portal.default_brand_name');

        $contactEmail = rescue(fn () => Setting::getActive('company_email'), null, false);
        $contactPhone = rescue(fn () => Setting::getActive('company_phone'), null, false);

        $faqs = Faq::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $ticketCategories = collect(TicketCategory::cases())
            ->map(fn (TicketCategory $case): array => [
                'value' => $case->value,
                'label' => $case->getLabel(),
            ])
            ->all();

        $dashboardUrl = $panel->getUrl();

        $portalConfig = [
            'isAuthenticated' => $user instanceof User,
            'userName' => $user instanceof User ? $user->name : null,
            'canAccessPanel' => $canAccessPanel,
            'dashboardUrl' => $dashboardUrl,
            'routes' => [
                'login' => route('portal.login'),
                'logout' => route('portal.logout'),
                'ticket' => route('portal.tickets.store'),
            ],
            'messages' => [
                'greetingTemplate' => __('portal.greeting', ['name' => ':name']),
                'fillAll' => __('portal.errors.fill_all'),
                'unexpected' => __('portal.errors.unexpected'),
                'sessionExpired' => __('portal.errors.session_expired'),
                'signInIdle' => __('portal.auth.submit'),
                'signingIn' => __('portal.actions.signing_in'),
                'sendTicketIdle' => __('portal.ticket.submit'),
                'sendingTicket' => __('portal.actions.sending_ticket'),
            ],
        ];

        return view('portal.index', [
            'user' => $user instanceof User ? $user : null,
            'canAccessPanel' => $canAccessPanel,
            'dashboardUrl' => $dashboardUrl,
            'siteName' => $siteName,
            'contactEmail' => $contactEmail,
            'contactPhone' => $contactPhone,
            'faqs' => $faqs,
            'ticketCategories' => $ticketCategories,
            'portalConfig' => $portalConfig,
        ]);
    }

    /**
     * Handle modal login from the employee portal and keep the user on the portal.
     */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $payload = $this->authService->attemptLogin(
            $request,
            $validated['login'],
            $validated['password'],
        );

        return response()->json([
            'ok' => true,
            ...$payload,
        ]);
    }

    /**
     * Log the user out of the employee portal and return a fresh CSRF token.
     */
    public function logout(Request $request): JsonResponse|RedirectResponse
    {
        $csrfToken = $this->authService->logout($request);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'csrf_token' => $csrfToken,
            ]);
        }

        return redirect()->route('filament.admin.auth.login');
    }

    /**
     * Create a new support ticket for the authenticated user.
     */
    public function storeTicket(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['required', Rule::enum(TicketCategory::class)],
            'subject' => ['required', 'string', 'max:100'],
            'description' => ['required', 'string', 'max:1000'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $ticket = $this->ticketService->createForUser($user, $validated);

        return response()->json([
            'ok' => true,
            'ticket_number' => $ticket->ticket_number,
        ], 201);
    }
}
