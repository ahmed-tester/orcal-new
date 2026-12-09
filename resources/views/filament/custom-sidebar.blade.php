<style>
    /* Custom Navy Blue Sidebar Theme */
    :root {
        --custom-sidebar-bg: #04386c;
        --custom-sidebar-active-bg: #ffffff;
        --custom-sidebar-active-text: #04386c;
        --custom-sidebar-text: #ffffff;
        --custom-sidebar-text-muted: rgba(255, 255, 255, 0.82);
        --custom-sidebar-hover-bg: rgba(255, 255, 255, 0.12);
    }

    /* Main Sidebar Container (Light & Dark mode) */
    #fi-main-sidebar,
    .fi-main-sidebar,
    aside.fi-sidebar,
    .dark #fi-main-sidebar,
    .dark .fi-main-sidebar,
    .dark aside.fi-sidebar {
        background-color: var(--custom-sidebar-bg) !important;
        background: linear-gradient(180deg, #054584 0%, #032d57 100%) !important;
        border-inline-end: 1px solid rgba(255, 255, 255, 0.08) !important;
    }

    /* Header, Footer & Navigation in Sidebar */
    .fi-main-sidebar .fi-sidebar-header,
    .fi-main-sidebar .fi-sidebar-header-ctn,
    .fi-main-sidebar .fi-sidebar-footer,
    .fi-main-sidebar .fi-sidebar-nav,
    .dark .fi-main-sidebar .fi-sidebar-header,
    .dark .fi-main-sidebar .fi-sidebar-header-ctn,
    .dark .fi-main-sidebar .fi-sidebar-footer,
    .dark .fi-main-sidebar .fi-sidebar-nav {
        background-color: transparent !important;
        background: transparent !important;
    }

    .fi-main-sidebar .fi-sidebar-header {
        border-bottom: 1px solid rgba(255, 255, 255, 0.1) !important;
    }

    .fi-main-sidebar .fi-logo,
    .fi-main-sidebar .fi-sidebar-header span,
    .fi-main-sidebar .fi-sidebar-header a,
    .fi-main-sidebar .fi-sidebar-header .fi-icon,
    .fi-main-sidebar .fi-sidebar-header svg {
        color: #ffffff !important;
    }

    /* Hide any sidebar navigation group that has no visible items (Permissions Security) */
    .fi-sidebar-group:not(:has(.fi-sidebar-item)),
    .fi-main-sidebar .fi-sidebar-group:not(:has(.fi-sidebar-item)) {
        display: none !important;
    }

    /* Group Labels & Group Toggle Buttons */
    .fi-main-sidebar .fi-sidebar-group-label,
    .fi-main-sidebar .fi-sidebar-group-btn span,
    .fi-main-sidebar .fi-sidebar-group-btn,
    .dark .fi-main-sidebar .fi-sidebar-group-label,
    .dark .fi-main-sidebar .fi-sidebar-group-btn span,
    .dark .fi-main-sidebar .fi-sidebar-group-btn {
        color: var(--custom-sidebar-text) !important;
        font-weight: 600 !important;
    }

    .fi-main-sidebar .fi-sidebar-group-btn:hover {
        background-color: var(--custom-sidebar-hover-bg) !important;
        border-radius: 0.5rem !important;
    }

    .fi-main-sidebar .fi-sidebar-group-btn .fi-icon,
    .fi-main-sidebar .fi-sidebar-group-btn svg,
    .fi-main-sidebar .fi-sidebar-group-collapse-btn,
    .dark .fi-main-sidebar .fi-sidebar-group-btn .fi-icon,
    .dark .fi-main-sidebar .fi-sidebar-group-btn svg,
    .dark .fi-main-sidebar .fi-sidebar-group-collapse-btn {
        color: var(--custom-sidebar-text-muted) !important;
    }

    /* Standard Inactive Items */
    .fi-main-sidebar .fi-sidebar-item-btn {
        color: var(--custom-sidebar-text) !important;
        transition: all 0.15s ease-in-out !important;
        border-radius: 0.5rem !important;
        margin-bottom: 2px !important;
    }

    .fi-main-sidebar .fi-sidebar-item:not(.fi-active) > .fi-sidebar-item-btn:hover,
    .fi-main-sidebar .fi-sidebar-item:not(.fi-active) > .fi-sidebar-item-btn:focus,
    .dark .fi-main-sidebar .fi-sidebar-item:not(.fi-active) > .fi-sidebar-item-btn:hover,
    .dark .fi-main-sidebar .fi-sidebar-item:not(.fi-active) > .fi-sidebar-item-btn:focus {
        background-color: var(--custom-sidebar-hover-bg) !important;
        color: #ffffff !important;
    }

    .fi-main-sidebar .fi-sidebar-item:not(.fi-active) .fi-sidebar-item-label,
    .dark .fi-main-sidebar .fi-sidebar-item:not(.fi-active) .fi-sidebar-item-label {
        color: var(--custom-sidebar-text) !important;
    }

    .fi-main-sidebar .fi-sidebar-item:not(.fi-active) .fi-sidebar-item-icon,
    .fi-main-sidebar .fi-sidebar-item:not(.fi-active) .fi-icon,
    .fi-main-sidebar .fi-sidebar-item:not(.fi-active) svg,
    .dark .fi-main-sidebar .fi-sidebar-item:not(.fi-active) .fi-sidebar-item-icon,
    .dark .fi-main-sidebar .fi-sidebar-item:not(.fi-active) .fi-icon,
    .dark .fi-main-sidebar .fi-sidebar-item:not(.fi-active) svg {
        color: var(--custom-sidebar-text) !important;
    }

    /* Active Menu Item (White card style with blue text and icon) */
    .fi-main-sidebar .fi-sidebar-item.fi-active > .fi-sidebar-item-btn,
    .fi-main-sidebar .fi-sidebar-item-active > .fi-sidebar-item-btn,
    .dark .fi-main-sidebar .fi-sidebar-item.fi-active > .fi-sidebar-item-btn,
    .dark .fi-main-sidebar .fi-sidebar-item-active > .fi-sidebar-item-btn {
        background-color: var(--custom-sidebar-active-bg) !important;
        color: var(--custom-sidebar-active-text) !important;
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15) !important;
        border-radius: 0.5rem !important;
    }

    .fi-main-sidebar .fi-sidebar-item.fi-active .fi-sidebar-item-label,
    .dark .fi-main-sidebar .fi-sidebar-item.fi-active .fi-sidebar-item-label {
        color: var(--custom-sidebar-active-text) !important;
        font-weight: 700 !important;
    }

    .fi-main-sidebar .fi-sidebar-item.fi-active .fi-sidebar-item-icon,
    .fi-main-sidebar .fi-sidebar-item.fi-active .fi-icon,
    .fi-main-sidebar .fi-sidebar-item.fi-active svg,
    .dark .fi-main-sidebar .fi-sidebar-item.fi-active .fi-sidebar-item-icon,
    .dark .fi-main-sidebar .fi-sidebar-item.fi-active .fi-icon,
    .dark .fi-main-sidebar .fi-sidebar-item.fi-active svg {
        color: var(--custom-sidebar-active-text) !important;
    }

    /* Badges in Sidebar (Numbers like 1, 9, 35) */
    .fi-main-sidebar .fi-sidebar-item-badge-ctn .fi-badge,
    .fi-main-sidebar .fi-badge,
    .dark .fi-main-sidebar .fi-sidebar-item-badge-ctn .fi-badge,
    .dark .fi-main-sidebar .fi-badge {
        background-color: #ffffff !important;
        background: #ffffff !important;
        border-radius: 9999px !important;
        padding: 0.15rem 0.55rem !important;
        font-size: 0.78rem !important;
        font-weight: 800 !important;
        line-height: 1 !important;
        box-shadow: 0 1px 4px rgba(0, 0, 0, 0.25) !important;
        border: none !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
    }

    .fi-main-sidebar .fi-badge,
    .fi-main-sidebar .fi-badge span,
    .fi-main-sidebar .fi-badge-label,
    .fi-main-sidebar .fi-sidebar-item-badge-ctn .fi-badge,
    .fi-main-sidebar .fi-sidebar-item-badge-ctn .fi-badge span,
    .dark .fi-main-sidebar .fi-badge,
    .dark .fi-main-sidebar .fi-badge span,
    .dark .fi-main-sidebar .fi-badge-label,
    .dark .fi-main-sidebar .fi-sidebar-item-badge-ctn .fi-badge,
    .dark .fi-main-sidebar .fi-sidebar-item-badge-ctn .fi-badge span {
        color: var(--custom-sidebar-bg) !important;
        font-weight: 800 !important;
    }

    /* Badges when item is active */
    .fi-main-sidebar .fi-sidebar-item.fi-active .fi-badge,
    .dark .fi-main-sidebar .fi-sidebar-item.fi-active .fi-badge {
        background-color: var(--custom-sidebar-bg) !important;
        background: var(--custom-sidebar-bg) !important;
    }

    .fi-main-sidebar .fi-sidebar-item.fi-active .fi-badge,
    .fi-main-sidebar .fi-sidebar-item.fi-active .fi-badge span,
    .fi-main-sidebar .fi-sidebar-item.fi-active .fi-badge-label,
    .dark .fi-main-sidebar .fi-sidebar-item.fi-active .fi-badge,
    .dark .fi-main-sidebar .fi-sidebar-item.fi-active .fi-badge span,
    .dark .fi-main-sidebar .fi-sidebar-item.fi-active .fi-badge-label {
        color: #ffffff !important;
    }

    /* Grouped items tree borders / dots */
    .fi-main-sidebar .fi-sidebar-item-grouped-border-part,
    .fi-main-sidebar .fi-sidebar-item-grouped-border-part-not-first,
    .fi-main-sidebar .fi-sidebar-item-grouped-border-part-not-last {
        background-color: rgba(255, 255, 255, 0.3) !important;
    }

    .fi-main-sidebar .fi-sidebar-item.fi-active .fi-sidebar-item-grouped-border-part {
        background-color: var(--custom-sidebar-active-text) !important;
    }

    /* Clean Scrollbar inside Sidebar */
    .fi-main-sidebar .fi-sidebar-nav {
        padding-bottom: 2.5rem !important;
    }
    .fi-main-sidebar .fi-sidebar-nav::-webkit-scrollbar {
        width: 6px;
    }
    .fi-main-sidebar .fi-sidebar-nav::-webkit-scrollbar-track {
        background: transparent;
    }
    .fi-main-sidebar .fi-sidebar-nav::-webkit-scrollbar-thumb {
        background: rgba(255, 255, 255, 0.25);
        border-radius: 4px;
    }
    /* Responsive Toggle Buttons & Button Groups (Flex & Prevent Overflow) */
    .fi-fo-toggle-buttons.fi-btn-group,
    .fi-btn-group {
        display: flex !important;
        flex-wrap: wrap !important;
        width: 100% !important;
        max-width: 100% !important;
        box-sizing: border-box !important;
    }

    .fi-fo-toggle-buttons.fi-btn-group > .fi-btn,
    .fi-btn-group > .fi-btn {
        flex: 1 1 0% !important;
        min-width: 0 !important;
        max-width: 100% !important;
        white-space: normal !important;
        text-align: center !important;
        word-break: break-word !important;
        height: auto !important;
        padding-inline: 0.65rem !important;
        box-sizing: border-box !important;
    }

    .fi-fo-toggle-buttons-wrp {
        max-width: 100% !important;
        width: 100% !important;
        overflow: hidden !important;
    }

    @media (max-width: 640px) {
        .fi-fo-toggle-buttons.fi-btn-group {
            flex-direction: column !important;
        }
        .fi-fo-toggle-buttons.fi-btn-group > .fi-btn {
            border-radius: 0.5rem !important;
            margin-bottom: 0.25rem !important;
            width: 100% !important;
        }
    }

    /* Keep inline database notifications visible after Livewire polling morphs */
    .fi-no-database .fi-no-notification.fi-inline {
        visibility: visible !important;
    }

    /* Unified Page Header Layout: Utility actions (Back & Favorites) at top-end, page actions below starting from inline-start */
    .fi-page-header-main-ctn > .fi-header {
        display: grid !important;
        grid-template-columns: minmax(0, 1fr) auto !important;
        align-items: start !important;
        row-gap: 1rem !important;
        column-gap: 1rem !important;
    }

    .fi-page-header-main-ctn > .fi-header > div:first-child:not(.fi-header-actions-ctn) {
        grid-column: 1 !important;
        grid-row: 1 !important;
        width: auto !important;
        max-width: 100% !important;
        min-width: 0 !important;
    }

    .fi-page-header-main-ctn > .fi-header > .fi-header-actions-ctn {
        display: contents !important;
    }

    .fi-page-header-main-ctn > .fi-header > .fi-header-actions-ctn > .fi-header-utility-actions {
        grid-column: 2 !important;
        grid-row: 1 !important;
        justify-self: end !important;
        align-self: start !important;
        display: inline-flex !important;
        align-items: center !important;
        flex-wrap: nowrap !important;
        gap: 0.5rem !important;
        flex-shrink: 0 !important;
    }

    .fi-page-header-main-ctn > .fi-header > .fi-header-actions-ctn > .fi-ac {
        grid-column: 1 / -1 !important;
        grid-row: 2 !important;
        width: 100% !important;
        max-width: 100% !important;
        display: flex !important;
        flex-wrap: wrap !important;
        align-items: center !important;
        justify-content: flex-start !important;
        gap: 0.625rem !important;
    }

    @media (max-width: 639px) {
        .fi-page-header-main-ctn > .fi-header {
            grid-template-columns: minmax(0, 1fr) !important;
            row-gap: 0.75rem !important;
        }

        .fi-page-header-main-ctn > .fi-header > .fi-header-actions-ctn > .fi-header-utility-actions {
            grid-column: 1 !important;
            grid-row: 1 !important;
            justify-self: end !important;
        }

        .fi-page-header-main-ctn > .fi-header > div:first-child:not(.fi-header-actions-ctn) {
            grid-column: 1 !important;
            grid-row: 2 !important;
        }

        .fi-page-header-main-ctn > .fi-header > .fi-header-actions-ctn > .fi-ac {
            grid-column: 1 !important;
            grid-row: 3 !important;
        }
    }
