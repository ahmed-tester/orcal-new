@php
    use App\Services\Documentation\PermissionsDocumentationData;

    $isRtl = app()->getLocale() === 'ar';
    $dir = $isRtl ? 'rtl' : 'ltr';
    $initialModule = PermissionsDocumentationData::normalizeModule($permissionsModule ?? null) ?? '';

    $modules = PermissionsDocumentationData::modules();
    $statuses = PermissionsDocumentationData::statusMeta();
    $matrixItems = PermissionsDocumentationData::matrixItems();
    $specialOps = PermissionsDocumentationData::specialOperations();
    $examples = PermissionsDocumentationData::examples();
    $exceptionsFaq = PermissionsDocumentationData::exceptionsFaq();

    $matrixByModule = [];
    foreach ($modules as $modKey => $modMeta) {
        $matrixByModule[$modKey] = array_values(array_filter(
            $matrixItems,
            static fn (array $item): bool => $item['module'] === $modKey,
        ));
    }

    $totalResourceCount = count($matrixItems);
@endphp

<style>
    .perm-guide-wrapper {
        color: #1e293b;
        display: flex;
        flex-direction: column;
        gap: 22px;
        text-align: start;
    }
    .dark .perm-guide-wrapper {
        color: #f1f5f9;
    }

    /* Top Hero Bar */
    .perm-top-bar {
        background: linear-gradient(135deg, #082c50 0%, #0e447b 55%, #0369a1 100%);
        border-radius: 16px;
        padding: 22px 26px;
        color: #ffffff;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        flex-wrap: wrap;
        box-shadow: 0 8px 24px -6px rgba(8, 44, 80, 0.25);
    }
    .perm-top-badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-size: 12px;
        font-weight: 800;
        padding: 3px 12px;
        border-radius: 9999px;
        background: rgba(255, 255, 255, 0.16);
        border: 1px solid rgba(255, 255, 255, 0.28);
        color: #e0f2fe;
        margin-bottom: 6px;
    }
    .perm-top-bar h1 {
        font-size: 22px;
        font-weight: 900;
        margin: 0;
        color: #ffffff;
    }
    .perm-top-bar p {
        font-size: 14px;
        color: #e2e8f0;
        margin: 6px 0 0 0;
        max-width: 780px;
    }

    /* Quick Section Navigation */
    .perm-quick-nav {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        padding: 10px 14px;
    }
    .dark .perm-quick-nav {
        background: #1e293b;
        border-color: #334155;
    }
    .perm-quick-link {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 7px 13px;
        border-radius: 9px;
        font-size: 13px;
        font-weight: 700;
        color: #334155;
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        text-decoration: none;
        transition: all 0.15s ease;
    }
    .dark .perm-quick-link {
        background: #0f172a;
        border-color: #334155;
        color: #cbd5e1;
    }
    .perm-quick-link:hover,
    .perm-quick-link:focus-visible {
        background: #eff6ff;
        border-color: #0284c7;
        color: #0369a1;
        outline: 2px solid #38bdf8;
        outline-offset: 2px;
    }
    .dark .perm-quick-link:hover,
    .dark .perm-quick-link:focus-visible {
        background: #1e3a8a;
        color: #ffffff;
    }

    /* Section Card */
    .perm-card {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 16px;
        padding: 22px 24px;
        box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
        scroll-margin-top: 90px;
    }
    .dark .perm-card {
        background: #1e293b;
        border-color: #334155;
    }
    .perm-card-head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
        margin-bottom: 16px;
        padding-bottom: 12px;
        border-bottom: 1px solid #e2e8f0;
    }
    .dark .perm-card-head {
        border-bottom-color: #334155;
    }
    .perm-card-head h2 {
        font-size: 19px;
        font-weight: 900;
        color: #0f172a;
        margin: 0;
    }
    .dark .perm-card-head h2 {
        color: #f8fafc;
    }
    .perm-card-head p {
        font-size: 13.5px;
        color: #64748b;
        margin: 4px 0 0 0;
    }
    .dark .perm-card-head p {
        color: #94a3b8;
    }

    /* Decision Summary */
    .perm-decision-summary {
        display: flex;
        flex-direction: column;
        gap: 14px;
    }
    .perm-decision-steps {
        margin: 0;
        padding-inline-start: 22px;
        display: flex;
        flex-direction: column;
        gap: 8px;
        font-size: 14px;
        color: #334155;
    }
    .dark .perm-decision-steps {
        color: #cbd5e1;
    }
    .perm-decision-bars-text {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
        gap: 12px;
    }
    .perm-bar-note {
        padding: 12px 15px;
        border-radius: 12px;
        font-size: 13.5px;
        line-height: 1.7;
    }
    .perm-bar-danger {
        background: #fef2f2;
        border: 1px solid #fecaca;
        color: #991b1b;
    }
    .dark .perm-bar-danger {
        background: rgba(153, 27, 27, 0.22);
        border-color: #991b1b;
        color: #fecaca;
    }
    .perm-bar-info {
        background: #eff6ff;
        border: 1px solid #bfdbfe;
        color: #1e3a8a;
    }
    .dark .perm-bar-info {
        background: rgba(30, 58, 138, 0.25);
        border-color: #1d4ed8;
        color: #bfdbfe;
    }

    /* Eligibility Grid */
    .perm-grid-2 {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
        gap: 14px;
    }
    .perm-grid-4 {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
        gap: 12px;
        margin-top: 14px;
    }
    .perm-info-box {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 14px 16px;
    }
    .dark .perm-info-box {
        background: #0f172a;
        border-color: #334155;
    }
    .perm-info-box h3 {
        font-size: 15px;
        font-weight: 800;
        color: #0f172a;
        margin: 0 0 8px 0;
    }
    .dark .perm-info-box h3 {
        color: #f8fafc;
    }
    .perm-info-box ul {
        margin: 0;
        padding-inline-start: 18px;
        font-size: 13.5px;
        color: #334155;
        display: flex;
        flex-direction: column;
        gap: 6px;
    }
    .dark .perm-info-box ul {
        color: #cbd5e1;
    }
    .perm-info-box p {
        margin: 0;
        font-size: 13.5px;
        color: #475569;
    }
    .dark .perm-info-box p {
        color: #cbd5e1;
    }
    .perm-distinction-card {
        border-inline-start: 4px solid #0284c7;
        background: #f8fafc;
        border-top: 1px solid #e2e8f0;
        border-bottom: 1px solid #e2e8f0;
        border-inline-end: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 13px 15px;
    }
    .dark .perm-distinction-card {
        background: #0f172a;
        border-color: #334155;
        border-inline-start-color: #38bdf8;
    }
    .perm-distinction-card h4 {
        font-size: 14px;
        font-weight: 800;
        margin: 0 0 5px 0;
        color: #0f172a;
    }
    .dark .perm-distinction-card h4 {
        color: #f8fafc;
    }
    .perm-distinction-card p {
        margin: 0;
        font-size: 13px;
        color: #475569;
    }
    .dark .perm-distinction-card p {
        color: #cbd5e1;
    }

    /* Filter Toolbar */
    .perm-filter-bar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 10px;
        padding: 14px 16px;
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        margin-bottom: 14px;
    }
    .dark .perm-filter-bar {
        background: #0f172a;
        border-color: #334155;
    }
    .perm-filter-input,
    .perm-filter-select {
        background: #ffffff;
        border: 1px solid #cbd5e1;
        border-radius: 9px;
        padding: 8px 12px;
        font-size: 13.5px;
        color: #0f172a;
        min-height: 40px;
    }
    .perm-filter-input {
        flex: 1 1 240px;
    }
    .perm-filter-select {
        flex: 0 1 210px;
    }
    .dark .perm-filter-input,
    .dark .perm-filter-select {
        background: #1e293b;
        border-color: #475569;
        color: #f8fafc;
    }
    .perm-filter-input:focus-visible,
    .perm-filter-select:focus-visible,
    .perm-clear-btn:focus-visible {
        outline: 2px solid #0284c7;
        outline-offset: 2px;
    }
    .perm-clear-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 8px 14px;
        border-radius: 9px;
        border: 1px solid #cbd5e1;
        background: #ffffff;
        color: #334155;
        font-size: 13px;
        font-weight: 700;
        cursor: pointer;
        min-height: 40px;
    }
    .dark .perm-clear-btn {
        background: #1e293b;
        border-color: #475569;
        color: #e2e8f0;
    }
    .perm-clear-btn:hover {
        background: #eff6ff;
        border-color: #0284c7;
        color: #0369a1;
    }
    .perm-result-counter {
        font-size: 13px;
        font-weight: 800;
        color: #0369a1;
        background: #e0f2fe;
        padding: 6px 12px;
        border-radius: 9999px;
    }
    .dark .perm-result-counter {
        background: rgba(2, 132, 199, 0.25);
        color: #7dd3fc;
    }

    /* Status Legend & Badges */
    .perm-legend {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 16px;
    }
    .perm-status-badge {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 3px 9px;
        border-radius: 9999px;
        font-size: 12px;
        font-weight: 800;
        white-space: nowrap;
        border: 1px solid transparent;
    }
    .perm-status-managed {
        background: #ecfdf5;
        color: #047857;
        border-color: #a7f3d0;
    }
    .dark .perm-status-managed {
        background: rgba(5, 150, 105, 0.2);
        color: #6ee7b7;
        border-color: #047857;
    }
    .perm-status-explicit {
        background: #eff6ff;
        color: #1d4ed8;
        border-color: #bfdbfe;
    }
    .dark .perm-status-explicit {
        background: rgba(29, 78, 216, 0.22);
        color: #93c5fd;
        border-color: #1d4ed8;
    }
    .perm-status-conditional {
        background: #fffbeb;
        color: #b45309;
        border-color: #fde68a;
    }
    .dark .perm-status-conditional {
        background: rgba(180, 83, 9, 0.22);
        color: #fcd34d;
        border-color: #b45309;
    }
    .perm-status-denied {
        background: #fef2f2;
        color: #b91c1c;
        border-color: #fecaca;
    }
    .dark .perm-status-denied {
        background: rgba(185, 28, 28, 0.24);
        color: #fca5a5;
        border-color: #b91c1c;
    }
    .perm-status-na {
        background: #f1f5f9;
        color: #475569;
        border-color: #cbd5e1;
    }
    .dark .perm-status-na {
        background: #0f172a;
        color: #94a3b8;
        border-color: #334155;
    }

    /* Equality Pills */
    .perm-eq-badge {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 11.5px;
        font-weight: 800;
        padding: 3px 9px;
        border-radius: 7px;
        white-space: nowrap;
    }
    .perm-eq-equal {
        background: #ecfdf5;
        color: #065f46;
    }
    .dark .perm-eq-equal {
        background: rgba(6, 95, 70, 0.3);
        color: #6ee7b7;
    }
    .perm-eq-different {
        background: #fef2f2;
        color: #991b1b;
    }
    .dark .perm-eq-different {
        background: rgba(153, 27, 27, 0.3);
        color: #fca5a5;
    }
    .perm-eq-conditional {
        background: #fffbeb;
        color: #92400e;
    }
    .dark .perm-eq-conditional {
        background: rgba(146, 64, 14, 0.3);
        color: #fde68a;
    }

    /* Module Matrix Sections */
    .perm-module-section {
        margin-bottom: 18px;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        overflow: hidden;
        background: #ffffff;
        scroll-margin-top: 90px;
    }
    .dark .perm-module-section {
        background: #1e293b;
        border-color: #334155;
    }
    .perm-module-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        padding: 12px 16px;
        background: #f1f5f9;
        border-bottom: 1px solid #e2e8f0;
    }
    .dark .perm-module-header {
        background: #0f172a;
        border-bottom-color: #334155;
    }
    .perm-module-header h3 {
        font-size: 15.5px;
        font-weight: 900;
        margin: 0;
        color: #0f172a;
    }
    .dark .perm-module-header h3 {
        color: #f8fafc;
    }

    .perm-table-scroll {
        width: 100%;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }
    .perm-matrix-table {
        width: 100%;
        min-width: 960px;
        border-collapse: collapse;
        font-size: 13px;
    }
    .perm-matrix-table th {
        background: #f8fafc;
        color: #334155;
        font-weight: 800;
        padding: 10px 10px;
        text-align: start;
        border-bottom: 1px solid #e2e8f0;
        white-space: nowrap;
    }
    .dark .perm-matrix-table th {
        background: #0f172a;
        color: #cbd5e1;
        border-bottom-color: #334155;
    }
    .perm-matrix-table td {
        padding: 10px 10px;
        border-bottom: 1px solid #e2e8f0;
        vertical-align: top;
        color: #1e293b;
    }
    .dark .perm-matrix-table td {
        border-bottom-color: #334155;
        color: #e2e8f0;
    }
    .perm-sticky-col {
        position: sticky;
        inset-inline-start: 0;
        background: #ffffff;
        z-index: 2;
        min-width: 175px;
        max-width: 220px;
        box-shadow: -2px 0 6px rgba(15, 23, 42, 0.04);
    }
    .dark .perm-sticky-col {
        background: #1e293b;
    }
    .perm-matrix-table thead .perm-sticky-col {
        background: #f8fafc;
        z-index: 3;
    }
    .dark .perm-matrix-table thead .perm-sticky-col {
        background: #0f172a;
    }
    .perm-resource-name {
        font-size: 13.5px;
        font-weight: 800;
        color: #0f172a;
        margin: 0 0 4px 0;
    }
    .dark .perm-resource-name {
        color: #f8fafc;
    }
    .perm-resource-anchor {
        scroll-margin-top: 90px;
    }
    .perm-sr-only {
        position: absolute;
        width: 1px;
        height: 1px;
        padding: 0;
        margin: -1px;
        overflow: hidden;
        clip: rect(0, 0, 0, 0);
        white-space: nowrap;
        border: 0;
    }
    .perm-actor-tag {
        display: inline-block;
        padding: 2px 8px;
        border-radius: 6px;
        font-size: 12px;
        font-weight: 800;
        background: #e2e8f0;
        color: #1e293b;
        white-space: nowrap;
    }
    .dark .perm-actor-tag {
        background: #334155;
        color: #f1f5f9;
    }
    .perm-actor-owner {
        background: #dbeafe;
        color: #1e40af;
    }
    .dark .perm-actor-owner {
        background: rgba(30, 64, 175, 0.35);
        color: #bfdbfe;
    }
    .perm-actor-supervisor {
        background: #ccfbf1;
        color: #115e59;
    }
    .dark .perm-actor-supervisor {
        background: rgba(17, 94, 89, 0.35);
        color: #99f6e4;
    }
    .perm-cell-text {
        min-width: 170px;
        font-size: 12.5px;
        line-height: 1.65;
        color: #334155;
    }
    .dark .perm-cell-text {
        color: #cbd5e1;
    }

    .perm-empty-state {
        text-align: center;
        padding: 28px 18px;
        background: #f8fafc;
        border: 1px dashed #cbd5e1;
        border-radius: 12px;
        color: #475569;
        font-size: 14px;
        font-weight: 700;
    }
    .dark .perm-empty-state {
        background: #0f172a;
        border-color: #475569;
        color: #cbd5e1;
    }

    /* Special Operations Grid */
    .perm-ops-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(290px, 1fr));
        gap: 14px;
    }
    .perm-op-card {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 15px 16px;
        display: flex;
        flex-direction: column;
        gap: 8px;
        scroll-margin-top: 90px;
    }
    .dark .perm-op-card {
        background: #0f172a;
        border-color: #334155;
    }
    .perm-op-card h3 {
        font-size: 14.5px;
        font-weight: 800;
        margin: 0;
        color: #0f172a;
    }
    .dark .perm-op-card h3 {
        color: #f8fafc;
    }
    .perm-op-card p {
        margin: 0;
        font-size: 13px;
        color: #475569;
        line-height: 1.65;
    }
    .dark .perm-op-card p {
        color: #cbd5e1;
    }
    .perm-op-cond {
        font-size: 12.5px;
        padding: 8px 10px;
        border-radius: 8px;
        background: #ffffff;
        border: 1px solid #e2e8f0;
        color: #334155;
    }
    .dark .perm-op-cond {
        background: #1e293b;
        border-color: #334155;
        color: #cbd5e1;
    }

    /* Examples */
    .perm-examples-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
        gap: 14px;
    }
    .perm-example-card {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-inline-start: 4px solid #0284c7;
        border-radius: 12px;
        padding: 15px 16px;
        display: flex;
        flex-direction: column;
        gap: 8px;
    }
    .dark .perm-example-card {
        background: #0f172a;
        border-color: #334155;
        border-inline-start-color: #38bdf8;
    }
    .perm-example-card h3 {
        font-size: 15px;
        font-weight: 800;
        margin: 0;
        color: #0f172a;
    }
    .dark .perm-example-card h3 {
        color: #f8fafc;
    }
    .perm-example-card p {
        margin: 0;
        font-size: 13.5px;
        color: #334155;
    }
    .dark .perm-example-card p {
        color: #cbd5e1;
    }

    /* FAQ Details */
    .perm-faq-list {
        display: flex;
        flex-direction: column;
        gap: 10px;
    }
    .perm-faq-item {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 14px 16px;
        scroll-margin-top: 90px;
    }
    .dark .perm-faq-item {
        background: #0f172a;
        border-color: #334155;
    }
    .perm-faq-item h3 {
        font-size: 15px;
        font-weight: 800;
        margin: 0 0 6px 0;
        color: #0f172a;
    }
    .dark .perm-faq-item h3 {
        color: #f8fafc;
    }
    .perm-faq-item p {
        margin: 0;
        font-size: 13.5px;
        color: #334155;
        line-height: 1.75;
    }
    .dark .perm-faq-item p {
        color: #cbd5e1;
    }
