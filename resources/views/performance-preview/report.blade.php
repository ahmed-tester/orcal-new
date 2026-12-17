<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ __('preview.title') }}</title>
    @include('performance-preview.style')
</head>
<body>
@php
    $access = $preview['access'];
    $scope = $preview['scope'];
    $filters = $preview['filters'];
    $team = $scope['supervisor_scope'];
    $branch = $scope['branch_scope']['effective_branch_id'];
    $financial = $preview['tabs']['financial']['sub_sections'];
@endphp
<main>
    <nav>
        <strong>{{ __('preview.brand') }}　/　{{ __('preview.title') }}</strong>
        <div>
            <a href="{{ request()->fullUrlWithQuery(['format' => 'json']) }}">{{ __('preview.json') }}</a>
            <button type="button" onclick="window.print()">{{ __('preview.print') }}</button>
        </div>
    </nav>
    <header>
        <div class="intro">
            <span>{{ __('preview.identity') }} · {{ __('preview.'.$access['viewer_mode']) }}</span>
            <h1>{{ $preview['user']['name'] }}</h1>
            <span>{{ implode(' · ', array_filter([$job, $preview['employee']['department_name'] ?? null])) }}</span>
        </div>
        <div class="period">{{ __('preview.period') }}<br><bdi>{{ $filters['date_from'] }} — {{ $filters['date_to'] }}</bdi></div>
        <div class="stats">
            <div><b>{{ count($companies) }}</b>{{ __('preview.company_count') }}</div>
            <div><b>{{ count($preview['visible_tabs']) }}</b>{{ __('preview.tabs') }}</div>
            <div><b>{{ $branch ? (collect($scope['branch_scope']['branch_filter_options'])->firstWhere('id', $branch)['label'] ?? '#'.$branch) : __('preview.branches') }}</b>{{ __('preview.branch') }}</div>
        </div>
    </header>
    @if($preview['warnings'])<p>{{ __('preview.warning') }}</p>@endif
    @if(! $access['can_access_performance_page'])
        <p>{{ __('preview.no_page') }} {{ implode(' · ', array_map(fn ($reason) => __('preview.'.$reason), $access['reasons'])) }}</p>
    @elseif(! $filters['include_data'])
        <p>{{ __('preview.no_data') }}</p>
    @else
        <p>{{ __('preview.scope_note') }}</p>
    @endif
    <details class="question">
        <summary>{{ __('preview.companies') }}<b>{{ count($companies) }}</b></summary>
        <section>
            @forelse($companies as $company)
                <article>@include('performance-preview.company')</article>
            @empty
                {{ __('preview.empty') }}
            @endforelse
        </section>
    </details>
    <details class="question">
        <summary>{{ __('preview.supervision') }}</summary>
        <section>
            <h3>{{ __('preview.managed') }}</h3>
            {{ implode(' · ', $managed) ?: __('preview.none') }}
            <h3>{{ __('preview.team') }}</h3>
            <small>{{ __('preview.team_note') }}</small>
            @forelse(collect($team['team_employees'])->where('id', '!=', $preview['employee']['id'] ?? null)->whereIn('company_id', array_keys($companies))->groupBy('company_id') as $id => $members)
                <article>
                    @include('performance-preview.company', ['company' => $companies[$id]])
                    {{ $members->pluck('name')->implode(' · ') }}
                </article>
            @empty
                {{ __('preview.none') }}
            @endforelse
        </section>
    </details>
    @foreach($questions as $key => $question)
        @php
            $metrics = $question['metrics'];
            $canLoad = $question['allowed'] && $filters['include_data'];
            $total = $metrics['count'] ?? $metrics['all'] ?? $metrics['employees_count'] ?? null;
        @endphp
        <details class="question" @if($canLoad) data-section="{{ $key }}" @endif>
            <summary>
                {{ __('preview.'.$key) }}
                <b @class(['off' => ! $question['allowed']])>{{ $total ?? __('preview.'.($question['allowed'] ? 'yes' : 'no')) }}</b>
            </summary>
            <section>
                <small>{{ __('preview.'.$question['reason']) }}</small>
                @foreach($question['sources'] as $source)
                    <small>{{ $source }}</small>
                @endforeach
                @if($question['allowed'] && str_starts_with($key, 'late_'))
                    <small>{{ __('preview.late_note') }}</small>
                @elseif($question['allowed'] && in_array($key, ['attendance', 'leaves']))
                    <small>{{ __('preview.attendance_note') }}</small>
                @endif
                @if($key === 'financial' && $question['allowed'])
                    @foreach(['treasury','receipts_and_custody','settlements','payroll','collection','debts'] as $group)
                        <div class="status">{{ __('preview.'.$group) }} <b>{{ __('preview.'.($financial[$group] ? 'yes' : 'no')) }}</b></div>
                    @endforeach
                    @if($financial['treasury_hidden_reason'])<small>{{ __('preview.'.$financial['treasury_hidden_reason']) }}</small>@endif
                @endif
                @if($canLoad)
                    @if(count($metrics) > 1) @include('performance-preview.metrics') @endif
                    <h3>{{ __('preview.details') }}</h3>
                    <div data-output aria-live="polite"></div>
                @elseif($question['allowed'])
                    {{ __('preview.no_data') }}
                @endif
            </section>
        </details>
    @endforeach
    <details class="question">
        <summary>{{ __('preview.access') }}</summary>
        <section>
            @foreach(['dashboard' => $access['can_access_performance_page'], 'supervisor_report' => $access['can_access_supervisor_performance_page']] as $key => $visible)
                <div class="status">{{ __('preview.'.$key) }} <b>{{ __('preview.'.($visible ? 'yes' : 'no')) }}</b></div>
            @endforeach
            @foreach($preview['tabs'] as $key => $tab)
                <div class="status">{{ __('performance.overview.'.$key) }} <b>{{ __('preview.'.($tab['visible'] ? 'yes' : 'no')) }}</b></div>
            @endforeach
        </section>
    </details>
    <details class="question">
        <summary>{{ __('preview.permissions') }}</summary>
        <section>
            <small>{{ __('preview.permission_note') }}</small>
            @foreach([['name' => __('preview.direct'), 'grants' => $direct], ...$roles->all()] as $role)
                <details>
                    <summary>{{ $loop->first ? '' : __('preview.roles').' · ' }}{{ $role['name'] }} ({{ $role['grants']->count() }})</summary>
                    <div class="grants">
                        @forelse($role['grants'] as $permission)
                            <span>{{ Lang::has('permissions.'.$permission) ? __('permissions.'.$permission) : $permission }}</span>
                        @empty
                            {{ __('preview.none') }}
                        @endforelse
                    </div>
                </details>
            @endforeach
        </section>
    </details>
    <footer>{{ __('preview.print_note') }}</footer>