</style>

<script>
    // Completely hide navigation groups that have no authorized items (Permissions Security)
    function hideEmptySidebarGroups() {
        document.querySelectorAll('.fi-sidebar-group').forEach(group => {
            const items = group.querySelectorAll('.fi-sidebar-item');
            if (!items || items.length === 0) {
                group.style.display = 'none';
                group.setAttribute('aria-hidden', 'true');
            } else if (group.getAttribute('aria-hidden') === 'true') {
                group.style.display = '';
                group.removeAttribute('aria-hidden');
            }
        });
    }

    // Disable native browser validation tooltips (e.g. English "Please fill out this field")
    // so Laravel & Livewire can render full Arabic inline error messages.
    function disableBrowserValidation() {
        document.querySelectorAll('form:not([novalidate])').forEach(form => {
            form.setAttribute('novalidate', '');
        });
    }

    // Fix RTL topbar user menu dropdown placement so it opens inward instead of clipping off the left edge
    function getRtlUserMenuPanel(menu) {
        if (!menu) {
            return null;
        }

        return menu.querySelector('.fi-dropdown-panel') || menu._x_refs?.panel || null;
    }

    function clampRtlUserMenuPanel(panel) {
        if (!panel || document.documentElement.dir !== 'rtl') {
            return;
        }

        const rect = panel.getBoundingClientRect();
        if (rect.width <= 0 || rect.left >= 12) {
            return;
        }

        const currentLeft = parseFloat(panel.style.left) || 0;
        panel.style.setProperty('left', `${Math.ceil(currentLeft + (12 - rect.left))}px`, 'important');
        panel.style.setProperty('right', 'auto', 'important');
    }

    function observeRtlUserMenuPanel(panel) {
        if (!panel || panel.dataset.rtlClampObserved === '1') {
            return;
        }

        panel.dataset.rtlClampObserved = '1';
        const styleObserver = new MutationObserver(() => clampRtlUserMenuPanel(panel));
        styleObserver.observe(panel, { attributes: true, attributeFilter: ['style', 'class'] });
    }

    function fixRtlUserMenuDropdown() {
        if (document.documentElement.dir !== 'rtl') {
            return;
        }

        document.querySelectorAll('.fi-user-menu').forEach(menu => {
            const panel = getRtlUserMenuPanel(menu);
            if (!panel) {
                return;
            }

            for (const attr of Array.from(panel.attributes)) {
                if (attr.name.startsWith('x-float') && attr.name.includes('.placement.bottom-end')) {
                    let newName = attr.name.replace('.placement.bottom-end', '.placement.bottom-start');
                    if (!newName.includes('.shift')) {
                        newName = newName.replace('.teleport', '.shift.teleport');
                    }
                    const value = attr.value;
                    panel.removeAttribute(attr.name);
                    panel.setAttribute(newName, value);
                }
            }

            observeRtlUserMenuPanel(panel);
            clampRtlUserMenuPanel(panel);
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        fixRtlUserMenuDropdown();
        disableBrowserValidation();
        hideEmptySidebarGroups();
    });
    document.addEventListener('livewire:navigated', () => {
        fixRtlUserMenuDropdown();
        disableBrowserValidation();
        hideEmptySidebarGroups();
    });
    document.addEventListener('livewire:init', () => {
        fixRtlUserMenuDropdown();
        disableBrowserValidation();
        hideEmptySidebarGroups();
    });
    document.addEventListener('alpine:init', () => {
        fixRtlUserMenuDropdown();
    });
    document.addEventListener('pointerdown', (event) => {
        const menu = event.target?.closest?.('.fi-user-menu');
        if (!menu) {
            return;
        }
        fixRtlUserMenuDropdown();
        const panel = getRtlUserMenuPanel(menu);
        if (panel) {
            observeRtlUserMenuPanel(panel);
            requestAnimationFrame(() => clampRtlUserMenuPanel(panel));
            setTimeout(() => clampRtlUserMenuPanel(panel), 50);
        }
    }, true);

    // Watch for dynamically opened modals, wire:navigate body swaps, and Livewire components
    const formObserver = new MutationObserver(() => {
        fixRtlUserMenuDropdown();
        disableBrowserValidation();
        hideEmptySidebarGroups();
    });

    if (document.documentElement) {
        formObserver.observe(document.documentElement, { childList: true, subtree: true });
    }
</script>
