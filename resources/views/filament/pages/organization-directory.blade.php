<x-filament-panels::page>
    <div class="org-dir-wrap">
        @if ($companies['can_view'] || $owners['can_view'])
            <div class="org-dir-stats-grid">
                @if ($companies['can_view'])
                    <a href="{{ $companies['index_url'] }}" class="org-dir-stat-card org-dir-stat-card--interactive">
                        <div class="org-dir-stat-top">
                            <span class="org-dir-stat-label">{{ __('organization.directory.stats.total_companies') }}</span>
                            <span class="org-dir-stat-icon org-dir-stat-icon--navy">
                                <x-heroicon-o-building-office-2 class="org-dir-icon-md" />
                            </span>
                        </div>
                        <div class="org-dir-stat-value">{{ number_format($companies['total']) }}</div>
                        <div class="org-dir-stat-sub">
                            {{ __('organization.directory.stats.branches_total', [
                                'branches' => number_format($companies['branches_total']),
                            ]) }}
                        </div>
                    </a>

                    <div class="org-dir-stat-card">
                        <div class="org-dir-stat-top">
                            <span class="org-dir-stat-label">{{ __('organization.directory.stats.active_companies') }}</span>
                            <span class="org-dir-stat-icon org-dir-stat-icon--emerald">
                                <x-heroicon-o-check-circle class="org-dir-icon-md" />
                            </span>
                        </div>
                        <div class="org-dir-stat-value">{{ number_format($companies['active']) }}</div>
                        <div class="org-dir-stat-sub">
                            {{ __('organization.directory.stats.of_total', ['total' => number_format($companies['total'])]) }}
                        </div>
                    </div>
                @endif

                @if ($owners['can_view'])
                    <a href="{{ $owners['index_url'] }}" class="org-dir-stat-card org-dir-stat-card--interactive">
                        <div class="org-dir-stat-top">
                            <span class="org-dir-stat-label">{{ __('organization.directory.stats.total_owners') }}</span>
                            <span class="org-dir-stat-icon org-dir-stat-icon--indigo">
                                <x-heroicon-o-users class="org-dir-icon-md" />
                            </span>
                        </div>
                        <div class="org-dir-stat-value">{{ number_format($owners['total']) }}</div>
                        <div class="org-dir-stat-sub">{{ __('organization.directory.stats.view_all_owners') }}</div>
                    </a>

                    <div class="org-dir-stat-card">
                        <div class="org-dir-stat-top">
                            <span class="org-dir-stat-label">{{ __('organization.directory.stats.active_owners') }}</span>
                            <span class="org-dir-stat-icon org-dir-stat-icon--teal">
                                <x-heroicon-o-shield-check class="org-dir-icon-md" />
                            </span>
                        </div>
                        <div class="org-dir-stat-value">{{ number_format($owners['active']) }}</div>
                        <div class="org-dir-stat-sub">
                            {{ __('organization.directory.stats.of_total', ['total' => number_format($owners['total'])]) }}
                        </div>
                    </div>
                @endif
            </div>
        @endif
    </div>

    <style>
        .org-dir-wrap {
            display: flex;
            flex-direction: column;
            gap: 1.25rem;
        }

        .org-dir-icon-md {
            width: 1.25rem;
            height: 1.25rem;
            flex-shrink: 0;
        }

        .org-dir-stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 1rem;
        }

        .org-dir-stat-card {
            display: flex;
            flex-direction: column;
            gap: 0.45rem;
            padding: 1.1rem 1.2rem;
            border-radius: 1rem;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
            text-decoration: none;
            transition: transform 0.16s ease, box-shadow 0.16s ease, border-color 0.16s ease;
        }

        .org-dir-stat-card--interactive:hover {
            transform: translateY(-2px);
            border-color: #93c5fd;
            box-shadow: 0 8px 18px rgba(15, 23, 42, 0.06);
        }

        .org-dir-stat-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
        }

        .org-dir-stat-label {
            font-size: 0.85rem;
            font-weight: 600;
            color: #475569;
        }

        .org-dir-stat-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 2.25rem;
            height: 2.25rem;
            border-radius: 0.7rem;
            flex-shrink: 0;
        }

        .org-dir-stat-icon--navy {
            background: rgba(8, 44, 80, 0.09);
            color: #082c50;
        }

        .org-dir-stat-icon--emerald {
            background: rgba(16, 185, 129, 0.12);
            color: #059669;
        }

        .org-dir-stat-icon--indigo {
            background: rgba(37, 99, 235, 0.1);
            color: #1d4ed8;
        }

        .org-dir-stat-icon--teal {
            background: rgba(14, 116, 144, 0.12);
            color: #0e7490;
        }

        .org-dir-stat-value {
            font-size: 1.75rem;
            font-weight: 800;
            line-height: 1.15;
            color: #0f172a;
        }

        .org-dir-stat-sub {
            font-size: 0.78rem;
            color: #64748b;
        }

        .dark .org-dir-stat-card {
            background: #0f172a;
            border-color: #1e293b;
        }

        .dark .org-dir-stat-card--interactive:hover {
            border-color: #3b82f6;
        }

        .dark .org-dir-stat-label {
            color: #cbd5e1;
        }

        .dark .org-dir-stat-value {
            color: #f8fafc;
        }

        .dark .org-dir-stat-sub {
            color: #94a3b8;
        }

        .dark .org-dir-stat-icon--navy {
            background: rgba(59, 130, 246, 0.16);
            color: #93c5fd;
        }

        .dark .org-dir-stat-icon--indigo {
            background: rgba(99, 102, 241, 0.18);
            color: #a5b4fc;
        }
    </style>
</x-filament-panels::page>
