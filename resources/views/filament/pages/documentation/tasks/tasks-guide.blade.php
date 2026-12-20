@include('filament.pages.documentation.guide-styles')

@php
    $labels = __('documentation.tasks_guide');
    $walk = __('documentation.walkthrough');
    $guides = [
        'supervision' => [
            'sub' => 'supervision-shifts', 'icon' => 'heroicon-o-user-group',
            'links' => ['tasks', 'supervision_shifts'],
            'chart' => 'supervision-shifts', 'player' => 'playerSupervisionShifts', 'video' => 'sec-video-sup',
            'sections' => [
                'sec-concept-sup' => [$labels['concept'], 'intro'],
                'sec-tasks-fields' => [$labels['create'], 'steps', $labels['catalog']],
                'sec-workflow-sup' => [$labels['arrange'], 'steps', $labels['shift_steps']],
                'sec-shifts-fields' => [$labels['shift_fields'], 'cards', $labels['team_cards']],
                'sec-faq-sup' => [$labels['faq'], 'faq', $labels['supervision_faq']],
            ],
            'files' => [
                'Supervision and shifts.mp4',
                'Supervision%20and%20shifts.mp4',
                'supervision and shifts.mp4',
                'supervision%20and%20shifts.mp4',
                'Supervision and Shifts.mp4',
                'Supervision%20and%20Shifts.mp4',
                'supervision.mp4',
                'Supervision.mp4',
                'shifts.mp4',
                'Shifts.mp4',
                'supervision-shifts.mp4',
                'supervision_and_shifts.mp4',
            ],
        ],
        'assignments' => [
            'sub' => 'distribution-tasks', 'icon' => 'heroicon-o-clipboard-document-check',
            'links' => ['task_assignments'],
            'chart' => 'distribution-tasks', 'player' => 'playerTaskDistribution', 'video' => 'task-video',
            'sections' => [
                'task-assign' => [$walk['assign'], 'steps', $walk['steps']],
                'task-flow' => [$walk['flow'], 'cards', $walk['cards']],
                'task-why' => [$walk['why'], 'faq', $walk['help']],
            ],
            'files' => [
                'tasks.mp4',
                'Tasks.mp4',
                'Distribution of tasks.mp4',
                'Distribution%20of%20tasks.mp4',
            ],
        ],
        'notes' => [
            'sub' => 'weekly-notes', 'icon' => 'heroicon-o-pencil-square',
            'links' => ['weekly_notes'],
            'chart' => 'weekly-notes', 'player' => 'playerWeeklyNotes', 'video' => 'notes-video',
            'sections' => [
                'note-steps' => [$labels['notes'], 'steps', $labels['note_steps']],
                'note-fields' => [$labels['fields'], 'cards', $labels['note_cards']],
                'note-questions' => [$labels['faq'], 'faq', $labels['notes_faq']],
            ],
            'files' => [
                'Weekly notes.mp4',
                'Weekly%20notes.mp4',
                'weekly notes.mp4',
                'weekly%20notes.mp4',
                'Weekly Notes.mp4',
                'Weekly%20Notes.mp4',
                'weekly-notes.mp4',
                'weekly_notes.mp4',
            ],
        ],
    ];
    $topic = match ($activeSub ?? null) {
        'supervision-shifts', 'supervision', 'shifts', 'tasks' => 'supervision',
        'distribution-tasks', 'task-assignments' => 'assignments',
        'weekly-notes' => 'notes',
        default => null,
    };
    $guide = $guides[$topic] ?? null;
@endphp

