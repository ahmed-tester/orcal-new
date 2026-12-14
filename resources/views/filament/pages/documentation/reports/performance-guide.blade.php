@include('filament.pages.documentation.guide-styles')

@php
    $labels = __('documentation.tasks_guide');
    $p = __('documentation.performance_guide');
    $evaluation = __('documentation.walkthrough');
    $indicators = ['completion_rate', 'on_time_rate', 'weighted_score'];
@endphp

<style>
    .task-guide .pg-table { width: 100%; min-width: 460px; text-align: center; }
    .task-guide .pg-table :is(th,td) { padding: .65rem; border-bottom: 1px solid var(--line); }
    .task-guide .pg-table thead { background: var(--accent); color: white; }
    .task-guide .pg-table caption { padding-bottom: .7rem; font-weight: 700; }
    .task-guide .pg-metric { display: block; font-weight: 800; font-size: 1.15rem; margin-top: .4rem; }
    .task-guide .pg-line { display: flex; justify-content: space-between; flex-wrap: wrap; gap: .5rem; padding-block: .55rem; border-bottom: 1px solid var(--line); }
    .task-guide .pg-line bdi { font-weight: 800; }
    .task-guide .pg-index { display: flex; flex-wrap: wrap; gap: .5rem; }
    .task-guide .pg-index a { flex: 1 0 auto; }
    .task-guide .pg-index b { color: var(--sub); font-size: .8rem; }
    .task-guide .pg-index a:hover b { color: inherit; }
    @media print {
        .task-guide .pg-table thead { color: black; background: white; }
        #carnet-reports-hub > .carnet-sub-header-bar { display: none !important; }
    }
</style>

