<x-filament-widgets::widget>
    <style>
        .dmw-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
            gap: 0.75rem;
        }
        .dmw-card {
            display: flex;
            align-items: flex-start;
            gap: 0.75rem;
            padding: 0.875rem 1rem;
            border-radius: 0.75rem;
            border: 1px solid #e5e7eb;
            background-color: #ffffff;
            text-decoration: none;
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
            transition: border-color 0.15s ease, box-shadow 0.15s ease, transform 0.15s ease;
        }
        .dmw-card:hover {
            border-color: #3b82f6;
            box-shadow: 0 4px 12px -2px rgba(59, 130, 246, 0.14);
            transform: translateY(-1px);
        }
        .dark .dmw-card {
            background-color: #111827;
            border-color: #374151;
        }
        .dark .dmw-card:hover {
            border-color: #60a5fa;
        }
        .dmw-icon-box {
            width: 2.5rem;
            height: 2.5rem;
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 0.625rem;
            background-color: #eff6ff;
            color: #2563eb;
        }
        .dark .dmw-icon-box {
            background-color: rgba(37, 99, 235, 0.18);
            color: #60a5fa;
        }
        .dmw-icon-box svg {
            width: 1.25rem;
            height: 1.25rem;
        }
        .dmw-content {
            min-width: 0;
            flex: 1;
        }
        .dmw-title {
            font-size: 0.875rem;
            font-weight: 600;
            color: #111827;
            line-height: 1.35;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .dmw-card:hover .dmw-title {
            color: #2563eb;
        }
        .dark .dmw-title {
            color: #f9fafb;
        }
        .dark .dmw-card:hover .dmw-title {
            color: #60a5fa;
        }
        .dmw-desc {
            margin-top: 0.2rem;
            font-size: 0.75rem;
            color: #6b7280;
            line-height: 1.45;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        .dark .dmw-desc {
            color: #9ca3af;
        }
        .dmw-badges {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
        }
    </style>

    @if ($modules !== [])
        <x-filament::section
            :heading="$hasStats ? __('dashboard.shortcuts.section_heading') : __('dashboard.shortcuts.workspace_heading')"
            :description="$hasStats ? __('dashboard.shortcuts.section_desc') : __('dashboard.shortcuts.workspace_desc')"
            icon="heroicon-o-squares-2x2"
            :collapsible="$hasStats"
            :collapsed="$hasStats"
        >
            <div class="dmw-grid">
                @foreach ($modules as $module)
                    <a href="{{ $module['url'] }}" class="dmw-card">
                        <div class="dmw-icon-box">
                            <x-filament::icon :icon="$module['icon']" />
                        </div>

                        <div class="dmw-content">
                            <div class="dmw-title">{{ $module['label'] }}</div>
                            <div class="dmw-desc">{{ $module['description'] }}</div>
                        </div>
                    </a>
                @endforeach
            </div>
        </x-filament::section>
    @elseif ($permissionsFallback !== null)
        <x-filament::section
            :heading="__('dashboard.my_permissions.heading')"
            :description="__('dashboard.my_permissions.description')"
            icon="heroicon-o-shield-check"
        >
            <div class="dmw-badges">
                @foreach ($permissionsFallback['permissions'] as $permissionLabel)
                    <x-filament::badge color="info">
                        {{ $permissionLabel }}
                    </x-filament::badge>
                @endforeach
            </div>
        </x-filament::section>
    @elseif (! $hasStats)
        <x-filament::section
            :heading="__('dashboard.empty.heading')"
            :description="__('dashboard.empty.description')"
            icon="heroicon-o-lock-closed"
        />
    @endif
</x-filament-widgets::widget>