</main>
<script>
    const loading = @js(__('preview.loading'));
    const retry = @js(__('preview.retry'));
    async function loadAnswer(panel, page = 1, button = null) {
        if (panel.dataset.busy) return;
        panel.dataset.busy = '1';
        const output = panel.querySelector('[data-output]');
        const url = new URL(location.href);
        url.searchParams.set('section', panel.dataset.section);
        url.searchParams.set('page', page);
        url.searchParams.delete('focus');
        if (panel.dataset.focus) url.searchParams.set('focus', panel.dataset.focus);
        const message = button || document.createElement('button');
        if (!button) output.append(message);
        message.disabled = true;
        message.textContent = loading;
        try {
            const response = await fetch(url, {headers: {Accept: 'text/html'}, redirect: 'error', cache: 'no-store'});
            if (!response.ok) throw Error();
            const answer = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('[data-answer]');
            if (!answer) throw Error();
            message.replaceWith(answer);
            panel.dataset.loaded = '1';
        } catch {
            message.textContent = retry;
            message.dataset.next = page;
            message.disabled = false;
        } finally {
            delete panel.dataset.busy;
        }
    }
    document.addEventListener('toggle', event => {
        const panel = event.target;
        if (panel.open && panel.dataset.section && !panel.dataset.loaded) loadAnswer(panel);
    }, true);
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-next]');
        if (button) loadAnswer(button.closest('[data-section]'), button.dataset.next, button);
    });
</script>
</body>
</html>