<div class="task-guide" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    <div class="tg-stack tg-assignments" wire:key="performance-guide"
         x-data="{
            query: '', copied: false, empty: false,
            filter() {
                const keyword = this.query.trim().toLowerCase()
                let matches = 0
                this.$root.querySelectorAll('[data-topic]').forEach(section => {
                    section.hidden = !section.textContent.toLowerCase().includes(keyword)
                    if (!section.hidden) matches++
                    section.querySelectorAll('details').forEach(item => {
                        item.open = !!keyword && item.textContent.toLowerCase().includes(keyword)
                    })
                })
                this.empty = matches === 0
            }
         }">
        <header class="tg-hero">
            <div class="tg-label">{{ $p['tag'] }}</div>
            <h2>{{ $p['hub_heading'] }}</h2>
            <p>{{ $p['hub_note'] }}</p>
        </header>

        <div class="tg-row tg-tools">
            <input type="search" id="carnet-performance-search" class="tg-search" placeholder="{{ $evaluation['search'] }}" aria-label="{{ $evaluation['search'] }}"
                   x-on:input="query = $event.target.value; filter()">
            <button type="button" class="tg-btn" x-on:click="async () => {
                const url = location.origin + location.pathname + '?activeGroup=reports&amp;activeSub=performance#employee-example'
                try {
                    await navigator.clipboard.writeText(url)
                    copied = true
                    setTimeout(() => copied = false, 2000)
                } catch { window.prompt('{{ $labels['share'] }}', url) }
            }">
                <x-heroicon-o-link />
                <span x-show="!copied">{{ $labels['share'] }}</span>
                <span x-show="copied" x-cloak role="status">{{ $labels['done'] }}</span>
            </button>
            <button type="button" class="tg-btn" x-on:click="window.print()">
                <x-heroicon-o-printer /> {{ $labels['print'] }}
            </button>
            <a class="tg-btn tg-primary" href="/company-department-performance"><x-heroicon-o-chart-bar /> {{ $p['open_company_perf'] }}</a>
            <a class="tg-btn" href="/supervisor-performance"><x-heroicon-o-user-group /> {{ $p['open_supervisor_perf'] }}</a>
            <a class="tg-btn" href="/my-tasks"><x-heroicon-o-clipboard-document-check /> {{ $p['open_my_tasks'] }}</a>
        </div>
        <nav class="pg-index tg-tools" aria-label="{{ $p['tag'] }}" x-show="!query.trim()">
            @foreach ($p['nav'] as $anchor => $title)
                <a class="tg-btn" href="#{{ $anchor }}"><b>{{ $loop->iteration }}</b> {{ $title }}</a>
            @endforeach
        </nav>
        <p class="tg-note" role="status" x-cloak x-show="empty">{{ $labels['none'] }}</p>

        <section id="employee-example" class="tg-panel" data-topic>
            <h3>{{ $evaluation['measure'] }}</h3>
            <p class="tg-note">{{ $evaluation['key_rule'] }}</p>
            <div class="tg-grid">
                <div class="tg-detail">
                    <h4>{{ $evaluation['profile'] }}</h4>
                    <p>{{ $evaluation['path'] }}</p>
                </div>
                <div class="tg-detail">
                    <h4>{{ $evaluation['department'] }}</h4>
                    <p>{{ $evaluation['department_path'] }}</p>
                </div>
            </div>
            <h4>{{ $p['personal'] }}</h4>
            <p>{{ $p['self'] }}</p>
        </section>

        <section id="sec-employee-perf" class="tg-panel" data-topic>
            <h3>{{ $p['effect'] }}</h3>
            <div class="tg-grid">
                @foreach ($indicators as $index => $metric)
                    <div class="tg-detail">
                        <h4>{{ __('tasks.performance.'.$metric) }}</h4>
                        <p>{{ $evaluation['definitions'][$index] }}</p>
                    </div>
                @endforeach
            </div>
            <p>{{ $p['timing'] }}</p>
            <h4>{{ $evaluation['department'] }}</h4>
            <p class="tg-swipe tg-label tg-tools">{{ $labels['scroll'] }}</p>
            @include('filament.pages.documentation.charts.employee-evaluation-chart')
            <p>{{ $evaluation['rates'] }}</p>
            <p>{{ $evaluation['single'] }}</p>
            <p class="tg-note">{{ $evaluation['deductions'] }}</p>
        </section>

        <section id="task-score-example" class="tg-panel tg-sample" data-topic>
            <h3>{{ $evaluation['sample'] }}</h3>
            <div style="overflow-x: auto;">
                <table class="pg-table">
                    <caption>{{ $evaluation['example'] }}</caption>
                    <thead>
                        <tr>
                            @foreach ($evaluation['columns'] as $column)
                                <th scope="col">{{ $column }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ([[10, 10, 40, 35], [15, 14, 30, 25], [20, 22, 30, 20]] as $index => $row)
                            <tr>
                                <th scope="row">{{ $evaluation['names'][$index] }}</th>
                                @foreach ($row as $value)
                                    <td>{{ $value }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p>{{ $evaluation['hint'] }} {{ $evaluation['sample_date'] }}</p>
            <div class="tg-grid">
                @foreach (['3 / 3 = 100%', '2 / 3 ≈ 66.67%', '80 / 100 = 80%'] as $index => $value)
                    <div class="tg-detail">
                        <h4>{{ __('tasks.performance.'.$indicators[$index]) }}</h4>
                        <bdi class="pg-metric" dir="ltr">{{ $value }}</bdi>
                        <p>{{ $evaluation['metrics'][$index] }}</p>
                    </div>
                @endforeach
            </div>
            <a class="tg-btn" href="?activeGroup=tasks&amp;activeSub=distribution-tasks#task-assign">{{ $evaluation['back'] }}</a>
        </section>

        <section id="department-score-example" class="tg-panel tg-sample" data-topic>
            <h3>{{ $evaluation['sample'] }}</h3>
            <h4>{{ $evaluation['department'] }}</h4>
            <p>{{ $evaluation['operational_sample'] }}</p>
            <div>
                @foreach (['80% × 50% = 40', '90% × 50% = 45', '40 + 45 = 85', '(2 × 4) + (1 × 2) = 10', '85 − 10 = 75'] as $index => $calculation)
                    <div class="pg-line {{ $loop->last ? 'tg-note' : '' }}">
                        <span>{{ $evaluation['breakdown'][$index] }}</span>
                        <bdi dir="ltr">{{ $calculation }}</bdi>
                    </div>
                @endforeach
            </div>
        </section>

        <section id="sec-supervisor-eval" class="tg-panel" data-topic>
            <h3>{{ $p['supervisor'] }}</h3>
            <ol class="tg-steps">
                @foreach ($p['super_steps'] as $step)
                    <li>{{ $step }}</li>
                @endforeach
            </ol>
            <p class="tg-note">{{ $p['super_rule'] }}</p>
            <p>{{ $p['today'] }}</p>
            <p>{{ $p['shift'] }}</p>
            <a class="tg-btn" href="/supervision-shifts">{{ __('navigation.supervision_shifts') }}</a>
        </section>
        <section id="supervisor-score-example" class="tg-panel tg-sample" data-topic>
            <h3>{{ $evaluation['sample'] }}</h3>
            <p>{{ $p['super_sample'] }}</p>
            <bdi class="pg-metric" dir="ltr">(80% × 50%) + (60% × 50%) = 70%</bdi>
        </section>

        <section id="sec-department" class="tg-panel" data-topic>
            <h3>{{ $p['dept'] }}</h3>
            <ol class="tg-steps">
                @foreach ($p['dept_steps'] as $step)
                    <li>{{ $step }}</li>
                @endforeach
            </ol>
            <p class="tg-note">{{ $p['race'] }}</p>
        </section>

        <section id="sec-company-dept" class="tg-panel" data-topic>
            <h3>{{ $p['card_title'] }}</h3>
            <h4>{{ $p['company'] }}</h4>
            <ol class="tg-steps">
                @foreach ($p['company_steps'] as $step)
                    <li>{{ $step }}</li>
                @endforeach
            </ol>
            <p class="tg-note">{{ $p['shared'] }}</p>
            <p class="tg-swipe tg-label tg-tools">{{ $labels['scroll'] }}</p>
            @include('filament.pages.documentation.charts.performance-chart')
        </section>

        <section id="sec-score-rules" class="tg-panel" data-topic>
            <h3>{{ $p['score'] }}</h3>
            <p>{{ $evaluation['formula'] }}</p>
            <div class="tg-grid">
                @foreach ($p['rules'] as [$heading, $description])
                    <div class="tg-detail">
                        <h4>{{ $heading }}</h4>
                        <p>{{ $description }}</p>
                    </div>
                @endforeach
            </div>
            <p class="tg-note">{{ $p['fine_scope'] }}</p>
        </section>
        <section id="company-score-example" class="tg-panel tg-sample" data-topic>
            <h3>{{ $evaluation['sample'] }}</h3>
            <p>{{ $p['score_sample'] }}</p>
            <bdi class="pg-metric" dir="ltr">100 − (2 × 4) − 2 − (2 × 50%) = 89</bdi>
        </section>

        <section id="sec-escalations" class="tg-panel" data-topic>
            <h3>{{ $p['escalations'] }}</h3>
            <p class="tg-note">{{ $evaluation['escalate'] }}</p>
            <ol class="tg-steps">
                @foreach ($p['escalation_steps'] as $step)
                    <li>{{ $step }}</li>
                @endforeach
            </ol>
        </section>
        <section id="escalation-example" class="tg-panel tg-sample" data-topic>
            <h3>{{ $evaluation['sample'] }}</h3>
            <p>{{ $p['escalation_sample'] }}</p>
        </section>

        <section id="sec-five-tabs" class="tg-panel" data-topic>
            <h3>{{ $p['tabs'] }}</h3>
            <p>{{ $p['tabs_note'] }}</p>
            <ol class="tg-steps">
                @foreach ($p['tab_text'] as $key => $description)
                    <li>
                        <h4>{{ __('performance.overview.'.$key) }}</h4>
                        <p>{{ $description }}</p>
                    </li>
                @endforeach
            </ol>
        </section>

        <section id="sec-faq" class="tg-panel" data-topic>
            <h3>{{ $labels['faq'] }}</h3>
            <div>
                @foreach (array_merge($evaluation['issues'], $p['faq']) as [$question, $answer])
                    <details>
                        <summary>{{ $question }}</summary>
                        <p>{{ $answer }}</p>
                    </details>
                @endforeach
            </div>
        </section>

        <section id="sec-video" class="tg-panel tg-video" data-topic>
            <h3>{{ $p['video_title'] }}</h3>
            <p>{{ $p['video_desc'] }}</p>
            <video controls playsinline preload="metadata" id="playerPerformance">
                @foreach (['performance.mp4', 'performance', 'Performance.mp4'] as $filename)
                    @foreach (['vidoes', 'videos'] as $folder)
                        <source src="{{ asset($folder.'/'.$filename) }}" type="video/mp4">
                        <source src="/{{ $folder }}/{{ $filename }}" type="video/mp4">
                    @endforeach
                @endforeach
                {{ $labels['fallback'] }}
            </video>
        </section>
    </div>
</div>