</style>

<div
    class="perm-guide-wrapper"
    dir="{{ $dir }}"
    x-data="{
        search: '',
        moduleFilter: @js($initialModule),
        equalityFilter: '',
        totalCount: {{ $totalResourceCount }},
        visibleCount: {{ $totalResourceCount }},
        normalize(val) {
            if (!val) return '';
            return String(val)
                .toLowerCase()
                .replace(/[\u0610-\u061A\u064B-\u065F\u0670\u06D6-\u06ED\u0640]/g, '')
                .replace(/[أإآٱ]/g, 'ا')
                .replace(/ة/g, 'ه')
                .replace(/ى/g, 'ي')
                .replace(/ؤ/g, 'و')
                .replace(/ئ/g, 'ي')
                .replace(/\s+/g, ' ')
                .trim();
        },
        matchesItem(itemModule, itemEquality, searchBlob) {
            if (this.moduleFilter && itemModule !== this.moduleFilter) {
                return false;
            }
            if (this.equalityFilter && itemEquality !== this.equalityFilter) {
                return false;
            }
            const q = this.normalize(this.search);
            if (!q) {
                return true;
            }
            const hay = this.normalize(searchBlob);
            return q.split(' ').every((tok) => hay.includes(tok));
        },
        moduleHasVisible(modKey) {
            if (this.moduleFilter && this.moduleFilter !== modKey) {
                return false;
            }
            const nodes = this.$root.querySelectorAll('[data-perm-item-module=&quot;' + modKey + '&quot;]');
            for (const el of nodes) {
                if (this.matchesItem(el.dataset.permItemModule, el.dataset.permItemEquality, el.dataset.permSearch)) {
                    return true;
                }
            }
            return false;
        },
        recount() {
            let count = 0;
            const nodes = this.$root.querySelectorAll('[data-perm-item-id]');
            for (const el of nodes) {
                if (this.matchesItem(el.dataset.permItemModule, el.dataset.permItemEquality, el.dataset.permSearch)) {
                    count++;
                }
            }
            this.visibleCount = count;
        },
        clearFilters() {
            this.search = '';
            this.moduleFilter = '';
            this.equalityFilter = '';
            this.recount();
        },
        applyExternalModule(detail) {
            const payload = detail || {};
            const mod = Array.isArray(payload) ? (payload[0]?.module || '') : (payload.module || '');
            this.search = '';
            this.equalityFilter = '';
            this.moduleFilter = mod;
            this.recount();
        },
        init() {
            this.$watch('search', () => this.recount());
            this.$watch('moduleFilter', () => this.recount());
            this.$watch('equalityFilter', () => this.recount());
            this.recount();
        }
    }"
    x-on:doc-permissions-reset-filters.window="clearFilters()"
    x-on:doc-permissions-set-module.window="applyExternalModule($event.detail)"
