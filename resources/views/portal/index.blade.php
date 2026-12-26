<!DOCTYPE html>
<html lang="ar" dir="rtl">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <title>{{ __('portal.page_title') }}</title>
  <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}?v={{ filemtime(public_path('favicon.png')) }}">

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link
    href="https://fonts.googleapis.com/css2?family=Reem+Kufi:wght@500;600&family=IBM+Plex+Sans+Arabic:wght@400;500;600&display=swap"
    rel="stylesheet">
  <link rel="stylesheet"
    href="{{ asset('css/employee-portal.css') }}?v={{ filemtime(public_path('css/employee-portal.css')) }}">
</head>

<body class="portal-body">

  <svg width="0" height="0" class="portal-svg-defs" aria-hidden="true">
    <defs>
      <linearGradient id="g" gradientUnits="userSpaceOnUse" x1="10" y1="8" x2="56" y2="58">
        <stop offset="0" stop-color="#F0D28F" />
        <stop offset="1" stop-color="#B48F4C" />
      </linearGradient>
      <linearGradient id="b" gradientUnits="userSpaceOnUse" x1="0" y1="8" x2="0" y2="58">
        <stop offset="0" stop-color="#7DB0EA" />
        <stop offset="1" stop-color="#2E5E9E" />
      </linearGradient>
      <symbol id="logo" viewBox="0 0 64 64">
        <g transform="translate(-4 0)">
          <path d="M20 50V18a4 4 0 0 1 4-4h22M20 31h15" fill="none" style="stroke:var(--text)" stroke-width="7"
            stroke-linecap="round" stroke-linejoin="round" />
          <circle cx="32" cy="43.5" r="5" fill="none" stroke="url(#g)" stroke-width="3.5" />
          <circle class="dot" cx="41" cy="23" r="3.2" fill="url(#g)" />
          <path d="M43 50V40M49 50V31M55 50V22" fill="none" stroke="url(#b)" stroke-width="4.5"
            stroke-linecap="round" />
          <path d="M20 57.5H57" fill="none" stroke="url(#g)" stroke-width="2" stroke-linecap="round" opacity=".7" />
        </g>
      </symbol>
      <symbol id="mark" viewBox="0 0 64 64">
        <g transform="translate(-4 0)">
          <path d="M20 50V18a4 4 0 0 1 4-4h22M20 31h15" fill="none" stroke="currentColor" stroke-width="7"
            stroke-linecap="round" stroke-linejoin="round" />
          <circle cx="32" cy="43.5" r="5" fill="none" stroke="currentColor" stroke-width="3.5" />
          <circle cx="41" cy="23" r="3.2" fill="currentColor" />
          <path d="M43 50V40M49 50V31M55 50V22" fill="none" stroke="currentColor" stroke-width="4.5"
            stroke-linecap="round" />
        </g>
      </symbol>
      <symbol id="fo" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"
        stroke-linejoin="round">
        <g transform="translate(-4 0)">
          <path d="M20 50V18a4 4 0 0 1 4-4h22M20 31h15" stroke-width="7" opacity=".28" stroke-linejoin="round" />
          <path d="M20 50V18a4 4 0 0 1 4-4h22M20 31h15" vector-effect="non-scaling-stroke" />
          <circle cx="32" cy="43.5" r="5" vector-effect="non-scaling-stroke" />
          <circle cx="41" cy="23" r="2.4" vector-effect="non-scaling-stroke" />
          <path d="M43 50V40M49 50V31M55 50V22" vector-effect="non-scaling-stroke" />
          <path d="M20 57.5H57" vector-effect="non-scaling-stroke" />
        </g>
      </symbol>
      <symbol id="fa" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round">
        <circle cx="38" cy="36" r="12" vector-effect="non-scaling-stroke" />
        <path d="M26 36H8M8 36v10" vector-effect="non-scaling-stroke" />
        <circle cx="38" cy="14" r="3.2" vector-effect="non-scaling-stroke" />
      </symbol>
      <pattern id="pat" width="280" height="280" patternUnits="userSpaceOnUse">
        <path d="M140 0L280 140L140 280L0 140Z" fill="none" stroke="var(--gold)" stroke-width=".8"
          vector-effect="non-scaling-stroke" />
        <use href="#fo" x="80" y="80" width="120" height="120" style="color:var(--gold)" />
        <use href="#fa" x="10" y="10" width="46" height="46" style="color:var(--blue)" />
        <use href="#fo" x="226" y="20" width="24" height="24" style="color:var(--blue)" />
        <use href="#fa" x="24" y="230" width="22" height="22" style="color:var(--gold)" />
      </pattern>
    </defs>
  </svg>

  <div aria-hidden="true" class="portal-decor">
    <div class="pattern">
      <svg>
        <rect width="100%" height="100%" fill="url(#pat)" />
      </svg>
    </div>
    <svg class="wm" viewBox="0 0 400 400" fill="none" stroke="var(--gold)" stroke-width="1">
      <circle cx="200" cy="200" r="190" vector-effect="non-scaling-stroke" />
      <circle cx="200" cy="200" r="140" stroke="var(--blue)" vector-effect="non-scaling-stroke" />
      <path d="M200 10L390 200L200 390L10 200Z" vector-effect="non-scaling-stroke" />
      <use href="#fo" x="100" y="100" width="200" height="200" style="color:var(--gold)" />
    </svg>
    <div class="glow"></div>
    <div class="orb o3"></div>
    <div class="orb o1"></div>
    <div class="orb o2"></div>
  </div>

  <div class="portal-shell">
    <header class="portal-header">
      <div class="portal-brand">
        <svg role="img" aria-label="{{ __('portal.logo_aria') }}" class="portal-brand-logo">
          <use href="#logo" />
        </svg>
        <div>
          <b class="portal-brand-name">{{ $siteName }}</b>
          <small class="portal-brand-sub">{{ __('portal.brand_subtitle') }}</small>
        </div>
      </div>

      <div class="portal-header-actions">
        <div id="portal-guest-actions" @if ($user) hidden @endif>
          <button id="signin" type="button" class="btn-sm solid">{{ __('portal.actions.sign_in') }}</button>
        </div>

        <div id="portal-auth-actions" class="portal-user-bar" @if (! $user) hidden @endif>
          <span id="portal-user-name" class="portal-user-greeting">
            @if ($user)
              {{ __('portal.greeting', ['name' => $user->name]) }}
            @endif
          </span>

          <a id="portal-dashboard-btn" href="{{ $dashboardUrl }}" class="btn-sm solid"
            @if (! $canAccessPanel) hidden @endif>
            {{ __('portal.actions.go_to_dashboard') }}
          </a>

          <button id="portal-logout-btn" type="button" class="btn-sm">{{ __('portal.actions.sign_out') }}</button>
        </div>
      </div>
    </header>

    <main class="portal-main">
      <span class="tag">
        <i></i>
        <span>{{ __('portal.badge') }}</span>
      </span>

      <h1 class="portal-heading">
        {{ __('portal.hero_title_line1') }}<span>{{ __('portal.hero_title_line2') }}</span>
      </h1>

      <p class="portal-lead">{{ __('portal.hero_subtitle') }}</p>

      <h2 class="portal-section-title">{{ __('portal.quick_services') }}</h2>

      <nav class="portal-nav">
        <a class="row row-primary" href="#ticket">
          <span class="ic">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
              <path d="M12 5v14M5 12h14" />
            </svg>
          </span>
          <span>{{ __('portal.actions.submit_ticket') }}</span>
          <svg class="go go-arrow" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"
            stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M9 6l6 6-6 6" />
          </svg>
        </a>

        <a class="row" href="#help">
          <span class="ic">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
              <circle cx="12" cy="12" r="9" />
              <path d="M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.7.4-1 .9-1 1.7M12 17h.01" />
            </svg>
          </span>
          <span>{{ __('portal.actions.help_center') }}</span>
          <svg class="go go-arrow" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"
            stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M9 6l6 6-6 6" />
          </svg>
        </a>

        <a class="row" href="#contact">
          <span class="ic">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
              stroke-linejoin="round">
              <rect x="3" y="5" width="18" height="14" rx="3" />
              <path d="M3 8l9 6 9-6" />
            </svg>
          </span>
          <span>{{ __('portal.actions.contact_us') }}</span>
          <svg class="go go-arrow" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"
            stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M9 6l6 6-6 6" />
          </svg>
        </a>
      </nav>
    </main>

    <footer class="portal-footer">
      <svg aria-hidden="true" class="portal-footer-mark">
        <use href="#mark" />
      </svg>
      <span>{{ __('portal.footer_copyright') }}</span>
    </footer>
  </div>

  <!-- Sign in -->
  <dialog id="d-signin" aria-labelledby="t-signin">
    <div class="portal-dialog-body">
      <button class="x" type="button" data-close aria-label="{{ __('portal.actions.close') }}">&times;</button>
      <h3 id="t-signin" class="portal-dialog-title">{{ __('portal.auth.title') }}</h3>
      <p class="portal-dialog-desc">{{ __('portal.auth.subtitle') }}</p>

      <div id="si-notice" class="portal-notice" hidden>{{ __('portal.auth.login_required_for_ticket') }}</div>

      <form id="si-form" method="post" action="{{ route('portal.login') }}" novalidate>
        <label class="field">
          <span>{{ __('portal.auth.login_label') }}</span>
          <input id="si-login" name="login" type="text" autocomplete="username" dir="ltr"
            placeholder="{{ __('portal.auth.login_placeholder') }}">
        </label>
        <label class="field">
          <span>{{ __('portal.auth.password_label') }}</span>
          <input id="si-pass" name="password" type="password" autocomplete="current-password" dir="ltr">
        </label>
        <div class="err" id="si-err" role="alert"></div>
        <button class="main-btn" type="submit" id="si-go">{{ __('portal.auth.submit') }}</button>
      </form>
    </div>
  </dialog>

  <!-- Ticket -->
  <dialog id="d-ticket" aria-labelledby="t-ticket">
    <div class="portal-dialog-body">
      <button class="x" type="button" data-close aria-label="{{ __('portal.actions.close') }}">&times;</button>
      <form id="tk-form" novalidate>
        <h3 id="t-ticket" class="portal-dialog-title">{{ __('portal.ticket.title') }}</h3>
        <p class="portal-dialog-desc">{{ __('portal.ticket.subtitle') }}</p>
        <label class="field">
          <span>{{ __('portal.ticket.category_label') }}</span>
          <select id="tk-category" name="category">
            @foreach ($ticketCategories as $category)
              <option value="{{ $category['value'] }}">{{ $category['label'] }}</option>
            @endforeach
          </select>
        </label>
        <label class="field">
          <span>{{ __('portal.ticket.subject_label') }}</span>
          <input id="tk-subj" name="subject" type="text" maxlength="100">
        </label>
        <label class="field">
          <span>{{ __('portal.ticket.description_label') }}</span>
          <textarea id="tk-desc" name="description" maxlength="1000"></textarea>
        </label>
        <div class="err" id="tk-err" role="alert"></div>
        <button class="main-btn" type="submit" id="tk-go">{{ __('portal.ticket.submit') }}</button>
      </form>
      <div id="tk-done" class="ok" hidden>
        <div class="tick">&#10003;</div>
        <h3 class="portal-dialog-title">{{ __('portal.ticket.success_title') }}</h3>
        <div class="num" id="tk-num"></div>
        <p class="portal-dialog-desc">{{ __('portal.ticket.success_hint') }}</p>
        <button class="main-btn" type="button" id="tk-new">{{ __('portal.ticket.submit_another') }}</button>
      </div>
    </div>
  </dialog>

  <!-- Help -->
  <dialog id="d-help" aria-labelledby="t-help">
    <div class="portal-dialog-body">
      <button class="x" type="button" data-close aria-label="{{ __('portal.actions.close') }}">&times;</button>
      <h3 id="t-help" class="portal-dialog-title">{{ __('portal.help.title') }}</h3>
      <p class="portal-dialog-desc">{{ __('portal.help.subtitle') }}</p>

      @forelse ($faqs as $faq)
        <details>
          <summary><span>{{ $faq->question }}</span></summary>
          <div class="portal-faq-answer">{!! \Illuminate\Support\Str::sanitizeHtml((string) $faq->answer) !!}</div>
        </details>
      @empty
        <div class="portal-empty">{{ __('portal.help.empty') }}</div>
      @endforelse

      <button class="main-btn" type="button" id="h-ticket">{{ __('portal.help.cta_ticket') }}</button>
    </div>
  </dialog>

  <!-- Contact -->
  <dialog id="d-contact" aria-labelledby="t-contact">
    <div class="portal-dialog-body">
      <button class="x" type="button" data-close aria-label="{{ __('portal.actions.close') }}">&times;</button>
      <h3 id="t-contact" class="portal-dialog-title">{{ __('portal.contact.title') }}</h3>
      <p class="portal-dialog-desc">{{ __('portal.contact.subtitle') }}</p>

      @if (filled($contactEmail))
        <a class="c-row" href="mailto:{{ $contactEmail }}">
          <span class="portal-contact-icon">&#9993;</span>
          <span>
            <small>{{ __('portal.contact.email_label') }}</small>
            <b>{{ $contactEmail }}</b>
          </span>
        </a>
      @endif

      @if (filled($contactPhone))
        <a class="c-row" href="tel:{{ preg_replace('/[^\d+]/', '', (string) $contactPhone) }}">
          <span class="portal-contact-icon">&#9742;</span>
          <span>
            <small>{{ __('portal.contact.phone_label') }}</small>
            <b>{{ $contactPhone }}</b>
          </span>
        </a>
      @endif

      @if (blank($contactEmail) && blank($contactPhone))
        <div class="portal-empty">{{ __('portal.contact.empty') }}</div>
      @endif
    </div>
  </dialog>

  <script>
    'use strict';

    const PORTAL_CONFIG = @json($portalConfig);

    const state = {
      isAuthenticated: PORTAL_CONFIG.isAuthenticated,
      userName: PORTAL_CONFIG.userName,
      canAccessPanel: PORTAL_CONFIG.canAccessPanel,
      dashboardUrl: PORTAL_CONFIG.dashboardUrl,
      pendingAction: null,
    };

    const $ = id => document.getElementById(id);

    const getCsrfToken = () => {
      const meta = document.querySelector('meta[name="csrf-token"]');
      return meta ? meta.getAttribute('content') || '' : '';
    };

    const setCsrfToken = token => {
      if (!token) return;
      const meta = document.querySelector('meta[name="csrf-token"]');
      if (meta) meta.setAttribute('content', token);
    };

    const extractErrorMessage = (payload, status) => {
      if (status === 419) return PORTAL_CONFIG.messages.sessionExpired;
      if (payload && payload.errors) {
        const firstKey = Object.keys(payload.errors)[0];
        if (firstKey && Array.isArray(payload.errors[firstKey]) && payload.errors[firstKey].length) {
          return payload.errors[firstKey][0];
        }
      }
      if (payload && payload.message) return payload.message;
      return PORTAL_CONFIG.messages.unexpected;
    };

    const Dialogs = {
      open(id) {
        const d = $(id);
        if (d && !d.open) d.showModal();
      },
      close(id) {
        const d = $(id);
        if (d && d.open) d.close();
      },
      init() {
        document.querySelectorAll('dialog').forEach(d => {
          d.addEventListener('click', e => {
            if (e.target === d) d.close();
          });
          d.querySelectorAll('[data-close]').forEach(b => b.addEventListener('click', () => d.close()));
        });
      },
    };

    const HeaderAuth = {
      render() {
        const guestBox = $('portal-guest-actions');
        const authBox = $('portal-auth-actions');
        const userNameEl = $('portal-user-name');
        const dashBtn = $('portal-dashboard-btn');

        if (state.isAuthenticated) {
          guestBox.hidden = true;
          authBox.hidden = false;
          userNameEl.textContent = PORTAL_CONFIG.messages.greetingTemplate.replace(':name', state.userName || '');

          if (state.canAccessPanel && state.dashboardUrl) {
            dashBtn.href = state.dashboardUrl;
            dashBtn.hidden = false;
          } else {
            dashBtn.hidden = true;
          }
        } else {
          authBox.hidden = true;
          guestBox.hidden = false;
          userNameEl.textContent = '';
          dashBtn.hidden = true;
        }
      },
    };

    const AuthFlow = {
      openLoginModal(showTicketNotice = false) {
        $('si-err').textContent = '';
        $('si-notice').hidden = !showTicketNotice;
        Dialogs.open('d-signin');
        requestAnimationFrame(() => $('si-login').focus());
      },
      openTicketOrPromptLogin() {
        if (state.isAuthenticated) {
          state.pendingAction = null;
          TicketFlow.reset();
          Dialogs.open('d-ticket');
          return;
        }

        state.pendingAction = 'ticket';
        this.openLoginModal(true);
      },
      init() {
        const signinBtn = $('signin');
        if (signinBtn) {
          signinBtn.addEventListener('click', () => {
            state.pendingAction = null;
            this.openLoginModal(false);
          });
        }

        const logoutBtn = $('portal-logout-btn');
        if (logoutBtn) {
          logoutBtn.addEventListener('click', () => this.logout());
        }

        const signInForm = $('si-form');
        if (signInForm) {
          signInForm.addEventListener('submit', e => {
            e.preventDefault();
            this.submitLogin();
          });
        }
      },
      async submitLogin() {
        const loginInput = $('si-login');
        const passInput = $('si-pass');
        const errEl = $('si-err');
        const submitBtn = $('si-go');

        const login = loginInput.value.trim();
        const password = passInput.value;

        if (!login || !password) {
          errEl.textContent = PORTAL_CONFIG.messages.fillAll;
          return;
        }

        errEl.textContent = '';
        submitBtn.disabled = true;
        submitBtn.textContent = PORTAL_CONFIG.messages.signingIn;

        try {
          const response = await fetch(PORTAL_CONFIG.routes.login, {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json',
              'X-CSRF-TOKEN': getCsrfToken(),
            },
            body: JSON.stringify({ login, password }),
          });

          const data = await response.json().catch(() => ({}));

          if (!response.ok) {
            errEl.textContent = extractErrorMessage(data, response.status);
            return;
          }

          setCsrfToken(data.csrf_token);
          state.isAuthenticated = true;
          state.userName = data.user ? data.user.name : '';
          state.canAccessPanel = Boolean(data.user && data.user.can_access_panel);
          state.dashboardUrl = data.dashboard_url || state.dashboardUrl;

          passInput.value = '';
          $('si-notice').hidden = true;
          HeaderAuth.render();
          Dialogs.close('d-signin');

          if (state.pendingAction === 'ticket') {
            state.pendingAction = null;
            TicketFlow.reset();
            Dialogs.open('d-ticket');
          }
        } catch (error) {
          errEl.textContent = PORTAL_CONFIG.messages.unexpected;
        } finally {
          submitBtn.disabled = false;
          submitBtn.textContent = PORTAL_CONFIG.messages.signInIdle;
        }
      },
      async logout() {
        const logoutBtn = $('portal-logout-btn');
        logoutBtn.disabled = true;

        try {
          const response = await fetch(PORTAL_CONFIG.routes.logout, {
            method: 'POST',
            headers: {
              'Accept': 'application/json',
              'X-CSRF-TOKEN': getCsrfToken(),
            },
          });

          const data = await response.json().catch(() => ({}));
          if (data.csrf_token) setCsrfToken(data.csrf_token);
        } finally {
          state.isAuthenticated = false;
          state.userName = null;
          state.canAccessPanel = false;
          state.pendingAction = null;
          HeaderAuth.render();
          TicketFlow.reset();
          logoutBtn.disabled = false;
        }
      },
    };

    const TicketFlow = {
      init() {
        const form = $('tk-form');
        if (form) {
          form.addEventListener('submit', e => {
            e.preventDefault();
            this.submit();
          });
        }

        const newBtn = $('tk-new');
        if (newBtn) {
          newBtn.addEventListener('click', () => this.reset());
        }

        const helpTicketBtn = $('h-ticket');
        if (helpTicketBtn) {
          helpTicketBtn.addEventListener('click', () => {
            Dialogs.close('d-help');
            AuthFlow.openTicketOrPromptLogin();
          });
        }
      },
      async submit() {
        const category = $('tk-category').value;
        const subject = $('tk-subj').value.trim();
        const description = $('tk-desc').value.trim();
        const errEl = $('tk-err');
        const submitBtn = $('tk-go');

        if (!category || !subject || !description) {
          errEl.textContent = PORTAL_CONFIG.messages.fillAll;
          return;
        }

        errEl.textContent = '';
        submitBtn.disabled = true;
        submitBtn.textContent = PORTAL_CONFIG.messages.sendingTicket;

        try {
          const response = await fetch(PORTAL_CONFIG.routes.ticket, {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json',
              'X-CSRF-TOKEN': getCsrfToken(),
            },
            body: JSON.stringify({ category, subject, description }),
          });

          const data = await response.json().catch(() => ({}));

          if (response.status === 401 || response.status === 419) {
            state.isAuthenticated = false;
            state.userName = null;
            state.canAccessPanel = false;
            HeaderAuth.render();
            Dialogs.close('d-ticket');
            state.pendingAction = 'ticket';
            AuthFlow.openLoginModal(true);
            return;
          }

          if (!response.ok) {
            errEl.textContent = extractErrorMessage(data, response.status);
            return;
          }

          $('tk-num').textContent = data.ticket_number || '';
          $('tk-form').hidden = true;
          $('tk-done').hidden = false;
        } catch (error) {
          errEl.textContent = PORTAL_CONFIG.messages.unexpected;
        } finally {
          submitBtn.disabled = false;
          submitBtn.textContent = PORTAL_CONFIG.messages.sendTicketIdle;
        }
      },
      reset() {
        $('tk-subj').value = '';
        $('tk-desc').value = '';
        $('tk-err').textContent = '';
        $('tk-done').hidden = true;
        $('tk-form').hidden = false;
      },
    };

    const Rows = {
      init() {
        document.querySelectorAll('a.row').forEach(a => {
          a.addEventListener('click', e => {
            e.preventDefault();
            const href = a.getAttribute('href');
            if (href === '#ticket') {
              AuthFlow.openTicketOrPromptLogin();
            } else if (href === '#help') {
              Dialogs.open('d-help');
            } else if (href === '#contact') {
              Dialogs.open('d-contact');
            }
          });
        });
      },
    };

    function boot() {
      Dialogs.init();
      HeaderAuth.render();
      AuthFlow.init();
      TicketFlow.init();
      Rows.init();
    }

    boot();
  </script>
</body>

</html>