<div class="task-guide" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    @include('filament.pages.documentation.permissions.section-link', ['module' => 'tasks'])
    <div wire:key="task-guide-{{ $topic ?? 'home' }}" class="tg-stack tg-{{ $topic }}"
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
        @if ($guide)
            <nav class="tg-row tg-tools" aria-label="{{ $labels['tag'] }}">
                <button type="button" class="tg-btn" wire:click="setSub(null)">
                    <x-heroicon-o-squares-2x2 /> {{ $labels['home'] }}
                </button>
                <button type="button" class="tg-btn" wire:click="setSub('supervision-shifts')" @if ($topic === 'supervision') aria-current="page" @endif>
                    {{ $labels['card_supervision_title'] }}
                </button>
                <button type="button" class="tg-btn" wire:click="setSub('distribution-tasks')" @if ($topic === 'assignments') aria-current="page" @endif>
                    {{ $labels['card_assignments_title'] }}
                </button>
                <button type="button" class="tg-btn" wire:click="setSub('weekly-notes')" @if ($topic === 'notes') aria-current="page" @endif>
                    {{ $labels['card_notes_title'] }}
                </button>
            </nav>
        @endif

        <header class="tg-hero">
            <div class="tg-label">{{ $labels['tag'] }}</div>
            <h2>{{ $guide ? $labels["card_{$topic}_title"] : $labels['hub_heading'] }}</h2>
            <p>{{ $guide ? $labels["card_{$topic}_desc"] : $labels['hub_note'] }}</p>
        </header>

        @if (! $guide)
            <div class="tg-grid">
                @foreach ($guides as $key => $item)
                    <article class="tg-panel tg-cover tg-{{ $key }}">
                        <div class="tg-row">
                            <span class="tg-icon"><x-dynamic-component :component="$item['icon']" /></span>
                            <span class="tg-label">{{ $labels[$key.'_title'] }}</span>
                        </div>
                        <h3>{{ $labels["card_{$key}_title"] }}</h3>
                        <p>{{ $labels["card_{$key}_desc"] }}</p>
                        <button type="button" class="tg-btn tg-primary" wire:click="setSub(@js($item['sub']))">
                            {{ $labels['open'] }} <x-heroicon-o-arrow-left />
                        </button>
                        <div class="tg-row">
                            @foreach ($item['links'] as $link)
                                <a class="tg-btn" href="/{{ str_replace('_', '-', $link) }}">
                                    <x-heroicon-o-arrow-top-right-on-square /> {{ __('navigation.'.$link) }}
                                </a>
                            @endforeach
                        </div>
                    </article>
                @endforeach
            </div>
        @else
            <div class="tg-row tg-tools">
                <input type="search" class="tg-search" placeholder="{{ $labels['search'] }}" aria-label="{{ $labels['search'] }}"
                       x-on:input="query = $event.target.value; filter()">
                <button type="button" class="tg-btn" x-on:click="async () => {
                    const url = location.origin + location.pathname + '?activeGroup=tasks&amp;activeSub={{ $guide['sub'] }}'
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
                @foreach ($guide['links'] as $link)
                    <a class="tg-btn tg-primary" href="/{{ str_replace('_', '-', $link) }}">
                        <x-heroicon-o-arrow-top-right-on-square /> {{ __('navigation.'.$link) }}
                    </a>
                @endforeach
            </div>
            <nav class="tg-row tg-quick tg-tools" x-show="!query.trim()">
                @foreach ($guide['sections'] as $anchor => $block)
                    <a href="#{{ $anchor }}">{{ $block[0] }}</a>
                @endforeach
                <a href="#task-sample">{{ $walk['sample'] }}</a>
                <a href="#{{ $guide['video'] }}">{{ $labels['video'] }}</a>
            </nav>
            <p class="tg-note" role="status" x-cloak x-show="empty">{{ $labels['none'] }}</p>

            @foreach ($guide['sections'] as $anchor => $block)
                <section id="{{ $anchor }}" class="tg-panel" data-topic>
                    <h3>{{ $block[0] }}</h3>
                    @switch($block[1])
                        @case('intro')
                            <p>{{ $labels['intro'] }}</p>
                            <button type="button" class="tg-btn" wire:click="setSub('distribution-tasks')">{{ __('navigation.task_assignments') }}</button>
                            @break
                        @case('steps')
                            <ol class="tg-steps">
                                @foreach ($block[2] as $instruction)
                                    <li>{{ $instruction }}</li>
                                @endforeach
                            </ol>
                            @break
                        @case('cards')
                            <div class="tg-grid">
                                @foreach ($block[2] as [$heading, $description])
                                    <div class="tg-detail">
                                        <h4>{{ $heading }}</h4>
                                        <p>{{ $description }}</p>
                                    </div>
                                @endforeach
                            </div>
                            @break
                        @case('faq')
                            <div>
                                @foreach ($block[2] as [$question, $answer])
                                    <details>
                                        <summary>{{ $question }}</summary>
                                        <p>{{ $answer }}</p>
                                    </details>
                                @endforeach
                            </div>
                            @break
                    @endswitch

                    @if ($anchor === 'task-assign')
                        <div class="tg-note">
                            <h4>{{ $walk['missing'] }}</h4>
                            <p>{{ $walk['bank'] }}</p>
                            <a class="tg-btn" href="/tasks">{{ __('navigation.tasks') }}</a>
                        </div>
                    @elseif ($anchor === 'task-flow')
                        <a class="tg-btn tg-primary" href="?activeGroup=reports&amp;activeSub=performance#employee-example">{{ $walk['result'] }}</a>
                    @elseif ($anchor === 'sec-tasks-fields')
                        <p>{{ $walk['weight'] }}</p>
                        <p class="tg-note">{{ $labels['protected'] }}</p>
                    @elseif ($anchor === 'sec-workflow-sup')
                        <p class="tg-note">{{ $labels['scope'] }}</p>
                    @endif
                </section>

                @if ($loop->first)
                    <div data-topic dir="rtl" role="region" aria-label="{{ $labels['diagram'] }}">
                        <p class="tg-swipe tg-label tg-tools">{{ $labels['scroll'] }}</p>
                        @include('filament.pages.documentation.charts.'.$guide['chart'].'-chart')
                    </div>
                @endif
            @endforeach

            <section id="task-sample" class="tg-panel tg-sample" data-topic>
                <h3>{{ $walk['sample'] }}</h3>
                <p>{{ $walk[match ($topic) {
                    'supervision' => 'catalog_sample',
                    'assignments' => 'assignment_sample',
                    'notes' => 'notes_sample',
                }] }}</p>
                @if ($topic === 'assignments')
                    <a class="tg-btn" href="?activeGroup=reports&amp;activeSub=performance#task-score-example">{{ $walk['see_sample'] }}</a>
                @endif
            </section>

            <section id="{{ $guide['video'] }}" class="tg-panel tg-video" data-topic>
                <h3>{{ $labels['video'] }} · {{ $labels["card_{$topic}_title"] }}</h3>
                <video controls playsinline preload="metadata" id="{{ $guide['player'] }}">
                    @foreach (['vidoes', 'videos'] as $folder)
                        @foreach ($guide['files'] as $filename)
                            <source src="{{ asset($folder.'/'.$filename) }}" type="video/mp4">
                            <source src="/{{ $folder }}/{{ $filename }}" type="video/mp4">
                        @endforeach
                    @endforeach
                    {{ $labels['fallback'] }}
                </video>
            </section>
        @endif
    </div>
</div>