>
    {{-- Hero Header --}}
    <div class="perm-top-bar">
        <div>
            <span class="perm-top-badge">🛡️ {{ __('documentation.permissions_guide.tag') }}</span>
            <h1>{{ __('documentation.permissions_guide.title') }}</h1>
            <p>{{ __('documentation.permissions_guide.subtitle') }}</p>
        </div>
    </div>

    {{-- Quick Jump Navigation --}}
    <nav class="perm-quick-nav" aria-label="{{ __('documentation.permissions_guide.quick_nav_aria') }}">
        <a href="#sec-permissions-decision" class="perm-quick-link">1. {{ __('documentation.permissions_guide.nav.decision') }}</a>
        <a href="#sec-permissions-eligibility" class="perm-quick-link">2. {{ __('documentation.permissions_guide.nav.eligibility') }}</a>
        <a href="#sec-permissions-matrix" class="perm-quick-link">3. {{ __('documentation.permissions_guide.nav.matrix') }}</a>
        <a href="#sec-permissions-special-ops" class="perm-quick-link">4. {{ __('documentation.permissions_guide.nav.special_ops') }}</a>
        <a href="#sec-permissions-examples" class="perm-quick-link">5. {{ __('documentation.permissions_guide.nav.examples') }}</a>
        <a href="#sec-permissions-exceptions" class="perm-quick-link">6. {{ __('documentation.permissions_guide.nav.exceptions') }}</a>
    </nav>

    {{-- Section A: How Decisions Are Made --}}
    <section id="sec-permissions-decision" class="perm-card">
        <div class="perm-card-head">
            <div>
                <h2>{{ __('documentation.permissions_guide.decision.heading') }}</h2>
                <p>{{ __('documentation.permissions_guide.decision.intro') }}</p>
            </div>
        </div>

        @include('filament.pages.documentation.charts.permissions-chart')
    </section>

    {{-- Section B: Eligibility & Scope Separation --}}
    <section id="sec-permissions-eligibility" class="perm-card">
        <div class="perm-card-head">
            <div>
                <h2>{{ __('documentation.permissions_guide.eligibility.heading') }}</h2>
                <p>{{ __('documentation.permissions_guide.eligibility.intro') }}</p>
            </div>
        </div>

        <div class="perm-grid-2">
            <div class="perm-info-box">
                <h3>{{ __('documentation.permissions_guide.eligibility.conditions_title') }}</h3>
                <ul>
                    <li>{{ __('documentation.permissions_guide.eligibility.cond_active_account') }}</li>
                    <li>{{ __('documentation.permissions_guide.eligibility.cond_saudi') }}</li>
                    <li>{{ __('documentation.permissions_guide.eligibility.cond_non_temp') }}</li>
                    <li>{{ __('documentation.permissions_guide.eligibility.cond_layer3_chain') }}</li>
                    <li>{{ __('documentation.permissions_guide.eligibility.cond_shared_dept') }}</li>
                    <li>{{ __('documentation.permissions_guide.eligibility.cond_no_title_needed') }}</li>
                </ul>
            </div>

            <div class="perm-info-box">
                <h3>{{ __('documentation.permissions_guide.eligibility.union_title') }}</h3>
                <ul>
                    <li>{{ __('documentation.permissions_guide.eligibility.union_managed') }}</li>
                    <li>{{ __('documentation.permissions_guide.eligibility.union_owner_exclusive') }}</li>
                    <li>{{ __('documentation.permissions_guide.eligibility.union_empty_scope') }}</li>
                    <li>{{ __('documentation.permissions_guide.eligibility.union_loss_of_eligibility') }}</li>
                </ul>
            </div>
        </div>

        <div class="perm-grid-4">
            <div class="perm-distinction-card">
                <h4>{{ __('documentation.permissions_guide.eligibility.dist_ownership_title') }}</h4>
                <p>{{ __('documentation.permissions_guide.eligibility.dist_ownership_desc') }}</p>
            </div>
            <div class="perm-distinction-card">
                <h4>{{ __('documentation.permissions_guide.eligibility.dist_layer3_title') }}</h4>
                <p>{{ __('documentation.permissions_guide.eligibility.dist_layer3_desc') }}</p>
            </div>
            <div class="perm-distinction-card">
                <h4>{{ __('documentation.permissions_guide.eligibility.dist_access_title') }}</h4>
                <p>{{ __('documentation.permissions_guide.eligibility.dist_access_desc') }}</p>
            </div>
            <div class="perm-distinction-card">
                <h4>{{ __('documentation.permissions_guide.eligibility.dist_task_team_title') }}</h4>
                <p>{{ __('documentation.permissions_guide.eligibility.dist_task_team_desc') }}</p>
            </div>
        </div>
    </section>

    {{-- Section C: Interactive Comparison Matrix (Wrapper div so inner module sections are non-nested for search indexing) --}}
    <div id="sec-permissions-matrix" class="perm-card">
        <div class="perm-card-head">
            <div>
                <h2>{{ __('documentation.permissions_guide.matrix_section.heading') }}</h2>
                <p>{{ __('documentation.permissions_guide.matrix_section.intro') }}</p>
            </div>
            <span class="perm-result-counter" aria-live="polite">
                <span x-text="visibleCount">{{ $totalResourceCount }}</span> / {{ $totalResourceCount }} {{ __('documentation.permissions_guide.matrix_section.resources_label') }}
            </span>
        </div>

        {{-- Status Legend --}}
        <div class="perm-legend" aria-label="{{ __('documentation.permissions_guide.matrix_section.legend_aria') }}">
            @foreach($statuses as $st)
                <span class="perm-status-badge {{ $st['css'] }}">
                    <span aria-hidden="true">{{ $st['icon'] }}</span>
                    <span>{{ __($st['label_key']) }}</span>
                </span>
            @endforeach
        </div>

        {{-- Interactive Alpine Filters --}}
        <div class="perm-filter-bar">
            <input
                type="search"
                class="perm-filter-input"
                x-model="search"
                placeholder="{{ __('documentation.permissions_guide.matrix_section.search_placeholder') }}"
                aria-label="{{ __('documentation.permissions_guide.matrix_section.search_placeholder') }}"
            />

            <select
                class="perm-filter-select"
                x-model="moduleFilter"
                aria-label="{{ __('documentation.permissions_guide.matrix_section.filter_module_aria') }}"
            >
                <option value="">{{ __('documentation.permissions_guide.matrix_section.all_modules') }}</option>
                @foreach($modules as $modKey => $modMeta)
                    <option value="{{ $modKey }}">{{ __($modMeta['label_key']) }}</option>
                @endforeach
            </select>

            <select
                class="perm-filter-select"
                x-model="equalityFilter"
                aria-label="{{ __('documentation.permissions_guide.matrix_section.filter_equality_aria') }}"
            >
                <option value="">{{ __('documentation.permissions_guide.matrix_section.all_equalities') }}</option>
                <option value="equal">{{ __('documentation.permissions_guide.equality.equal') }}</option>
                <option value="different">{{ __('documentation.permissions_guide.equality.different') }}</option>
                <option value="conditional">{{ __('documentation.permissions_guide.equality.conditional') }}</option>
            </select>

            <button
                type="button"
                class="perm-clear-btn"
                x-show="search !== '' || moduleFilter !== '' || equalityFilter !== ''"
                x-on:click="clearFilters()"
            >
                ✕ {{ __('documentation.permissions_guide.matrix_section.clear_filters') }}
            </button>
        </div>

        {{-- Empty State --}}
        <div class="perm-empty-state" x-show="visibleCount === 0" x-cloak>
            {{ __('documentation.permissions_guide.matrix_section.no_results') }}
        </div>

        {{-- Per-Module Containers with Independent Per-Resource Sections (no 900-char truncation or duplicates) --}}
        @foreach($modules as $modKey => $modMeta)
            @php
                $items = $matrixByModule[$modKey] ?? [];
            @endphp
            @if(! empty($items))
                <div
                    id="{{ $modMeta['section_id'] }}"
                    class="perm-module-section"
                    x-show="moduleHasVisible('{{ $modKey }}')"
                >
                    <div class="perm-module-header">
                        <h3>{{ __($modMeta['label_key']) }}</h3>
                        <span class="perm-actor-tag">{{ count($items) }} {{ __('documentation.permissions_guide.matrix_section.resources_label') }}</span>
                    </div>

                    <div class="perm-table-scroll">
                        <table class="perm-matrix-table">
                            <thead>
                                <tr>
                                    <th class="perm-sticky-col">{{ __('documentation.permissions_guide.columns.resource') }}</th>
                                    <th>{{ __('documentation.permissions_guide.columns.actor') }}</th>
                                    <th>{{ __('documentation.permissions_guide.columns.view_any') }}</th>
                                    <th>{{ __('documentation.permissions_guide.columns.view') }}</th>
                                    <th>{{ __('documentation.permissions_guide.columns.create') }}</th>
                                    <th>{{ __('documentation.permissions_guide.columns.update') }}</th>
                                    <th>{{ __('documentation.permissions_guide.columns.delete') }}</th>
                                    <th>{{ __('documentation.permissions_guide.columns.special_ops') }}</th>
                                    <th>{{ __('documentation.permissions_guide.columns.reason') }}</th>
                                </tr>
                            </thead>
                            @foreach($items as $item)
                                @php
                                    $itemName = __($item['name_key']);
                                    $modLabel = __($modMeta['label_key']);
                                    $searchParts = [$itemName, $modLabel];
                                    foreach ($item['rows'] as $r) {
                                        $searchParts[] = __($r['special_key']);
                                        $searchParts[] = __($r['reason_key']);
                                    }
                                    $searchBlob = implode(' ', $searchParts);
                                    $eqClass = match ($item['equality']) {
                                        'equal' => 'perm-eq-equal',
                                        'different' => 'perm-eq-different',
                                        default => 'perm-eq-conditional',
                                    };
                                    $eqLabel = __('documentation.permissions_guide.equality.'.$item['equality']);
                                @endphp
                                <tbody
                                    data-perm-item-id="{{ $item['id'] }}"
                                    data-perm-item-module="{{ $modKey }}"
                                    data-perm-item-equality="{{ $item['equality'] }}"
                                    data-perm-search="{{ $searchBlob }}"
                                    x-show="matchesItem('{{ $modKey }}', '{{ $item['equality'] }}', $el.dataset.permSearch)"
                                >
                                    @foreach($item['rows'] as $rowIndex => $row)
                                        @php
                                            $actorClass = match ($row['actor']) {
                                                'owner' => 'perm-actor-owner',
                                                'supervisor' => 'perm-actor-supervisor',
                                                default => '',
                                            };
                                            $actorLabel = __('documentation.permissions_guide.actors.'.$row['actor']);
                                        @endphp
                                        <tr>
                                            @if($rowIndex === 0)
                                                <td class="perm-sticky-col" rowspan="{{ count($item['rows']) }}">
                                                    <section id="{{ $item['id'] }}" class="perm-resource-anchor">
                                                        <h4 class="perm-resource-name">{{ $itemName }}</h4>
                                                        <span class="perm-eq-badge {{ $eqClass }}">{{ $eqLabel }}</span>
                                                        <span class="perm-sr-only">
                                                            {{ $modLabel }} —
                                                            @foreach($item['rows'] as $srRow)
                                                                {{ __('documentation.permissions_guide.actors.'.$srRow['actor']) }}:
                                                                {{ __($srRow['special_key']) }} {{ __($srRow['reason_key']) }}
                                                            @endforeach
                                                        </span>
                                                    </section>
                                                </td>
                                            @endif
                                            <td>
                                                <span class="perm-actor-tag {{ $actorClass }}">{{ $actorLabel }}</span>
                                            </td>
                                            @foreach(['view_any', 'view', 'create', 'update', 'delete'] as $col)
                                                @php
                                                    $stMeta = $statuses[$row[$col]] ?? $statuses['na'];
                                                @endphp
                                                <td>
                                                    <span class="perm-status-badge {{ $stMeta['css'] }}">
                                                        <span aria-hidden="true">{{ $stMeta['icon'] }}</span>
                                                        <span>{{ __($stMeta['label_key']) }}</span>
                                                    </span>
                                                </td>
                                            @endforeach
                                            <td class="perm-cell-text">{{ __($row['special_key']) }}</td>
                                            <td class="perm-cell-text">{{ __($row['reason_key']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            @endforeach
                        </table>
                    </div>
                </div>
            @endif
        @endforeach
    </div>

    {{-- Section C.2: Special Operations (each family is its own non-nested section for accurate search indexing) --}}
    <div id="sec-permissions-special-ops" class="perm-card">
        <div class="perm-card-head">
            <div>
                <h2>{{ __('documentation.permissions_guide.special_ops_section.heading') }}</h2>
                <p>{{ __('documentation.permissions_guide.special_ops_section.intro') }}</p>
            </div>
        </div>

        <div class="perm-ops-grid">
            @foreach($specialOps as $op)
                @php
                    $opStatus = $statuses[$op['status']] ?? $statuses['conditional'];
                    $opModLabel = __($modules[$op['module']]['label_key']);
                @endphp
                <section id="{{ $op['id'] }}" class="perm-op-card">
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap;">
                        <span class="perm-actor-tag">{{ $opModLabel }}</span>
                        <span class="perm-status-badge {{ $opStatus['css'] }}">
                            <span aria-hidden="true">{{ $opStatus['icon'] }}</span>
                            <span>{{ __($opStatus['label_key']) }}</span>
                        </span>
                    </div>
                    <h3>{{ __($op['title_key']) }}</h3>
                    <p>{{ __($op['desc_key']) }}</p>
                    <div class="perm-op-cond">
                        <strong>{{ __('documentation.permissions_guide.special_ops_section.conditions_label') }}:</strong>
                        {{ __($op['conditions_key']) }}
                    </div>
                </section>
            @endforeach
        </div>
    </div>

    {{-- Section D: Practical Examples --}}
    <section id="sec-permissions-examples" class="perm-card">
        <div class="perm-card-head">
            <div>
                <h2>{{ __('documentation.permissions_guide.examples_section.heading') }}</h2>
                <p>{{ __('documentation.permissions_guide.examples_section.intro') }}</p>
            </div>
        </div>

        <div class="perm-examples-grid">
            @foreach($examples as $example)
                <article id="{{ $example['id'] }}" class="perm-example-card">
                    <h3>{{ __($example['title_key']) }}</h3>
                    <p><strong>{{ __('documentation.permissions_guide.examples_section.scenario_label') }}:</strong> {{ __($example['scenario_key']) }}</p>
                    <p><strong>{{ __('documentation.permissions_guide.examples_section.outcome_label') }}:</strong> {{ __($example['outcome_key']) }}</p>
                </article>
            @endforeach
        </div>
    </section>

    {{-- Section E: Exceptions & FAQ --}}
    <div id="sec-permissions-exceptions" class="perm-card">
        <div class="perm-card-head">
            <div>
                <h2>{{ __('documentation.permissions_guide.exceptions_section.heading') }}</h2>
                <p>{{ __('documentation.permissions_guide.exceptions_section.intro') }}</p>
            </div>
        </div>

        <div class="perm-faq-list">
            @foreach($exceptionsFaq as $faq)
                <section id="{{ $faq['id'] }}" class="perm-faq-item">
                    <h3>{{ __($faq['q_key']) }}</h3>
                    <p>{{ __($faq['a_key']) }}</p>
                </section>
            @endforeach
        </div>
    </div>
</div>
