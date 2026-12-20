{{-- 
    دليل قسم المحاسبة والمالية ومسيرات التحصيل والرواتب
    Finance & Accounting Management - Collection and Payroll Runs Guide
    Design System: CarNet Interactive Design (Tajawal, Glassmorphism, Dual Themes)
--}}

<style>
    @import url('https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700;800;900&display=swap');

    .carnet-wrapper {
        font-family: 'Tajawal', sans-serif !important;
        color: #1e293b;
        direction: rtl;
        text-align: right;
    }
    .dark .carnet-wrapper {
        color: #f1f5f9;
    }

    /* Hero Box for Finance Hub */
    .carnet-hub-hero-box {
        background: linear-gradient(135deg, #044e39 0%, #065f46 40%, #047857 80%, #059669 100%);
        border-radius: 22px;
        padding: 34px 34px 28px 34px;
        color: #ffffff;
        margin-bottom: 28px;
        box-shadow: 0 14px 34px -8px rgba(4, 120, 87, 0.32), inset 0 1px 0 rgba(255, 255, 255, 0.15);
        position: relative;
        overflow: hidden;
        border: 1px solid rgba(255, 255, 255, 0.12);
    }
    .carnet-hub-hero-box::before {
        content: '';
        position: absolute;
        top: -60px;
        left: -40px;
        width: 240px;
        height: 240px;
        background: radial-gradient(circle, rgba(255, 255, 255, 0.18) 0%, transparent 70%);
        border-radius: 50%;
        pointer-events: none;
    }
    .carnet-hub-hero-box::after {
        content: '';
        position: absolute;
        bottom: -70px;
        right: 15%;
        width: 220px;
        height: 220px;
        background: radial-gradient(circle, rgba(16, 185, 129, 0.25) 0%, transparent 70%);
        border-radius: 50%;
        pointer-events: none;
    }
    .carnet-hub-hero-content {
        position: relative;
        z-index: 2;
    }
    .carnet-hub-badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: rgba(255, 255, 255, 0.15);
        backdrop-filter: blur(8px);
        padding: 6px 14px;
        border-radius: 50px;
        font-size: 13px;
        font-weight: 800;
        letter-spacing: 0.3px;
        margin-bottom: 12px;
        border: 1px solid rgba(255, 255, 255, 0.25);
        color: #ffffff;
    }
    .carnet-hub-hero-box h2 {
        font-size: 26px;
        font-weight: 900;
        margin: 0 0 10px 0;
        line-height: 1.3;
        color: #ffffff;
        letter-spacing: -0.01em;
    }
    .carnet-hub-hero-box p {
        font-size: 14.5px;
        line-height: 1.75;
        margin: 0 0 18px 0;
        max-width: 900px;
        color: rgba(255, 255, 255, 0.92);
        font-weight: 500;
    }
    .carnet-hub-hero-chips {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
        padding-top: 14px;
        border-top: 1px solid rgba(255, 255, 255, 0.15);
    }
    .carnet-hub-hero-chip {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-size: 12.5px;
        font-weight: 700;
        background: rgba(0, 0, 0, 0.16);
        color: #ffffff;
        padding: 5px 12px;
        border-radius: 8px;
        border: 1px solid rgba(255, 255, 255, 0.18);
    }

    /* Sub-Header Navigation Bar */
    .carnet-sub-header-bar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        margin-bottom: 24px;
        padding: 14px 20px;
        background: #ffffff;
        border-radius: 16px;
        border: 1px solid #e2e8f0;
        box-shadow: 0 2px 8px rgba(0,0,0,0.04);
        flex-wrap: wrap;
    }
    .dark .carnet-sub-header-bar {
        background: #1e293b;
        border-color: #334155;
    }
    .carnet-sub-back-btn {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        background: #f1f5f9;
        color: #047857;
        font-weight: 700;
        font-size: 13.5px;
        padding: 8px 16px;
        border-radius: 10px;
        border: 1px solid #cbd5e1;
        cursor: pointer;
        transition: all 0.2s ease;
        text-decoration: none;
    }
    .carnet-sub-back-btn:hover {
        background: #047857;
        color: #ffffff;
        border-color: #047857;
        transform: translateX(3px);
    }
    .dark .carnet-sub-back-btn {
        background: #334155;
        color: #34d399;
        border-color: #475569;
    }
    .dark .carnet-sub-back-btn:hover {
        background: #047857;
        color: #ffffff;
    }
    .carnet-sub-nav-tabs {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }
    .carnet-sub-tab-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 7px 14px;
        border-radius: 8px;
        font-size: 13px;
        font-weight: 700;
        text-decoration: none;
        border: 1px solid #e2e8f0;
        background: #ffffff;
        color: #475569;
        cursor: pointer;
        transition: all 0.2s ease;
    }
    .dark .carnet-sub-tab-pill {
        background: #0f172a;
        border-color: #334155;
        color: #94a3b8;
    }
    .carnet-sub-tab-pill.active {
        background: #047857;
        color: #ffffff;
        border-color: #047857;
        box-shadow: 0 4px 10px rgba(4, 120, 87, 0.25);
    }
    .carnet-sub-tab-pill:hover:not(.active) {
        background: #f8fafc;
        border-color: #cbd5e1;
    }

    /* Top Bar for Subpages */
    .carnet-top-bar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        margin-bottom: 22px;
        flex-wrap: wrap;
    }
    .carnet-title-box {
        display: flex;
        align-items: center;
        gap: 14px;
    }
    .carnet-logo-icon {
        width: 46px;
        height: 46px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        color: #ffffff;
        box-shadow: 0 4px 12px rgba(0,0,0,0.12);
    }
    .carnet-logo-icon svg {
        width: 26px;
        height: 26px;
    }
    .carnet-title-text h1 {
        font-size: 22px;
        font-weight: 900;
        margin: 0;
        line-height: 1.25;
        color: #0f172a;
    }
    .dark .carnet-title-text h1 {
        color: #f8fafc;
    }
    .carnet-title-text p {
        font-size: 13.5px;
        color: #64748b;
        margin: 4px 0 0 0;
        font-weight: 500;
    }
    .dark .carnet-title-text p {
        color: #94a3b8;
    }

    .carnet-actions-box {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }
    .carnet-search-input {
        padding: 9px 14px;
        border-radius: 10px;
        border: 1px solid #cbd5e1;
        font-size: 13.5px;
        width: 240px;
        background: #ffffff;
        color: #0f172a;
        font-family: inherit;
        outline: none;
        transition: all 0.2s ease;
    }
    .carnet-search-input:focus {
        border-color: #047857;
        box-shadow: 0 0 0 3px rgba(4, 120, 87, 0.15);
    }
    .dark .carnet-search-input {
        background: #1e293b;
        border-color: #475569;
        color: #f8fafc;
    }
    .carnet-btn-action {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 9px 14px;
        border-radius: 10px;
        font-size: 13px;
        font-weight: 700;
        border: 1px solid #cbd5e1;
        background: #ffffff;
        color: #334155;
        cursor: pointer;
        transition: all 0.2s ease;
        text-decoration: none;
    }
    .carnet-btn-action:hover {
        background: #f1f5f9;
        border-color: #94a3b8;
    }
    .dark .carnet-btn-action {
        background: #1e293b;
        border-color: #475569;
        color: #e2e8f0;
    }
    .dark .carnet-btn-action:hover {
        background: #334155;
    }

    /* Secondary Nav Tabs */
    .carnet-secondary-tabs {
        display: flex;
        align-items: center;
        gap: 8px;
        padding: 6px;
        background: #f1f5f9;
        border-radius: 12px;
        margin-bottom: 24px;
        overflow-x: auto;
    }
    .dark .carnet-secondary-tabs {
        background: #1e293b;
    }
    .carnet-tab-link {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 8px 14px;
        border-radius: 8px;
        font-size: 13px;
        font-weight: 700;
        color: #475569;
        text-decoration: none;
        white-space: nowrap;
        transition: all 0.2s ease;
    }
    .dark .carnet-tab-link {
        color: #94a3b8;
    }
    .carnet-tab-link:hover {
        background: #ffffff;
        color: #047857;
        box-shadow: 0 2px 6px rgba(0,0,0,0.06);
    }
    .dark .carnet-tab-link:hover {
        background: #0f172a;
        color: #34d399;
    }

    /* Two-Column Grid: Content Flow + Index */
    .carnet-content-grid {
        display: grid;
        grid-template-columns: 280px 1fr;
        gap: 24px;
        align-items: start;
    }
    @media (max-width: 1024px) {
        .carnet-content-grid {
            grid-template-columns: 1fr;
        }
    }

    /* Sticky Index Card */
    .carnet-index-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 18px;
        border: 1px solid #e2e8f0;
        box-shadow: 0 2px 8px rgba(0,0,0,0.04);
        position: sticky;
        top: 20px;
    }
    .dark .carnet-index-card {
        background: #1e293b;
        border-color: #334155;
    }
    .carnet-index-heading {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 14px;
        font-weight: 800;
        margin-bottom: 12px;
        padding-bottom: 10px;
        border-bottom: 1px solid #e2e8f0;
        color: #0f172a;
    }
    .dark .carnet-index-heading {
        color: #f8fafc;
        border-color: #334155;
    }
    .carnet-index-list {
        list-style: none;
        padding: 0;
        margin: 0;
        display: flex;
        flex-direction: column;
        gap: 4px;
    }
    .carnet-index-item a {
        display: flex;
        align-items: center;
        gap: 8px;
        padding: 8px 10px;
        border-radius: 8px;
        font-size: 13px;
        font-weight: 600;
        color: #475569;
        text-decoration: none;
        transition: all 0.15s ease;
    }
    .dark .carnet-index-item a {
        color: #94a3b8;
    }
    .carnet-index-item a:hover {
        background: #f1f5f9;
        color: #047857;
        transform: translateX(-3px);
    }
    .dark .carnet-index-item a:hover {
        background: #0f172a;
        color: #34d399;
    }

    /* Main Flow Cards */
    .carnet-main-flow {
        display: flex;
        flex-direction: column;
        gap: 24px;
    }
    .carnet-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 24px;
        border: 1px solid #e2e8f0;
        box-shadow: 0 2px 10px rgba(0,0,0,0.03);
    }
    .dark .carnet-card {
        background: #1e293b;
        border-color: #334155;
    }
    .carnet-card-title-group {
        display: flex;
        align-items: center;
        gap: 10px;
        margin-bottom: 16px;
        padding-bottom: 12px;
        border-bottom: 1px solid #f1f5f9;
    }
    .dark .carnet-card-title-group {
        border-color: #334155;
    }
    .carnet-card-icon-badge {
        width: 32px;
        height: 32px;
        border-radius: 8px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 16px;
    }
    .carnet-card-title {
        font-size: 17px;
        font-weight: 800;
        margin: 0;
        color: #0f172a;
    }
    .dark .carnet-card-title {
        color: #f8fafc;
    }
    .carnet-card-text {
        font-size: 14px;
        line-height: 1.8;
        color: #334155;
        margin: 0;
    }
    .dark .carnet-card-text {
        color: #cbd5e1;
    }

    /* Video Player Elements */
    .carnet-video-head {
        display: flex;
        align-items: center;
        gap: 10px;
        margin-bottom: 8px;
    }
    .carnet-play-badge {
        width: 28px;
        height: 28px;
        border-radius: 50%;
        background: linear-gradient(135deg, #059669 0%, #047857 100%);
        color: #ffffff;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 12px;
        box-shadow: 0 4px 10px rgba(5, 150, 105, 0.3);
    }
    .carnet-video-head h2 {
        font-size: 18px;
        font-weight: 800;
        margin: 0;
        color: #0f172a;
    }
    .dark .carnet-video-head h2 {
        color: #f8fafc;
    }
    .carnet-video-subtitle {
        font-size: 13.5px;
        color: #64748b;
        margin: 0 0 16px 0;
    }
    .dark .carnet-video-subtitle {
        color: #94a3b8;
    }
    .carnet-video-box {
        background: #000000;
        border-radius: 14px;
        overflow: hidden;
        box-shadow: 0 10px 30px rgba(0,0,0,0.18);
        border: 1px solid #334155;
    }
    .carnet-video-element {
        width: 100%;
        max-height: 480px;
        display: block;
        background: #000000;
        outline: none;
    }
    .carnet-video-caption {
        padding: 10px 16px;
        background: #0f172a;
        color: #94a3b8;
        font-size: 12px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        border-top: 1px solid #1e293b;
    }
    .carnet-video-caption code {
        color: #34d399;
        font-size: 11px;
    }

    /* Field Breakdown Grid */
    .carnet-field-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
        gap: 16px;
    }
    .carnet-field-card {
        background: #f8fafc;
        border-radius: 12px;
        padding: 16px;
        border: 1px solid #e2e8f0;
        transition: all 0.2s ease;
    }
    .carnet-field-card:hover {
        background: #ffffff;
        border-color: #047857;
        box-shadow: 0 4px 14px rgba(4, 120, 87, 0.08);
        transform: translateY(-2px);
    }
    .dark .carnet-field-card {
        background: #0f172a;
        border-color: #334155;
    }
    .dark .carnet-field-card:hover {
        background: #1e293b;
        border-color: #059669;
    }
    .carnet-field-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        margin-bottom: 8px;
    }
    .carnet-field-code {
        font-size: 14px;
        font-weight: 800;
        color: #0f172a;
    }
    .dark .carnet-field-code {
        color: #f8fafc;
    }
    .carnet-field-badge {
        font-size: 11px;
        font-weight: 700;
        padding: 2px 8px;
        border-radius: 6px;
    }
    .badge-req {
        background: #fee2e2;
        color: #991b1b;
    }
    .badge-opt {
        background: #f1f5f9;
        color: #475569;
    }
    .badge-calc {
        background: #dbeafe;
        color: #1e40af;
    }
    .badge-sync {
        background: #ede9fe;
        color: #6b21a8;
    }
    .badge-doc {
        background: #fef3c7;
        color: #92400e;
    }
    .badge-integ {
        background: #d1fae5;
        color: #065f46;
    }
    .carnet-field-body p {
        font-size: 13px;
        line-height: 1.65;
        color: #475569;
        margin: 0;
    }
    .dark .carnet-field-body p {
        color: #cbd5e1;
    }

    /* Workflow Cards */
    .carnet-workflow-box {
        display: flex;
        flex-direction: column;
        gap: 12px;
    }
    .carnet-step-card {
        display: flex;
        align-items: flex-start;
        gap: 14px;
        padding: 14px;
        background: #f8fafc;
        border-radius: 12px;
        border: 1px solid #e2e8f0;
    }
    .dark .carnet-step-card {
        background: #0f172a;
        border-color: #334155;
    }
    .carnet-step-number {
        width: 32px;
        height: 32px;
        border-radius: 8px;
        background: #047857;
        color: #ffffff;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 14px;
        font-weight: 800;
        flex-shrink: 0;
    }
    .carnet-step-content h3 {
        font-size: 14.5px;
        font-weight: 800;
        margin: 0 0 4px 0;
        color: #0f172a;
    }
    .dark .carnet-step-content h3 {
        color: #f8fafc;
    }
    .carnet-step-content p {
        font-size: 13px;
        line-height: 1.6;
        color: #475569;
        margin: 0;
    }
    .dark .carnet-step-content p {
        color: #cbd5e1;
    }

    /* Tips & Rules */
    .carnet-tips-box {
        display: flex;
        flex-direction: column;
        gap: 10px;
    }
    .carnet-tip-item {
        display: flex;
        align-items: flex-start;
        gap: 12px;
        padding: 12px 14px;
        background: #ecfdf5;
        border-radius: 10px;
        border-right: 4px solid #059669;
        font-size: 13.5px;
        line-height: 1.6;
        color: #064e3b;
    }
    .dark .carnet-tip-item {
        background: rgba(5, 150, 105, 0.12);
        color: #a7f3d0;
        border-color: #34d399;
    }

    /* FAQ Accordion */
    .carnet-faq-accordion {
        display: flex;
        flex-direction: column;
        gap: 8px;
    }
    .carnet-faq-item {
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        overflow: hidden;
        background: #ffffff;
    }
    .dark .carnet-faq-item {
        background: #0f172a;
        border-color: #334155;
    }
    .carnet-faq-summary {
        padding: 12px 16px;
        font-size: 14px;
        font-weight: 700;
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: space-between;
        color: #0f172a;
        user-select: none;
    }
    .dark .carnet-faq-summary {
        color: #f8fafc;
    }
    .carnet-faq-body {
        padding: 12px 16px;
        font-size: 13.5px;
        line-height: 1.7;
        color: #475569;
        border-top: 1px solid #f1f5f9;
        background: #f8fafc;
    }
    .dark .carnet-faq-body {
        color: #cbd5e1;
        border-color: #334155;
        background: #1e293b;
    }

    /* Grand Cards Grid (Hub) - Modern Dynamic Responsive Grid */
    .carnet-grand-grid {
        display: grid;
        grid-template-columns: repeat(6, 1fr);
        gap: 24px;
        margin-bottom: 24px;
    }
    
    /* Top 2 Major Pillars (span 3 = 50% each on desktop) */
    .carnet-grand-card.col-span-3 {
        grid-column: span 3;
    }
    
    /* Bottom 3 Modules (span 2 = 33.33% each on desktop) */
    .carnet-grand-card.col-span-2 {
        grid-column: span 2;
    }

    @media (max-width: 1200px) {
        .carnet-grand-grid {
            grid-template-columns: repeat(2, 1fr);
            gap: 20px;
        }
        .carnet-grand-card.col-span-3,
        .carnet-grand-card.col-span-2 {
            grid-column: span 1;
        }
        .carnet-grand-card.last-module {
            grid-column: span 2;
        }
    }

    @media (max-width: 768px) {
        .carnet-grand-grid {
            grid-template-columns: 1fr;
            gap: 16px;
        }
        .carnet-grand-card.col-span-3,
        .carnet-grand-card.col-span-2,
        .carnet-grand-card.last-module {
            grid-column: span 1;
        }
    }

    .carnet-grand-card {
        background: #ffffff;
        border-radius: 20px;
        padding: 26px 26px 22px 26px;
        border: 1px solid #e2e8f0;
        box-shadow: 0 4px 18px rgba(0, 0, 0, 0.03);
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        transition: all 0.28s cubic-bezier(0.16, 1, 0.3, 1);
        position: relative;
        overflow: hidden;
    }
    .carnet-grand-card::before {
        content: '';
        position: absolute;
        top: 0;
        right: 0;
        left: 0;
        height: 4px;
        background: var(--card-accent, #059669);
        border-radius: 20px 20px 0 0;
    }
    .carnet-grand-card:hover {
        transform: translateY(-4px);
        box-shadow: 0 16px 36px -6px rgba(0, 0, 0, 0.09);
        border-color: var(--card-border-hover, #059669);
    }
    .dark .carnet-grand-card {
        background: #1e293b;
        border-color: #334155;
    }
    .dark .carnet-grand-card:hover {
        box-shadow: 0 16px 36px -6px rgba(0, 0, 0, 0.35);
        border-color: var(--card-border-hover, #059669);
    }

    .carnet-card-top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 16px;
    }
    .carnet-card-icon-wrap {
        width: 50px;
        height: 50px;
        border-radius: 14px;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        box-shadow: 0 4px 10px rgba(0, 0, 0, 0.04);
        transition: transform 0.25s ease;
    }
    .carnet-grand-card:hover .carnet-card-icon-wrap {
        transform: scale(1.06);
    }
    .carnet-card-icon-wrap svg {
        width: 26px !important;
        height: 26px !important;
        min-width: 26px !important;
        min-height: 26px !important;
        max-width: 26px !important;
        max-height: 26px !important;
    }

    .bg-icon-emerald {
        background: rgba(5, 150, 105, 0.12);
        color: #059669;
        border: 1px solid rgba(5, 150, 105, 0.22);
    }
    .bg-icon-sky {
        background: rgba(2, 132, 199, 0.12);
        color: #0284c7;
        border: 1px solid rgba(2, 132, 199, 0.22);
    }
    .bg-icon-amber {
        background: rgba(217, 119, 6, 0.12);
        color: #d97706;
        border: 1px solid rgba(217, 119, 6, 0.22);
    }
    .bg-icon-purple {
        background: rgba(124, 58, 237, 0.12);
        color: #7c3aed;
        border: 1px solid rgba(124, 58, 237, 0.22);
    }
    .bg-icon-indigo {
        background: rgba(79, 70, 229, 0.12);
        color: #4f46e5;
        border: 1px solid rgba(79, 70, 229, 0.22);
    }

    .carnet-card-badges {
        display: flex;
        align-items: center;
        gap: 6px;
        flex-wrap: wrap;
    }
    .carnet-card-badge-pill {
        font-size: 11.5px;
        font-weight: 700;
        padding: 4px 10px;
        border-radius: 20px;
        display: inline-flex;
        align-items: center;
        gap: 4px;
        letter-spacing: 0.2px;
    }
    .pill-video {
        background: #fef2f2;
        color: #dc2626;
        border: 1px solid #fee2e2;
    }
    .dark .pill-video {
        background: rgba(220, 38, 38, 0.15);
        color: #f87171;
        border-color: rgba(220, 38, 38, 0.3);
    }
    .pill-success {
        background: #ecfdf5;
        color: #047857;
        border: 1px solid #a7f3d0;
    }
    .dark .pill-success {
        background: rgba(5, 150, 105, 0.15);
        color: #34d399;
        border-color: rgba(5, 150, 105, 0.3);
    }
    .pill-info {
        background: #f0f9ff;
        color: #0284c7;
        border: 1px solid #bae6fd;
    }
    .dark .pill-info {
        background: rgba(2, 132, 199, 0.15);
        color: #38bdf8;
        border-color: rgba(2, 132, 199, 0.3);
    }
    .pill-warning {
        background: #fffbeb;
        color: #b45309;
        border: 1px solid #fde68a;
    }
    .dark .pill-warning {
        background: rgba(217, 119, 6, 0.15);
        color: #fbbf24;
        border-color: rgba(217, 119, 6, 0.3);
    }
    .pill-purple {
        background: #faf5ff;
        color: #7c3aed;
        border: 1px solid #e9d5ff;
    }
    .dark .pill-purple {
        background: rgba(124, 58, 237, 0.15);
        color: #c084fc;
        border-color: rgba(124, 58, 237, 0.3);
    }
    .pill-indigo {
        background: #eef2ff;
        color: #4338ca;
        border: 1px solid #c7d2fe;
    }
    .dark .pill-indigo {
        background: rgba(79, 70, 229, 0.15);
        color: #818cf8;
        border-color: rgba(79, 70, 229, 0.3);
    }

    .carnet-card-middle {
        margin-bottom: 16px;
    }
    .carnet-card-middle h3 {
        font-size: 19px;
        font-weight: 800;
        margin: 0 0 3px 0;
        color: #0f172a;
        line-height: 1.35;
        transition: color 0.2s ease;
    }
    .dark .carnet-card-middle h3 {
        color: #f8fafc;
    }
    .carnet-card-en-title {
        font-size: 11px;
        font-weight: 800;
        color: #94a3b8;
        letter-spacing: 0.8px;
        text-transform: uppercase;
        display: block;
        margin-bottom: 10px;
    }
    .dark .carnet-card-en-title {
        color: #64748b;
    }
    .carnet-card-desc {
        font-size: 13.5px;
        line-height: 1.65;
        color: #475569;
        margin: 0 0 14px 0;
        font-weight: 400;
    }
    .dark .carnet-card-desc {
        color: #cbd5e1;
    }

    .carnet-card-features {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        margin-top: 10px;
    }
    .carnet-feat-chip {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 11.5px;
        font-weight: 700;
        padding: 4px 9px;
        border-radius: 8px;
        background: #f8fafc;
        color: #475569;
        border: 1px solid #e2e8f0;
    }
    .carnet-feat-chip svg {
        width: 12px !important;
        height: 12px !important;
        min-width: 12px !important;
        min-height: 12px !important;
        max-width: 12px !important;
        max-height: 12px !important;
        color: #059669;
    }
    .dark .carnet-feat-chip {
        background: #0f172a;
        color: #94a3b8;
        border-color: #334155;
    }

    .carnet-card-actions {
        display: flex;
        align-items: center;
        gap: 10px;
        margin-top: auto;
        padding-top: 16px;
        border-top: 1px dashed #e2e8f0;
    }
    .dark .carnet-card-actions {
        border-top-color: #334155;
    }

    .carnet-btn-open-guide {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        padding: 10px 14px;
        color: #ffffff;
        font-size: 12.5px;
        font-weight: 800;
        border-radius: 12px;
        border: none;
        cursor: pointer;
        transition: all 0.25s cubic-bezier(0.16, 1, 0.3, 1);
        text-decoration: none;
        flex: 1.35;
        white-space: nowrap;
    }
    .carnet-btn-open-guide:hover {
        transform: translateY(-2px);
        filter: brightness(1.08);
    }

    .btn-gradient-emerald {
        background: linear-gradient(135deg, #059669 0%, #047857 100%);
        box-shadow: 0 4px 12px rgba(5, 150, 105, 0.25);
    }
    .btn-gradient-sky {
        background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%);
        box-shadow: 0 4px 12px rgba(2, 132, 199, 0.25);
    }
    .btn-gradient-amber {
        background: linear-gradient(135deg, #d97706 0%, #b45309 100%);
        box-shadow: 0 4px 12px rgba(217, 119, 6, 0.25);
    }
    .btn-gradient-purple {
        background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%);
        box-shadow: 0 4px 12px rgba(124, 58, 237, 0.25);
    }
    .btn-gradient-indigo {
        background: linear-gradient(135deg, #4f46e5 0%, #4338ca 100%);
        box-shadow: 0 4px 12px rgba(79, 70, 229, 0.25);
    }

    .carnet-btn-screen-direct {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        padding: 10px 12px;
        background: #f8fafc;
        color: #334155;
        font-size: 12px;
        font-weight: 700;
        border-radius: 12px;
        text-decoration: none;
        transition: all 0.2s ease;
        border: 1px solid #e2e8f0;
        flex: 1;
        white-space: nowrap;
    }
    .carnet-btn-screen-direct:hover {
        background: #f1f5f9;
        border-color: #cbd5e1;
        color: #0f172a;
        transform: translateY(-2px);
    }
    .dark .carnet-btn-screen-direct {
        background: #0f172a;
        color: #e2e8f0;
        border-color: #334155;
    }
    .dark .carnet-btn-screen-direct:hover {
        background: #1e293b;
        border-color: #475569;
        color: #ffffff;
    }
</style>

<div class="carnet-wrapper">
    @include('filament.pages.documentation.permissions.section-link', ['group' => 'finance', 'sub' => $activeSub ?? null])

    @if(empty($activeSub) || !in_array($activeSub, ['payroll', 'payroll-records', 'collection-payroll', 'treasury', 'treasury-transactions', 'installments', 'installment-payments', 'rewards', 'asset-funds', 'asset_funds', 'asset-fund-vouchers', 'asset-fund-statement']))
        <!-- ==========================================================================
             الواجهة الرئيسية لقسم المحاسبة والمالية 
             ========================================================================== -->

        <!-- ترويسة رئيسية للقسم -->
        <div class="carnet-hub-hero-box">
            <div class="carnet-hub-hero-content">
                <span class="carnet-hub-badge">💰 {{ __('documentation.finance_guide.tag') }}</span>
                <h2>{{ __('documentation.finance_guide.hub_heading') }}</h2>
                <p>{{ __('documentation.finance_guide.hub_note') }}</p>
                <div class="carnet-hub-hero-chips">
                    <span class="carnet-hub-hero-chip">🎬 5 شروحات فيديو تفاعلية</span>
                    <span class="carnet-hub-hero-chip">⚡ ربط مباشر مع شاشات النظام</span>
                    <span class="carnet-hub-hero-chip">🛡️ متوافق مع نظام حماية الأجور (WPS)</span>
                    <span class="carnet-hub-hero-chip">🏦 قيود وسندات فورية</span>
                </div>
            </div>
        </div>

        <!-- شبكة البطاقات الكبرى لإدارة المحاسبة والعمليات المالية -->
        <div class="carnet-grand-grid">

            <!-- 1. مسيرات التحصيل والرواتب (Collection & Payroll Runs) - Major Pillar (Span 3) -->
            <div class="carnet-grand-card col-span-3 carnet-card-payroll" style="--card-accent: linear-gradient(90deg, #059669, #10b981); --card-border-hover: #10b981;">
                <div class="carnet-card-top">
                    <div class="carnet-card-icon-wrap bg-icon-emerald">
                        <svg fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0 1 15.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 0 1 3 6H2.25m0 0a60.07 60.07 0 0 1 15.797-2.101c.727-.198 1.453.342 1.453 1.096V6m-18 0v12m18-12v12m0 0a60.07 60.07 0 0 0-15.797 2.101c-.727.198-1.453-.342-1.453-1.096V18.75m18 0V6.75M6 12h12" />
                        </svg>
                    </div>
                    <div class="carnet-card-badges">
                        <span class="carnet-card-badge-pill pill-video">🎬 فيديو مسجل</span>
                        <span class="carnet-card-badge-pill pill-success">الرواتب والتحصيل</span>
                    </div>
                </div>

                <div class="carnet-card-middle">
                    <h3>{{ __('documentation.finance_guide.card_payroll_title') }}</h3>
                    <p class="carnet-card-desc">
                        {{ __('documentation.finance_guide.card_payroll_desc') }}
                    </p>
                    <div class="carnet-card-features">
                        <span class="carnet-feat-chip">
                            <svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                            مسيرات الرواتب الشهرية
                        </span>
                        <span class="carnet-feat-chip">
                            <svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                            نظام حماية الأجور
                        </span>
                        <span class="carnet-feat-chip">
                            <svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                            استقطاع السلف والغياب
                        </span>
                    </div>
                </div>

                <div class="carnet-card-actions">
                    <button type="button" wire:click="setSub('payroll')" class="carnet-btn-open-guide btn-gradient-emerald">
                        <span>عرض الشرح والدليل</span>
                        <span>➔</span>
                    </button>
                    <a href="/payroll-records" class="carnet-btn-screen-direct">
                        <span>الانتقال للشاشة</span>
                        <span>⇦</span>
                    </a>
                </div>
            </div>

            <!-- 2. الخزنة وحركة الصندوق (Treasury) - Major Pillar (Span 3) -->
            <div class="carnet-grand-card col-span-3 carnet-card-treasury" style="--card-accent: linear-gradient(90deg, #0284c7, #38bdf8); --card-border-hover: #38bdf8;">
                <div class="carnet-card-top">
                    <div class="carnet-card-icon-wrap bg-icon-sky">
                        <svg fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 21v-8.25M15.75 21v-8.25M8.25 21v-8.25M3 9l9-6 9 6m-1.5 12V10.333A48.357 48.357 0 0 0 12 9.75c-2.551 0-5.056.2-7.5.583V21" />
                        </svg>
                    </div>
                    <div class="carnet-card-badges">
                        <span class="carnet-card-badge-pill pill-video">🎬 فيديو مسجل</span>
                        <span class="carnet-card-badge-pill pill-info">السيولة النقدية</span>
                    </div>
                </div>

                <div class="carnet-card-middle">
                    <h3>{{ __('documentation.finance_guide.card_treasury_title') }}</h3>
                    <p class="carnet-card-desc">
                        {{ __('documentation.finance_guide.card_treasury_desc') }}
                    </p>
                    <div class="carnet-card-features">
                        <span class="carnet-feat-chip">
                            <svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                            سندات القبض والصرف
                        </span>
                        <span class="carnet-feat-chip">
                            <svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                            أرصدة الخزن النقدية
                        </span>
                        <span class="carnet-feat-chip">
                            <svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                            الإيداعات والتحويلات
                        </span>
                    </div>
                </div>

                <div class="carnet-card-actions">
                    <button type="button" wire:click="setSub('treasury')" class="carnet-btn-open-guide btn-gradient-sky">
                        <span>عرض الشرح والدليل</span>
                        <span>➔</span>
                    </button>
                    <a href="/treasury-transactions" class="carnet-btn-screen-direct">
                        <span>الانتقال للشاشة</span>
                        <span>⇦</span>
                    </a>
                </div>
            </div>

            <!-- 3. الأقساط والسلف (Installments & Advances) - Supporting Module (Span 2) -->
            <div class="carnet-grand-card col-span-2 carnet-card-installments" style="--card-accent: linear-gradient(90deg, #d97706, #fbbf24); --card-border-hover: #fbbf24;">
                <div class="carnet-card-top">
                    <div class="carnet-card-icon-wrap bg-icon-amber">
                        <svg fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 8.25h19.5M2.25 9h19.5m-16.5 5.25h6m-6 2.25h3m-3.75 3h15a2.25 2.25 0 0 0 2.25-2.25V6.75A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25v10.5A2.25 2.25 0 0 0 4.5 19.5Z" />
                        </svg>
                    </div>
                    <div class="carnet-card-badges">
                        <span class="carnet-card-badge-pill pill-video">🎬 فيديو مسجل</span>
                        <span class="carnet-card-badge-pill pill-warning">السلف والتمويل</span>
                    </div>
                </div>

                <div class="carnet-card-middle">
                    <h3>{{ __('documentation.finance_guide.card_installments_title') }}</h3>
                    <p class="carnet-card-desc">
                        {{ __('documentation.finance_guide.card_installments_desc') }}
                    </p>
                    <div class="carnet-card-features">
                        <span class="carnet-feat-chip">
                            <svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                            جدولة السلف والأقساط
                        </span>
                        <span class="carnet-feat-chip">
                            <svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                            اقتطاع آلي من الراتب
                        </span>
                    </div>
                </div>

                <div class="carnet-card-actions">
                    <button type="button" wire:click="setSub('installments')" class="carnet-btn-open-guide btn-gradient-amber">
                        <span>عرض الشرح والدليل</span>
                        <span>➔</span>
                    </button>
                    <a href="/installments" class="carnet-btn-screen-direct">
                        <span>الانتقال للشاشة</span>
                        <span>⇦</span>
                    </a>
                </div>
            </div>

            <!-- 4. المكافآت والحوافز (Rewards) - Supporting Module (Span 2) -->
            <div class="carnet-grand-card col-span-2 carnet-card-rewards" style="--card-accent: linear-gradient(90deg, #7c3aed, #a855f7); --card-border-hover: #a855f7;">
                <div class="carnet-card-top">
                    <div class="carnet-card-icon-wrap bg-icon-purple">
                        <svg fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M11.48 3.499a.562.562 0 0 1 1.04 0l2.125 5.111a.563.563 0 0 0 .475.345l5.518.442c.499.04.701.663.321.988l-4.204 3.602a.563.563 0 0 0-.182.557l1.285 5.385a.562.562 0 0 1-.84.61l-4.725-2.885a.562.562 0 0 0-.586 0L6.982 20.54a.562.562 0 0 1-.84-.61l1.285-5.386a.562.562 0 0 0-.182-.557l-4.204-3.602a.562.562 0 0 1 .321-.988l5.518-.442a.563.563 0 0 0 .475-.345L11.48 3.5Z" />
                        </svg>
                    </div>
                    <div class="carnet-card-badges">
                        <span class="carnet-card-badge-pill pill-video">🎬 فيديو مسجل</span>
                        <span class="carnet-card-badge-pill pill-purple">الحوافز والإضافي</span>
                    </div>
                </div>

                <div class="carnet-card-middle">
                    <h3>{{ __('documentation.finance_guide.card_rewards_title') }}</h3>
                    <p class="carnet-card-desc">
                        {{ __('documentation.finance_guide.card_rewards_desc') }}
                    </p>
                    <div class="carnet-card-features">
                        <span class="carnet-feat-chip">
                            <svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                            حوافز الأداء والتقدير
                        </span>
                        <span class="carnet-feat-chip">
                            <svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                            احتساب العمل الإضافي
                        </span>
                    </div>
                </div>

                <div class="carnet-card-actions">
                    <button type="button" wire:click="setSub('rewards')" class="carnet-btn-open-guide btn-gradient-purple">
                        <span>عرض الشرح والدليل</span>
                        <span>➔</span>
                    </button>
                    <a href="/employee-rewards" class="carnet-btn-screen-direct">
                        <span>الانتقال للشاشة</span>
                        <span>⇦</span>
                    </a>
                </div>
            </div>

            <!-- 5. صناديق الأصول وسندات الإيداع والسحب وكشف الحساب - Supporting Module (Span 2) -->
            <div class="carnet-grand-card col-span-2 last-module carnet-card-asset-funds" style="--card-accent: linear-gradient(90deg, #4f46e5, #818cf8); --card-border-hover: #818cf8;">
                <div class="carnet-card-top">
                    <div class="carnet-card-icon-wrap bg-icon-indigo">
                        <svg fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m20.25 7.5-.625 10.632a2.25 2.25 0 0 1-2.247 2.118H6.622a2.25 2.25 0 0 1-2.247-2.118L3.75 7.5M10 11.25h4M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125Z" />
                        </svg>
                    </div>
                    <div class="carnet-card-badges">
                        <span class="carnet-card-badge-pill pill-video">🎬 فيديو مسجل</span>
                        <span class="carnet-card-badge-pill pill-indigo">كشف حركة فوري</span>
                    </div>
                </div>

                <div class="carnet-card-middle">
                    <h3>{{ __('documentation.finance_guide.card_asset_funds_title') }}</h3>
                    <p class="carnet-card-desc">
                        {{ __('documentation.finance_guide.card_asset_funds_desc') }}
                    </p>
                    <div class="carnet-card-features">
                        <span class="carnet-feat-chip">
                            <svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                            صناديق العهد والأصول
                        </span>
                        <span class="carnet-feat-chip">
                            <svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                            كشف حساب وطباعة وتصدير
                        </span>
                    </div>
                </div>

                <div class="carnet-card-actions">
                    <button type="button" wire:click="setSub('asset-funds')" class="carnet-btn-open-guide btn-gradient-indigo">
                        <span>عرض الشرح والدليل</span>
                        <span>➔</span>
                    </button>
                    <a href="/asset-funds" class="carnet-btn-screen-direct">
                        <span>الانتقال للشاشة</span>
                        <span>⇦</span>
                    </a>
                </div>
            </div>

        </div>

    @else
        <!-- ==========================================================================
             الصفحة المنفصلة التوضيحية لشاشات المالية (الرواتب والخزنة)
             ========================================================================== -->

        <!-- شريط الرجوع والتنقل السريع بين أقسام المالية -->
        <div class="carnet-sub-header-bar">
            <button type="button" wire:click="setSub(null)" class="carnet-sub-back-btn">
                <span>➔</span>
                <span>العودة للواجهة الرئيسية للمحاسبة والمالية</span>
            </button>

            <div class="carnet-sub-nav-tabs">
                <button type="button" wire:click="setSub('payroll')" class="carnet-sub-tab-pill {{ in_array($activeSub, ['payroll', 'payroll-records', 'collection-payroll']) ? 'active' : '' }}">
                    <span>💵 مسيرات التحصيل والرواتب</span>
                </button>
                <button type="button" wire:click="setSub('treasury')" class="carnet-sub-tab-pill {{ in_array($activeSub, ['treasury', 'treasury-transactions']) ? 'active' : '' }}">
                    <span>🏦 الخزنة وحركة الصندوق</span>
                </button>
                <button type="button" wire:click="setSub('installments')" class="carnet-sub-tab-pill {{ in_array($activeSub, ['installments', 'installment-payments']) ? 'active' : '' }}">
                    <span>💳 الأقساط والسلف</span>
                </button>
                <button type="button" wire:click="setSub('rewards')" class="carnet-sub-tab-pill {{ $activeSub === 'rewards' ? 'active' : '' }}">
                    <span>⭐ المكافآت والحوافز</span>
                </button>
                <button type="button" wire:click="setSub('asset-funds')" class="carnet-sub-tab-pill {{ in_array($activeSub, ['asset-funds', 'asset_funds', 'asset-fund-vouchers', 'asset-fund-statement']) ? 'active' : '' }}">
                    <span>🗄️ صندوق الأصول</span>
                </button>
            </div>
        </div>

        @if(in_array($activeSub, ['payroll', 'payroll-records', 'collection-payroll']))

        <!-- 1. شريط الأدوات العلوي على نمط كارنت -->
        <div class="carnet-top-bar">
            <div class="carnet-title-box">
                <div class="carnet-logo-icon bg-icon-emerald" style="background: linear-gradient(135deg, #059669 0%, #047857 100%);">
                    <svg fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0 1 15.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 0 1 3 6H2.25m0 0a60.07 60.07 0 0 1 15.797-2.101c.727-.198 1.453.342 1.453 1.096V6m-18 0v12m18-12v12m0 0a60.07 60.07 0 0 0-15.797 2.101c-.727.198-1.453-.342-1.453-1.096V18.75m18 0V6.75M6 12h12" />
                    </svg>
                </div>
                <div class="carnet-title-text">
                    <h1>شرح مسيرات التحصيل والرواتب</h1>
                    <p>دليل تفصيلي لإعداد الكشف التفاعلي للرواتب والتحصيل، احتساب الراتب الأساسي والبدلات والمكافآت والإضافي وخصومات الحضور، ومتابعة دورة الاعتماد المالي والصرف أو التحصيل.</p>
                </div>
            </div>

            <div class="carnet-actions-box">
                <input
                    type="search"
                    id="carnetSearchInput"
                    class="carnet-search-input"
                    placeholder="ابحث في دليل مسيرات الرواتب..."
                    onkeyup="filterCarnetContent()"
                >
                <button type="button" onclick="copyCarnetShareLink('payroll')" class="carnet-btn-action">
                    <span>🔗</span>
                    <span>نسخ الرابط</span>
                </button>
                <button type="button" onclick="window.print()" class="carnet-btn-action">
                    <span>🖨️</span>
                    <span>طباعة الدليل</span>
                </button>
                <a href="/payroll-records" class="carnet-btn-action" style="background: #047857; color: #ffffff; border-color: #047857;">
                    <span>فتح شاشة المسيرات ⇦</span>
                </a>
            </div>
        </div>

        <!-- 2. شريط التبويبات الثانوية للتنقل السريع داخل الصفحة -->
        <nav class="carnet-secondary-tabs">
            <a href="#sec-video" class="carnet-tab-link">
                <span>🎬</span>
                <span>فيديو الشرح المسجل</span>
            </a>
            <a href="#sec-concept-pay" class="carnet-tab-link">
                <span>💡</span>
                <span>فكرة المسيرات والتكامل المالي</span>
            </a>
            <a href="#sec-fields-pay" class="carnet-tab-link">
                <span>⚙️</span>
                <span>كيف تعمل الشاشة تفصيلياً (الحقول والعمليات)</span>
            </a>
            <a href="#sec-workflow-pay" class="carnet-tab-link">
                <span>📋</span>
                <span>خطوات إعداد واعتماد المسير</span>
            </a>
            <a href="#sec-tips-pay" class="carnet-tab-link">
                <span>⭐</span>
                <span>ضوابط الاحتساب والاعتماد</span>
            </a>
            <a href="#sec-notifications-pay" class="carnet-tab-link">
                <span>🔔</span>
                <span>الإشعارات ومواعيد وصولها</span>
            </a>
            <a href="#sec-faq-pay" class="carnet-tab-link">
                <span>❓</span>
                <span>الأسئلة الشائعة</span>
            </a>
        </nav>

        <!-- 3. المحتوى المتدفق والفهرس الجانبي -->
        <div class="carnet-content-grid">

            <!-- الفهرس الجانبي الثابت (يمين) -->
            <aside class="carnet-index-card">
                <div class="carnet-index-heading">
                    <span>📑</span>
                    <span>فهرس دليل المسيرات</span>
                </div>
                <ul class="carnet-index-list">
                    <li class="carnet-index-item">
                        <a href="#sec-video">
                            <span class="icon">🎬</span>
                            <span>فيديو الشرح المسجل</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-concept-pay">
                            <span class="icon">💡</span>
                            <span>فكرة الشاشة والتكامل المالي</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-fields-pay">
                            <span class="icon">⚙️</span>
                            <span>كيف تعمل الشاشة تفصيلياً (الحقول)</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-workflow-pay">
                            <span class="icon">📋</span>
                            <span>دورة إعداد واعتماد المسير</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-tips-pay">
                            <span class="icon">⭐</span>
                            <span>ضوابط الاحتساب والاعتماد</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-notifications-pay">
                            <span class="icon">🔔</span>
                            <span>الإشعارات: متى ولمن تصل؟</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-faq-pay">
                            <span class="icon">❓</span>
                            <span>الأسئلة الشائعة</span>
                        </a>
                    </li>
                </ul>
            </aside>

            <!-- المحتوى الرئيسي (يسار) -->
            <main class="carnet-main-flow">
                @include('filament.pages.documentation.charts.payroll-chart')

                <!-- القسم 1: مشغل فيديو مسيرات التحصيل والرواتب -->
                <section id="sec-video" class="carnet-searchable-section">
                    <div class="carnet-video-head">
                        <span class="carnet-play-badge">▶</span>
                        <h2>مشاهدة فيديو شرح مسيرات التحصيل والرواتب</h2>
                    </div>
                    <p class="carnet-video-subtitle">
                        شاهد التطبيق العملي لكيفية إعداد الكشف التفاعلي للرواتب والتحصيل، فحص المستحقات والاستقطاعات، ومتابعة دورة الاعتماد المالي:
                    </p>

                    <div class="carnet-video-box">
                        <video controls preload="auto" class="carnet-video-element" id="playerPayroll">
                            <source src="{{ asset('videos/Collection and Payroll Runs.mp4') }}" type="video/mp4">
                            <source src="/videos/Collection and Payroll Runs.mp4" type="video/mp4">
                            <source src="{{ asset('videos/Collection%20and%20Payroll%20Runs.mp4') }}" type="video/mp4">
                            <source src="/videos/Collection%20and%20Payroll%20Runs.mp4" type="video/mp4">
                            <source src="{{ asset('vidoes/Collection and Payroll Runs.mp4') }}" type="video/mp4">
                            <source src="/vidoes/Collection and Payroll Runs.mp4" type="video/mp4">
                            <source src="{{ asset('vidoes/Collection%20and%20Payroll%20Runs.mp4') }}" type="video/mp4">
                            <source src="/vidoes/Collection%20and%20Payroll%20Runs.mp4" type="video/mp4">
                            متصفحك لا يدعم تشغيل الفيديو المباشر.
                        </video>
                        <div class="carnet-video-caption">
                            <span>📹 فيديو توضيحي مسجل: دورة مسيرات الرواتب والتحصيل والربط المالي</span>
                            <span>الملف: <code>/videos/Collection and Payroll Runs.mp4</code></span>
                        </div>
                    </div>
                </section>

                <!-- القسم 2: فكرة وهدف شاشة المسيرات -->
                <section id="sec-concept-pay" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(4, 120, 87, 0.15); color: #047857;">💡</span>
                        <h2 class="carnet-card-title">فكرة الشاشة والتكامل المحاسبي الشامل</h2>
                    </div>
                    <p class="carnet-card-text">
                        تُمثل شاشة <strong>مسيرات التحصيل والرواتب</strong> نقطة الالتقاء المركزية بين شؤون الموظفين والإدارة المالية؛ حيث تتيح عرض كشف تفاعلي جماعي لموظفي منشأة محددة أو عدة منشآت أو كافة المنشآت أو حسب الضامن/الكفيل، مع التبديل بين فئة الموظفين (سعوديون وملاك / أجانب) وحالة السداد (الكل / مدفوع / متبقي):
                    </p>
                    <div class="carnet-tips-box" style="margin-top: 14px;">
                        <div class="carnet-tip-item">
                            <span>⚡</span>
                            <div>
                                <strong>تجميع المؤثرات التلقائي:</strong>
                                بمجرد اختيار المنشأة أو الموظف وشهر المسير، يقرأ النظام السجل المحفوظ للشهر إن وجد، أو يحتسب المستحقات آنياً من: الراتب الأساسي (والبدلات الثابتة في السياسة الجديدة للسعوديين)، الساعات الإضافية من الحضور، المكافآت المعتمدة، منح تعويض التأخير، وخصومات الغياب والتأخير، بينما تُدار السلف والأقساط بشكل مستقل ولا تُخصم تلقائياً.
                            </div>
                        </div>
                        <div class="carnet-tip-item">
                            <span>💼</span>
                            <div>
                                <strong>الفصل بين مسير الرواتب ومسير التحصيل:</strong>
                                يدعم النظام نوعين من العمليات: <strong>مسير رواتب</strong> لصرف الأجور الشهرية عبر دورة اعتماد مالي موحدة، و<strong>مسير تحصيل</strong> لتحصيل المبالغ والالتزامات المالية المستحقة على الموظف عبر سندات القبض (ولا يظهر الموظف في كشف التحصيل العام تلقائياً إلا إذا كان له سجل تحصيل في نفس الشهر أو تم اختياره كموظف معين).
                            </div>
                        </div>
                        <div class="carnet-tip-item">
                            <span>🛡️</span>
                            <div>
                                <strong>حوكمة الاعتماد ومنع الصرف المباشر:</strong>
                                لا يتم صرف الرواتب أو خصم الخزنة بمجرد حفظ الكشف؛ بل يُنشأ طلب اعتماد مالي واحد يشمل الموظفين المحددين، ويمر بمراجعة مسؤول الخزنة المختص ثم اعتماد مدير الإدارة العامة قبل تنفيذ الصرف وتسجيل حركة الخزينة في معاملة واحدة.
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 3: كيف تعمل الشاشة تفصيلياً (الحقول والعمليات) -->
                <section id="sec-fields-pay" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(4, 120, 87, 0.15); color: #047857;">⚙️</span>
                        <h2 class="carnet-card-title">كيف تعمل شاشة المسيرات تفصيلياً (10 حقول وعمليات أساسية)</h2>
                    </div>
                    <p class="carnet-card-text" style="margin-bottom: 20px;">
                        فيما يلي تفكيك دقيق لكافة الحقول والمعادلات المحاسبية داخل نموذج مسيرات الرواتب والتحصيل:
                    </p>

                    <div class="carnet-field-grid">

                        <!-- الحقل 1: رقم السجل والمنشأة -->
                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">1. رقم السجل والشركة التابعة</span>
                                <span class="carnet-field-badge badge-calc">توليد آلي وعزل شركات</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    يتم توليد رقم السجل التسلسلي الفريد تلقائياً عند الحفظ، وتُعرض المنشآت والموظفون وفق صلاحيات المستخدم وعزل الشركات والفروع المعتمدة. كما يتيح الكشف الفلترة بمنشأة واحدة أو عدة منشآت أو كافة المنشآت أو حسب الضامن والكفيل.
                                </p>
                            </div>
                        </div>

                        <!-- الحقل 2: نوع العملية -->
                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">2. نوع العملية</span>
                                <span class="carnet-field-badge badge-req">إلزامي أساسي</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    تحديد نوع العملية بين: <strong>مسير رواتب</strong> لصرف الأجر والبدلات الشهرية، أو <strong>مسير تحصيل</strong> لتوثيق وتحصيل الالتزامات المالية على الموظف عبر سند قبض (ولا يظهر الموظف في كشف التحصيل العام إلا إذا كان له سجل تحصيل في الشهر أو تم اختياره كموظف معين).
                                </p>
                            </div>
                        </div>

                        <!-- الحقل 3: الموظف وشهر المسير -->
                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">3. الموظف وشهر المسير</span>
                                <span class="carnet-field-badge badge-sync">مزامنة تلقائية فورية</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    اختيار الموظف وشهر الاستحقاق وفئة الموظفين (سعوديون وملاك أو أجانب). عند عدم وجود سجل محفوظ للشهر، يحسب النظام كافة المؤثرات آنياً، مع تطبيق قاعدة تمنع تكرار سجل الراتب للموظف في نفس الشهر ونوع العملية.
                                </p>
                            </div>
                        </div>

                        <!-- الحقل 4: الراتب الأساسي والبدلات الثابتة -->
                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">4. الراتب الأساسي والبدلات الثابتة</span>
                                <span class="carnet-field-badge badge-req">إلزامي تعاقدي</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    يُسترجع الراتب الأساسي تلقائياً من ملف الموظف، كما تُضاف البدلات والعلاوات الثابتة تلقائياً للموظفين السعوديين الخاضعين للسياسة الجديدة. ويمكن تعديل الراتب الأساسي من الكشف أو تطبيق راتب موحد، مع تحديث الإجماليات لحظياً.
                                </p>
                            </div>
                        </div>

                        <!-- الحقل 5: بدل العمل الإضافي -->
                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">5. العمل الإضافي</span>
                                <span class="carnet-field-badge badge-calc">محسوب من الحضور</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    يُجلب آلياً من سجلات الحضور والانصراف لشهر الاستحقاق؛ حيث تُضرب ساعات العمل الإضافي في أجر الساعة الإضافية المحدد للموظف أو معدل الساعة في السياسة الجديدة، أو وفق قاعدة الراتب الأساسي مقسوماً على 240 ساعة في النظام القديم.
                                </p>
                            </div>
                        </div>

                        <!-- الحقل 6: المكافآت والحوافز -->
                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">6. المكافآت والحوافز</span>
                                <span class="carnet-field-badge badge-integ">ربط بشاشة المكافآت</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    يجمع النظام كافة المكافآت والحوافز المعتمدة للموظف والمسجلة في شاشة المكافآت خلال شهر الاستحقاق ويضيفها تلقائياً إلى خانة الإضافات في المسير.
                                </p>
                            </div>
                        </div>

                        <!-- الحقل 7: السلف والأقساط ومنح التعويض -->
                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">7. السلف والأقساط ومنح التعويض</span>
                                <span class="carnet-field-badge badge-integ">فصل السلف عن المسير</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    تم فصل أقساط السلف والديون عن مسير الرواتب بحيث لا تُخصم تلقائياً من الراتب وتُدار من شاشة السداد المستقلة، بينما تُحتسب منح تعويض التأخير المعتمدة ضمن حدود خصم التأخير الفعلي للموظف في السياسة الجديدة.
                                </p>
                            </div>
                        </div>

                        <!-- الحقل 8: استقطاع الغياب ودقائق التأخير -->
                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">8. خصومات الغياب والتأخير</span>
                                <span class="carnet-field-badge badge-calc">محسوب من الجزاءات</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    تُحسب خصومات الغياب والتأخير من سجلات الحضور وفق إعدادات الفرع والسياسة المعتمدة. وفي السياسة الجديدة للسعوديين يُشترط تحديد ساعات العمل اليومية للموظف، وإذا كانت ناقصة يتخطى الكشف احتساب راتبه مع تنبيه واضح باسمه.
                                </p>
                            </div>
                        </div>

                        <!-- الحقل 9: صافي الراتب المستحق -->
                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">9. صافي المستحق</span>
                                <span class="carnet-field-badge badge-calc">معادلة آلية دقيقة</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    القيمة النهائية المستحقة للصرف للموظف، وتُحسب وفق المعادلة:
                                    <br><code>الصافي = الأساسي + الإضافات (الإضافي + المكافآت + البدلات + التعويض) − الخصومات (الغياب والتأخير + التحصيلات القديمة غير المدارة)</code>
                                </p>
                            </div>
                        </div>

                        <!-- الحقل 10: المدفوع والمتبقي وحالة السداد -->
                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">10. حالة السداد والمتبقي</span>
                                <span class="carnet-field-badge badge-sync">تحديث تلقائي للموقف</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    يعرض النظام المبلغ المدفوع فعلياً والمبلغ المتبقي لكل موظف، وتتغير حالة السداد آلياً بين: غير مسدد، مسدد جزئياً، ومسدد بالكامل، مع إمكانية تصفية الكشف حسب حالة السداد.
                                </p>
                            </div>
                        </div>

                    </div>
                </section>

                <!-- القسم 4: دورة إعداد واعتماد المسير خطوة بخطوة -->
                <section id="sec-workflow-pay" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(4, 120, 87, 0.15); color: #047857;">📋</span>
                        <h2 class="carnet-card-title">دورة إعداد واعتماد مسيرات التحصيل والرواتب</h2>
                    </div>
                    <div class="carnet-workflow-box">
                        <div class="carnet-step-card">
                            <span class="carnet-step-number">1</span>
                            <div class="carnet-step-content">
                                <h3>تصفية الكشف التفاعلي وحساب المستحقات</h3>
                                <p>من شاشة الكشف التفاعلي اختر المنشأة (أو عدة منشآت/ضامن) والشهر ونوع العملية وفئة الموظفين (سعوديون أو أجانب)؛ ليحسب النظام الأساسي والبدلات والإضافي والمكافآت والغياب تلقائياً مع تنبيه لأي موظف غير مكتمل البيانات.</p>
                            </div>
                        </div>
                        <div class="carnet-step-card">
                            <span class="carnet-step-number">2</span>
                            <div class="carnet-step-content">
                                <h3>مراجعة الكشف وتحديد الموظفين للحفظ</h3>
                                <p>راجع الصفوف وعدّل الراتب الأساسي أو الملاحظات عند الحاجة، ثم حدد الموظفين المطلوب اعتماد صرفهم (أو تحصيلهم في مسير التحصيل) واضغط «حفظ واعتماد المسير».</p>
                            </div>
                        </div>
                        <div class="carnet-step-card">
                            <span class="carnet-step-number">3</span>
                            <div class="carnet-step-content">
                                <h3>إنشاء طلب الاعتماد ومراجعة مسؤول الخزنة</h3>
                                <p>في مسير الرواتب تُحفظ الاستحقاقات أولاً ثم يُنشأ طلب اعتماد مالي واحد يُحال إلى مسؤول الخزنة المؤهل الذي تغطي صلاحية قسمه جميع شركات الطلب، مع قفل اللقطة المالية لضمان عدم تغير المبالغ بعد التقديم.</p>
                            </div>
                        </div>
                        <div class="carnet-step-card">
                            <span class="carnet-step-number">4</span>
                            <div class="carnet-step-content">
                                <h3>اعتماد المدير النهائي وتنفيذ الصرف</h3>
                                <p>بعد مراجعة الخزنة، يعتمد مدير الإدارة العامة (الطبقة الأولى) الطلب؛ فينفذ النظام الصرف النقدي/البنكي ويسجل السندات وحركة الخزنة في معاملة ذرية واحدة ويُحدّث حالة السداد.</p>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 5: نظام حماية الأجور (WPS) ومحددات الصرف -->
                <section id="sec-tips-pay" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(4, 120, 87, 0.15); color: #047857;">⭐</span>
                        <h2 class="carnet-card-title">ضوابط الاحتساب والاعتماد المالي</h2>
                    </div>

                    <div class="carnet-tips-box">
                        <div class="carnet-tip-item">
                            <span>🏛️</span>
                            <div>
                                <strong>إرشاد الالتزام بموعد صرف الأجور:</strong>
                                يُنصح بإتمام دورة الاعتماد وصرف الرواتب قبل تاريخ 10 من كل شهر ميلادي التزاماً بمواعيد نظام حماية الأجور وتجنباً للمخالفات العمالية.
                            </div>
                        </div>
                        <div class="carnet-tip-item">
                            <span>⏱️</span>
                            <div>
                                <strong>استكمال ساعات العمل اليومية للسعوديين:</strong>
                                في السياسة الجديدة لرواتب السعوديين، يجب تحديد ساعات العمل اليومية في ملف الموظف؛ وإلا يتخطى الكشف احتساب راتبه مع إظهار إشعار تنبيهي باسمه دون إيقاف باقي الموظفين.
                            </div>
                        </div>
                        <div class="carnet-tip-item">
                            <span>🔒</span>
                            <div>
                                <strong>إغلاق فترات الحضور قبل المسير:</strong>
                                تأكد من قيام مشرفي الفروع بترحيل واعتماد حركات الحضور والغياب والإجازات والمكافآت للشهر المستهدف قبل حفظ المسير، لضمان دقة الاستقطاعات والإضافي.
                            </div>
                        </div>
                        <div class="carnet-tip-item">
                            <span>🛡️</span>
                            <div>
                                <strong>تغطية مسؤول الخزنة ومنع الصرف المباشر:</strong>
                                يشترط النظام عند إرسال دفعة رواتب للاعتماد وجود مسؤول خزنة واحد تغطي صلاحية قسمه جميع شركات الطلب، ولا يُسمح بالصرف المباشر للرواتب خارج دورة الاعتماد.
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 6: الإشعارات (متى تصل ولمن؟) -->
                <section id="sec-notifications-pay" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(4, 120, 87, 0.15); color: #047857;">🔔</span>
                        <h2 class="carnet-card-title">الإشعارات: متى تصل ولمن تُرسل؟</h2>
                    </div>
                    <p class="carnet-card-text" style="margin-bottom: 18px;">
                        ترتبط إشعارات الرواتب بدورة الاعتماد المالي خطوة بخطوة، وتُرسل تلقائياً بعد تثبيت كل مرحلة في قاعدة البيانات مع إعادة التحقق من أهلية المستلم وقت التسليم ومنع التكرار:
                    </p>

                    <div class="carnet-field-grid">
                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">1. عند إرسال المسير أو إعادة توجيهه</span>
                                <span class="carnet-field-badge badge-sync">مرحلة مراجعة الخزنة</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    <strong>متى يصل؟</strong> فور حفظ مسير الرواتب وإنشاء طلب الاعتماد، أو عند إعادة توجيه الطلب لمراجع الخزنة.<br>
                                    <strong>لمن يصل؟</strong> جميع مسؤولي الخزنة النشطين الذين تغطي صلاحية أقسامهم جميع شركات الطلب.
                                </p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">2. بعد موافقة مسؤول الخزنة</span>
                                <span class="carnet-field-badge badge-calc">مرحلة اعتماد المدير</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    <strong>متى يصل؟</strong> فور اعتماد المراجعة من أول مسؤول خزنة مؤهل.<br>
                                    <strong>لمن يصل؟</strong> مدير الإدارة العامة (الطبقة الأولى) النشط المستخرج من تسلسل أقسام مسؤول الخزنة الذي اعتمد المراجعة.
                                </p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">3. عند الاعتماد النهائي وتنفيذ الصرف</span>
                                <span class="carnet-field-badge badge-integ">اكتمال الصرف</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    <strong>متى يصل؟</strong> فور اعتماد المدير النهائي وإتمام الصرف وتسجيل حركة الخزنة بنجاح.<br>
                                    <strong>لمن يصل؟</strong> مقدم الطلب ومسؤول الخزنة الذي راجع الطلب (بشرط نشاط حساباتهم وبدون تكرار إذا كانا نفس الشخص).
                                </p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">4. عند إرجاع الطلب أو رفضه</span>
                                <span class="carnet-field-badge badge-req">تنبيه بالسبب</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    <strong>متى يصل؟</strong> فور تسجيل قرار الإرجاع أو الرفض مع ذكر السبب.<br>
                                    <strong>لمن يصل؟</strong> مقدم الطلب ومسؤول الخزنة المعيّن (مع استبعاد متخذ القرار نفسه حتى لا يصله إشعار بإجرائه).
                                </p>
                            </div>
                        </div>
                    </div>

                    <div class="carnet-tips-box" style="margin-top: 16px;">
                        <div class="carnet-tip-item">
                            <span>🛡️</span>
                            <div>
                                <strong>منع التكرار وفحص الأهلية عند التسليم:</strong>
                                يضع النظام الإشعار في الطابور بمفتاح تفرد لكل طلب ونسخة ومرحلة ومستلم بحيث لا يصل نفس الإشعار مرتين، كما يعيد فحص صلاحية المستلم ونشاطه لحظة التسليم الفعلي.
                            </div>
                        </div>
                        <div class="carnet-tip-item">
                            <span>📥</span>
                            <div>
                                <strong>ماذا عن مسير التحصيل؟</strong>
                                مسير التحصيل يُنفذ مباشرة بسند قبض ولا يمر بدورة طلبات الاعتماد، لذلك لا يُصدر إشعارات مراجعة الخزنة أو اعتماد المدير.
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 7: الأسئلة الشائعة حول مسيرات الرواتب -->
                <section id="sec-faq-pay" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(4, 120, 87, 0.15); color: #047857;">❓</span>
                        <h2 class="carnet-card-title">الأسئلة الشائعة حول مسيرات التحصيل والرواتب</h2>
                    </div>

                    <div class="carnet-faq-accordion">
                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>هل يسمح النظام بإنشاء أكثر من مسير راتب لنفس الموظف في نفس الشهر؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                لا، يفرض النظام قاعدة تحقق فريدة تمنع تكرار مسير الراتب للموظف في نفس الشهر لتفادي ازدواجية الصرف، ولكن يمكن إنشاء سجل تحصيل مستقل للالتزامات المستحقة على الموظف.
                            </div>
                        </details>

                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>ماذا يحدث إذا تم تسجيل سلفة جديدة للموظف؟ هل تُخصم تلقائياً من الراتب؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                لا، السلف والأقساط مفصولة حالياً عن احتساب مسير الرواتب، ويتم تحصيلها وسدادها من شاشات الأقساط والسداد المستقلة وليس بالخصم التلقائي من المسير.
                            </div>
                        </details>

                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>كيف يتم احتساب ساعات العمل الإضافي في المسير؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                يقوم النظام بجمع دقائق وساعات العمل الإضافي المعتمدة للموظف من سجلات الحضور والانصراف، ويضربها في أجر الساعة الإضافية المحدد للموظف أو معدل الساعة في السياسة الجديدة، أو في الراتب الأساسي مقسوماً على 240 ساعة في النظام القديم.
                            </div>
                        </details>

                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>متى تُخصم الرواتب من الخزنة فعلياً؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                لا تُخصم الرواتب من الخزنة عند حفظ الكشف؛ بل بعد مراجعة مسؤول الخزنة ثم اعتماد مدير الإدارة العامة (الطبقة الأولى) لطلب الاعتماد المالي، حيث يتم الصرف وتسجيل حركة الخزنة معاً في معاملة واحدة.
                            </div>
                        </details>

                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>لماذا قد لا يظهر موظف جديد عند فتح كشف الرواتب أو التحصيل؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                تأكد من مطابقة فئة الموظفين المختارة (سعوديون وملاك مقابل أجانب)، وأن حالة الموظف نشطة ومربوط بمنشأة مصرح بها للمستخدم، واستكمال ساعات العمل اليومية للسعوديين. أما في وضع التحصيل فلا يظهر الموظف في الكشف العام إلا إذا كان له سجل تحصيل في نفس الشهر أو تم اختياره كموظف معين.
                            </div>
                        </details>
                    </div>
                </section>

            </main>
        </div>
        @elseif(in_array($activeSub, ['treasury', 'treasury-transactions']))
        <!-- ==========================================================================
             الصفحة المنفصلة التوضيحية: الخزنة وحركة الصندوق (Treasury and Cash Transactions)
             ========================================================================== -->

        <!-- 1. شريط الأدوات العلوي على نمط كارنت -->
        <div class="carnet-top-bar">
            <div class="carnet-title-box">
                <div class="carnet-logo-icon bg-icon-sky" style="background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%);">
                    <svg fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 21v-8.25M15.75 21v-8.25M8.25 21v-8.25M3 9l9-6 9 6m-1.5 12V10.333A48.357 48.357 0 0 0 12 9.75c-2.551 0-5.056.2-7.5.583V21" />
                    </svg>
                </div>
                <div class="carnet-title-text">
                    <h1>شرح الخزنة وحركة الصندوق</h1>
                    <p>دليل تفصيلي لإدارة السيولة النقدية في شاشتي الملخص والسجل التفصيلي، تسجيل سندات القبض والصرف، الترقيم والرصيد التراكمي، واستلام العهد.</p>
                </div>
            </div>

            <div class="carnet-actions-box">
                <input
                    type="search"
                    id="carnetSearchInput"
                    class="carnet-search-input"
                    placeholder="ابحث في دليل الخزنة والصندوق..."
                    onkeyup="filterCarnetContent()"
                >
                <button type="button" onclick="copyCarnetShareLink('treasury')" class="carnet-btn-action">
                    <span>🔗</span>
                    <span>نسخ الرابط</span>
                </button>
                <button type="button" onclick="window.print()" class="carnet-btn-action">
                    <span>🖨️</span>
                    <span>طباعة الدليل</span>
                </button>
                <a href="/treasury-transactions" class="carnet-btn-action" style="background: #0284c7; color: #ffffff; border-color: #0284c7;">
                    <span>فتح شاشة الخزنة ⇦</span>
                </a>
            </div>
        </div>

        <!-- 2. شريط التبويبات الثانوية للتنقل السريع داخل الصفحة -->
        <nav class="carnet-secondary-tabs">
            <a href="#sec-video" class="carnet-tab-link">
                <span>🎬</span>
                <span>فيديو الشرح المسجل</span>
            </a>
            <a href="#sec-concept-treasury" class="carnet-tab-link">
                <span>💡</span>
                <span>فكرة الخزينة والسيولة</span>
            </a>
            <a href="#sec-fields-treasury" class="carnet-tab-link">
                <span>⚙️</span>
                <span>كيف تعمل الشاشة تفصيلياً (الحقول والعمليات)</span>
            </a>
            <a href="#sec-workflow-treasury" class="carnet-tab-link">
                <span>📋</span>
                <span>خطوات تسجيل حركة الخزينة</span>
            </a>
            <a href="#sec-tips-treasury" class="carnet-tab-link">
                <span>⭐</span>
                <span>الرقابة ومنع الحذف</span>
            </a>
            <a href="#sec-notifications-treasury" class="carnet-tab-link">
                <span>🔔</span>
                <span>الإشعارات ومواعيد وصولها</span>
            </a>
            <a href="#sec-faq-treasury" class="carnet-tab-link">
                <span>❓</span>
                <span>الأسئلة الشائعة</span>
            </a>
        </nav>

        <!-- 3. المحتوى المتدفق والفهرس الجانبي -->
        <div class="carnet-content-grid">

            <!-- الفهرس الجانبي الثابت (يمين) -->
            <aside class="carnet-index-card">
                <div class="carnet-index-heading">
                    <span>📑</span>
                    <span>فهرس دليل الخزنة</span>
                </div>
                <ul class="carnet-index-list">
                    <li class="carnet-index-item">
                        <a href="#sec-video">
                            <span class="icon">🎬</span>
                            <span>فيديو الشرح المسجل</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-concept-treasury">
                            <span class="icon">💡</span>
                            <span>فكرة الخزينة والسيولة النقدية</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-fields-treasury">
                            <span class="icon">⚙️</span>
                            <span>كيف تعمل الشاشة تفصيلياً (الحقول)</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-workflow-treasury">
                            <span class="icon">📋</span>
                            <span>خطوات تسجيل السندات</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-tips-treasury">
                            <span class="icon">⭐</span>
                            <span>إجراءات الرقابة ومنع الحذف</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-notifications-treasury">
                            <span class="icon">🔔</span>
                            <span>الإشعارات: متى ولمن تصل؟</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-faq-treasury">
                            <span class="icon">❓</span>
                            <span>الأسئلة الشائعة</span>
                        </a>
                    </li>
                </ul>
            </aside>

            <!-- المحتوى الرئيسي (يسار) -->
            <main class="carnet-main-flow">
                @include('filament.pages.documentation.charts.treasury-chart')

                <!-- القسم 1: مشغل فيديو الخزنة وحركة الصندوق -->
                <section id="sec-video" class="carnet-searchable-section">
                    <div class="carnet-video-head">
                        <span class="carnet-play-badge" style="background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%);">▶</span>
                        <h2>مشاهدة فيديو شرح الخزنة وحركة الصندوق</h2>
                    </div>
                    <p class="carnet-video-subtitle">
                        شاهد التطبيق العملي الكامل لكيفية تسجيل سندات القبض والصرف، تحديد بنود الحسابات، ربط الموظفين والمستفيدين، واحتساب رصيد الخزينة المتبقي:
                    </p>

                    <div class="carnet-video-box">
                        <video controls preload="auto" class="carnet-video-element" id="playerTreasury">
                            <source src="{{ asset('videos/Treasury and Cash Transactions.mp4') }}" type="video/mp4">
                            <source src="/videos/Treasury and Cash Transactions.mp4" type="video/mp4">
                            <source src="{{ asset('videos/Treasury%20and%20Cash%20Transactions.mp4') }}" type="video/mp4">
                            <source src="/videos/Treasury%20and%20Cash%20Transactions.mp4" type="video/mp4">
                            <source src="{{ asset('vidoes/Treasury and Cash Transactions.mp4') }}" type="video/mp4">
                            <source src="/vidoes/Treasury and Cash Transactions.mp4" type="video/mp4">
                            <source src="{{ asset('vidoes/Treasury%20and%20Cash%20Transactions.mp4') }}" type="video/mp4">
                            <source src="/vidoes/Treasury%20and%20Cash%20Transactions.mp4" type="video/mp4">
                            متصفحك لا يدعم تشغيل الفيديو المباشر.
                        </video>
                        <div class="carnet-video-caption">
                            <span>📹 فيديو توضيحي مسجل: سندات القبض والصرف وحركة الصندوق</span>
                        </div>
                    </div>
                </section>

                <!-- القسم 2: فكرة وهدف شاشة الخزنة وحركة الصندوق -->
                <section id="sec-concept-treasury" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(2, 132, 199, 0.15); color: #0284c7;">💡</span>
                        <h2 class="carnet-card-title">فكرة الشاشة والرقابة على التدفقات النقدية</h2>
                    </div>
                    <p class="carnet-card-text">
                        تُدار الخزينة عبر شاشتين متكاملتين: <strong>ملخص الخزينة</strong> (تجميع حسب المستفيد والمنشأة مع بطاقات الأرصدة الحالية) و<strong>السجل التفصيلي</strong> (جدول السندات الكامل مع أزرار الطباعة وتصدير كشف الحساب واستلام العهد النقدية والانتقال لطلبات الاعتماد):
                    </p>
                    <div class="carnet-tips-box" style="margin-top: 14px;">
                        <div class="carnet-tip-item" style="border-color: #0284c7; background: #f0f9ff; color: #0369a1;">
                            <span>📥</span>
                            <div>
                                <strong>سندات القبض (الوارد):</strong>
                                توثيق تحصيلات الفواتير والخدمات وتوريد العهد النقدية وأي إيداعات نقدية أو بنكية؛ مما يزيد رصيد المنشأة التراكمي تلقائياً.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #e11d48; background: #fff1f2; color: #be123c;">
                            <span>📤</span>
                            <div>
                                <strong>سندات الصرف (المنصرف):</strong>
                                توثيق سداد المصاريف التشغيلية وصرف المطالبات والرواتب المعتمدة؛ مما يخصم من رصيد الخزينة التراكمي للمنشأة.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #059669; background: #ecfdf5; color: #065f46;">
                            <span>⚖️</span>
                            <div>
                                <strong>الرصيد بعد الحركة وحفظ وطباعة:</strong>
                                يحسب النظام الرصيد التراكمي للمنشأة ذرياً بعد كل حركة، مع توفير زر «حفظ وطباعة السند» عند الإنشاء والتعديل وزر طباعة السند وكشف الحساب من السجل.
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 3: كيف تعمل الشاشة تفصيلياً -->
                <section id="sec-fields-treasury" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(2, 132, 199, 0.15); color: #0284c7;">⚙️</span>
                        <h2 class="carnet-card-title">كيف تعمل شاشة الخزنة تفصيلياً (10 حقول وعمليات أساسية)</h2>
                    </div>
                    <p class="carnet-card-text" style="margin-bottom: 20px;">
                        فيما يلي تفصيل الحقول والعمليات الفعلية داخل نموذج حركة الخزينة:
                    </p>

                    <div class="carnet-field-grid">

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">1. أرقام الحركات والسندات</span>
                                <span class="carnet-field-badge badge-calc">توليد آلي بعد الحفظ</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    يولّد النظام تلقائياً رقم الحركة ورقم السند التسلسلي الفريد لكل منشأة عند الحفظ، وتظهر هذه الأرقام مع الرصيد بعد الحركة في وضع العرض والتعديل بعد الإنشاء.
                                </p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">2. تاريخ المعاملة والمنشأة</span>
                                <span class="carnet-field-badge badge-req">إلزامي أساسي</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    تحديد تاريخ المعاملة (مع دعم التاريخ الهجري والميلادي)، واختيار المنشأة وفق صلاحيات المستخدم لعزل حركات وأرصدة كل منشأة بشكل مستقل.
                                </p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">3. نوع الحركة</span>
                                <span class="carnet-field-badge badge-req">تحديد الأثر المالي</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    تحديد ما إذا كانت الحركة <strong>وارد</strong> (يزيد الرصيد) أو <strong>صادر</strong> (يخصم من الرصيد) عند حفظ الحركة.
                                </p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">4. بند الدفع والتحصيل</span>
                                <span class="carnet-field-badge badge-req">تصنيف محاسبي</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    ربط الحركة ببند محدد من بنود الدفع والتحصيل (تصنيف رئيسي وفرعي) لتنظيم تقارير الإيرادات والمصروفات وكشف الحساب.
                                </p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">5. المبلغ المالي</span>
                                <span class="carnet-field-badge badge-req">بالريال السعودي</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    قيمة الحركة بالريال السعودي. في الحركات المالية التلقائية الموحدة (مثل الصرف المعتمد للرواتب أو الخدمات) يتحقق النظام من كفاية الرصيد قبل التنفيذ؛ بينما الإدخال اليدوي المباشر يمرر المبلغ المدخل مباشرة.
                                </p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">6. تصنيف المستفيد أو الدافع</span>
                                <span class="carnet-field-badge badge-sync">3 خيارات معتمدة</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    يقتصر الاختيار على ثلاث فئات فقط: <strong>موظف سعودي</strong>، أو <strong>موظف مقيم (غير سعودي)</strong>، أو <strong>أخرى / جهة خارجية</strong>.
                                </p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">7. ربط الموظف</span>
                                <span class="carnet-field-badge badge-integ">حسب الفئة المختارة</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    عند اختيار موظف سعودي أو مقيم، تظهر قائمة الموظفين المطابقة للفئة داخل المنشأة، ويُعبأ اسم المستلم تلقائياً في حقل المستلم أو الدافع.
                                </p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">8. المستلم أو الدافع الفعلي</span>
                                <span class="carnet-field-badge badge-req">توثيق الطرف الفعلي</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    حقل يوثق الاسم الصريح للشخص أو الجهة التي سلمت أو استلمت المبلغ المالي، ويظهر به التجميع في شاشة ملخص الخزينة.
                                </p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">9. المسؤول المنفذ</span>
                                <span class="carnet-field-badge badge-calc">تعبئة تلقائية</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    يُعيّن الموظف المرتبط بالمستخدم الحالي تلقائياً كمنفذ للحركة، ولا يملك صلاحية تغييره إلا المشرف العام.
                                </p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">10. الرصيد بعد الحركة والبيان</span>
                                <span class="carnet-field-badge badge-calc">رصيد تراكمي مقفل</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    يُحسب الرصيد التراكمي للمنشأة مع قفل السجل أثناء الإدخال لمنع تضارب الأرصدة، مع حقل بيان تفصيلي لشرح سبب السند.
                                </p>
                            </div>
                        </div>

                    </div>
                </section>

                <!-- القسم 4: خطوات تسجيل حركة الخزينة -->
                <section id="sec-workflow-treasury" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(2, 132, 199, 0.15); color: #0284c7;">📋</span>
                        <h2 class="carnet-card-title">خطوات تسجيل حركة الخزينة والصندوق</h2>
                    </div>
                    <div class="carnet-workflow-box">
                        <div class="carnet-step-card">
                            <span class="carnet-step-number" style="background: #0284c7;">1</span>
                            <div class="carnet-step-content">
                                <h3>تحديد المنشأة ونوع الحركة</h3>
                                <p>اختر المنشأة وحدد ما إذا كانت الحركة «وارد» أو «صادر»، واختر تاريخ المعاملة وبند الدفع والتحصيل المناسب.</p>
                            </div>
                        </div>
                        <div class="carnet-step-card">
                            <span class="carnet-step-number" style="background: #0284c7;">2</span>
                            <div class="carnet-step-content">
                                <h3>تحديد فئة المستفيد واسمه</h3>
                                <p>اختر فئة المستفيد (موظف سعودي، موظف مقيم، أو جهة خارجية) ليظهر الموظف أو يتم إدخال اسم المستلم/الدافع.</p>
                            </div>
                        </div>
                        <div class="carnet-step-card">
                            <span class="carnet-step-number" style="background: #0284c7;">3</span>
                            <div class="carnet-step-content">
                                <h3>إدخال المبلغ والبيان والحفظ مع الطباعة</h3>
                                <p>أدخل المبلغ والوصف، ثم اختر «حفظ» أو «حفظ وطباعة السند» لتوليد رقم الحركة والسند وحساب الرصيد التراكمي.</p>
                            </div>
                        </div>
                        <div class="carnet-step-card">
                            <span class="carnet-step-number" style="background: #0284c7;">4</span>
                            <div class="carnet-step-content">
                                <h3>المراجعة من الملخص والسجل التفصيلي</h3>
                                <p>تابع الأرصدة من شاشة الملخص، أو استخدم السجل التفصيلي لطباعة السندات وتصدير كشف الحساب واستلام العهد النقدية.</p>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 5: الرقابة المالية ومنع الحذف -->
                <section id="sec-tips-treasury" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(2, 132, 199, 0.15); color: #0284c7;">⭐</span>
                        <h2 class="carnet-card-title">إجراءات الرقابة المالية ومنع الحذف</h2>
                    </div>

                    <div class="carnet-tips-box">
                        <div class="carnet-tip-item" style="border-color: #0284c7; background: #f0f9ff; color: #0369a1;">
                            <span>🚫</span>
                            <div>
                                <strong>منع حذف حركات الخزينة نهائياً:</strong>
                                حذف أي حركة خزينة معطّل برمجياً على مستوى الصلاحيات والنموذج لحفظ تسلسل الأرقام والأرصدة ومنع أي ثغرات محاسبية.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #0284c7; background: #f0f9ff; color: #0369a1;">
                            <span>🔒</span>
                            <div>
                                <strong>تعديل الحركات وصلاحياته:</strong>
                                يُسمح بالتعديل للمشرف العام والملاك ولمن يملك صلاحية تعديل حركات الخزينة، باستثناء حركات استرداد الفائض المالي المولّدة آلياً التي يُمنع تعديلها.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #0284c7; background: #f0f9ff; color: #0369a1;">
                            <span>🔍</span>
                            <div>
                                <strong>الجرد اليومي وكشف الحساب:</strong>
                                راجع الرصيد الحالي في شاشة الملخص وطابقه مع النقدية الفعلية، واستخدم تصدير كشف الحساب من السجل التفصيلي للمراجعة الدورية.
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 6: الإشعارات (متى تصل ولمن؟) -->
                <section id="sec-notifications-treasury" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(2, 132, 199, 0.15); color: #0284c7;">🔔</span>
                        <h2 class="carnet-card-title">الإشعارات: متى تصل ولمن تُرسل؟</h2>
                    </div>
                    <div class="carnet-tips-box">
                        <div class="carnet-tip-item" style="border-color: #64748b; background: #f8fafc; color: #334155;">
                            <span>📄</span>
                            <div>
                                <strong>حركات الخزينة اليدوية (إنشاء أو تعديل):</strong>
                                لا يُرسل النظام إشعارات تلقائية عند تسجيل أو تعديل حركة خزينة مباشرة؛ وتُتابع الأرصدة والسندات من شاشات الخزينة وكشوفها.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #0284c7; background: #f0f9ff; color: #0369a1;">
                            <span>🔗</span>
                            <div>
                                <strong>العمليات المرتبطة بالخزينة (العهد واعتماد الرواتب):</strong>
                                الإشعارات المرتبطة بالخزينة تصدر من دورتين: دورة <strong>توريد العهد النقدية</strong> (تصل لمؤكدي استلام العهد والموظف المسلم)، ودورة <strong>اعتماد مسيرات الرواتب</strong> (تصل لمسؤولي الخزنة المخولين بالتعديل عند تقديم الطلب من المسير).
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 7: الأسئلة الشائعة حول الخزينة -->
                <section id="sec-faq-treasury" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(2, 132, 199, 0.15); color: #0284c7;">❓</span>
                        <h2 class="carnet-card-title">الأسئلة الشائعة حول الخزنة وحركة الصندوق</h2>
                    </div>

                    <div class="carnet-faq-accordion">
                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>هل يمنع النظام الرصيد السالب في الخزينة؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                في الحركات التلقائية الموحدة (مثل صرف الرواتب المعتمد وصرف معاملات الخدمات) يتحقق النظام من كفاية رصيد المنشأة قبل الصرف ويمنع الرصيد السالب؛ أما في سندات الإدخال اليدوي المباشر فيجب على المحاسب التأكد من توفر الرصيد قبل الحفظ.
                            </div>
                        </details>

                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>هل يمكن حذف سند حركة خزينة بعد حفظه؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                لا، حذف حركات الخزينة ممنوع نهائياً على الجميع لحفظ تسلسل الأرصدة والأرقام؛ وعند وجود خطأ يُعدّل السند من قِبل المخولين بالتعديل أو يُعالج بقيد عكسي.
                            </div>
                        </details>

                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>ما الفرق بين شاشة ملخص الخزينة والسجل التفصيلي؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                شاشة الملخص تجمع الحركات حسب المستفيد والمنشأة وتعرض مؤشرات الأرصدة الحالية مع نافذة تفاصيل لكل مستفيد؛ بينما السجل التفصيلي يعرض كل سند منفرداً مع أزرار الطباعة وتصدير كشف الحساب واستلام العهد النقدية والوصول لطلبات الاعتماد.
                            </div>
                        </details>
                    </div>
                </section>

            </main>
        @elseif(in_array($activeSub, ['installments', 'installment-payments']))
        <!-- ==========================================================================
             الصفحة المنفصلة التوضيحية: الأقساط والسلف (Installments and Advances)
             ========================================================================== -->

        <!-- 1. شريط الأدوات العلوي على نمط كارنت -->
        <div class="carnet-top-bar">
            <div class="carnet-title-box">
                <div class="carnet-logo-icon bg-icon-amber" style="background: linear-gradient(135deg, #d97706 0%, #b45309 100%);">
                    <svg fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 8.25h19.5M2.25 9h19.5m-16.5 5.25h6m-6 2.25h3m-3.75 3h15a2.25 2.25 0 0 0 2.25-2.25V6.75A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25v10.5A2.25 2.25 0 0 0 4.5 19.5Z" />
                    </svg>
                </div>
                <div class="carnet-title-text">
                    <h1>شرح الأقساط والسلف</h1>
                    <p>دليل تفصيلي لإدارة أقساط وسلف الموظفين والأطراف الخارجية، جدولة الأقساط، سندات التسديد المباشرة، ومتابعة الأرصدة المتبقية.</p>
                </div>
            </div>

            <div class="carnet-actions-box">
                <input
                    type="search"
                    id="carnetSearchInput"
                    class="carnet-search-input"
                    placeholder="ابحث في دليل الأقساط والسلف..."
                    onkeyup="filterCarnetContent()"
                >
                <button type="button" onclick="copyCarnetShareLink('installments')" class="carnet-btn-action">
                    <span>🔗</span>
                    <span>نسخ الرابط</span>
                </button>
                <button type="button" onclick="window.print()" class="carnet-btn-action">
                    <span>🖨️</span>
                    <span>طباعة الدليل</span>
                </button>
                <a href="/installments" class="carnet-btn-action" style="background: #d97706; color: #ffffff; border-color: #d97706;">
                    <span>فتح شاشة الأقساط ⇦</span>
                </a>
            </div>
        </div>

        <!-- 2. شريط التبويبات الثانوية للتنقل السريع داخل الصفحة -->
        <nav class="carnet-secondary-tabs">
            <a href="#sec-video-inst" class="carnet-tab-link">
                <span>🎬</span>
                <span>فيديو الشرح المسجل</span>
            </a>
            <a href="#sec-concept-inst" class="carnet-tab-link">
                <span>💡</span>
                <span>فكرة الأقساط والسلف والتكامل المالي</span>
            </a>
            <a href="#sec-fields-inst" class="carnet-tab-link">
                <span>⚙️</span>
                <span>كيف تعمل الشاشة تفصيلياً (الحقول والعمليات)</span>
            </a>
            <a href="#sec-payments-inst" class="carnet-tab-link">
                <span>💸</span>
                <span>سداد الأقساط</span>
            </a>
            <a href="#sec-workflow-inst" class="carnet-tab-link">
                <span>📋</span>
                <span>خطوات إنشاء القسط وجدولة السداد</span>
            </a>
            <a href="#sec-tips-inst" class="carnet-tab-link">
                <span>⭐</span>
                <span>ضوابط وإرشادات</span>
            </a>
            <a href="#sec-notifications-inst" class="carnet-tab-link">
                <span>🔔</span>
                <span>الإشعارات ومواعيد وصولها</span>
            </a>
            <a href="#sec-faq-inst" class="carnet-tab-link">
                <span>❓</span>
                <span>الأسئلة الشائعة</span>
            </a>
        </nav>

        <!-- 3. المحتوى المتدفق والفهرس الجانبي -->
        <div class="carnet-content-grid">

            <!-- الفهرس الجانبي الثابت (يمين) -->
            <aside class="carnet-index-card">
                <div class="carnet-index-heading">
                    <span>📑</span>
                    <span>فهرس دليل الأقساط والسلف</span>
                </div>
                <ul class="carnet-index-list">
                    <li class="carnet-index-item">
                        <a href="#sec-video-inst">
                            <span class="icon">🎬</span>
                            <span>فيديو الشرح المسجل</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-concept-inst">
                            <span class="icon">💡</span>
                            <span>فكرة الشاشة والتكامل المالي</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-fields-inst">
                            <span class="icon">⚙️</span>
                            <span>حقول نموذج القسط / السلفة</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-payments-inst">
                            <span class="icon">💸</span>
                            <span>سداد الأقساط</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-workflow-inst">
                            <span class="icon">📋</span>
                            <span>دورة إنشاء القسط والسداد</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-tips-inst">
                            <span class="icon">⭐</span>
                            <span>ضوابط وإرشادات</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-notifications-inst">
                            <span class="icon">🔔</span>
                            <span>الإشعارات: متى ولمن تصل؟</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-faq-inst">
                            <span class="icon">❓</span>
                            <span>الأسئلة الشائعة</span>
                        </a>
                    </li>
                </ul>
            </aside>

            <!-- المحتوى الرئيسي (يسار) -->
            <main class="carnet-main-flow">
                @include('filament.pages.documentation.charts.installments-chart')

                <!-- القسم 1: مشغل فيديو الأقساط والسلف -->
                <section id="sec-video-inst" class="carnet-searchable-section">
                    <div class="carnet-video-head">
                        <span class="carnet-play-badge" style="background: linear-gradient(135deg, #d97706 0%, #b45309 100%);">▶</span>
                        <h2>مشاهدة فيديو شرح الأقساط والسلف</h2>
                    </div>
                    <p class="carnet-video-subtitle">
                        شاهد التطبيق العملي لكيفية إنشاء أقساط وسلف الموظفين والأطراف الخارجية، تعيين خطط السداد الشهرية، وتسجيل سندات التسديد:
                    </p>

                    <div class="carnet-video-box">
                        <video controls preload="auto" class="carnet-video-element" id="playerInstallments">
                            <source src="{{ asset('videos/Installments and Advances.mp4') }}" type="video/mp4">
                            <source src="/videos/Installments and Advances.mp4" type="video/mp4">
                            <source src="{{ asset('videos/Installments%20and%20Advances.mp4') }}" type="video/mp4">
                            <source src="/videos/Installments%20and%20Advances.mp4" type="video/mp4">
                            متصفحك لا يدعم تشغيل الفيديو المباشر.
                        </video>
                        <div class="carnet-video-caption">
                            <span>📹 فيديو توضيحي مسجل: دورة الأقساط والسلف وسندات السداد</span>
                        </div>
                    </div>
                </section>

                <!-- القسم 2: فكرة وهدف شاشة الأقساط والسلف -->
                <section id="sec-concept-inst" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(217, 119, 6, 0.15); color: #d97706;">💡</span>
                        <h2 class="carnet-card-title">فكرة الشاشة وبنية الأقساط والسلف</h2>
                    </div>
                    <p class="carnet-card-text">
                        تُدار الأقساط والسلف عبر شاشتين: <strong>ملخص الأقساط والسلف</strong> (تجميع حسب المستفيد مع نافذة تفاصيل وتصدير) و<strong>السجل التفصيلي</strong> (عرض كافة السجلات والبحث والفلترة). وتدعم الشاشة نوعين من العمليات:
                    </p>
                    <div class="carnet-tips-box" style="margin-top: 14px;">
                        <div class="carnet-tip-item" style="border-color: #d97706;">
                            <span>💳</span>
                            <div>
                                <strong>الأقساط:</strong>
                                لتوثيق المبالغ المقسّطة على فترة شهرية للموظفين أو الأطراف الخارجية مع جدول استحقاقات وتتبع السداد.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #d97706;">
                            <span>💵</span>
                            <div>
                                <strong>السلف:</strong>
                                لتوثيق المبالغ النقدية المصروفة مقدماً للموظف مع تحديد خطة سدادها ومتابعتها عبر سندات سداد الأقساط.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #d97706;">
                            <span>🔗</span>
                            <div>
                                <strong>الاستقلالية عن احتساب الرواتب التلقائي:</strong>
                                الأقساط والسلف مفصولة تماماً عن حساب مسيرات الرواتب الشهرية ولا تُخصم تلقائياً من الراتب؛ بل تُسدد عبر شاشة «سداد الأقساط» (نقدياً، أو بربط سند بمسير راتب، أو بتحويل بنكي).
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #d97706;">
                            <span>👥</span>
                            <div>
                                <strong>المستفيدون الداخليون والخارجيون:</strong>
                                يدعم النظام تسجيل القسط لموظف تابع للمنشأة (داخلي) أو لطرف خارجي (خارجي) مع توثيق الهوية والتواصل والكفيل/الضامن.
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 3: حقول نموذج الأقساط والسلف -->
                <section id="sec-fields-inst" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(217, 119, 6, 0.15); color: #d97706;">⚙️</span>
                        <h2 class="carnet-card-title">تفصيل الحقول داخل نموذج القسط أو السلفة (10 حقول)</h2>
                    </div>

                    <div class="carnet-field-grid">

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">1. نوع العملية</span>
                                <span class="carnet-field-badge badge-req">إلزامي أساسي</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>اختيار ما إذا كان السجل <strong>قسط</strong> أو <strong>سلفة</strong>، ويترتب عليه ترقيم السجل تلقائياً ببادئة مميزة لكل نوع.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">2. نوع المستفيد</span>
                                <span class="carnet-field-badge badge-req">إلزامي أساسي</span>
                            </div>
                            <div class="carnet-field-body">
                                <p><strong>داخلي:</strong> اختيار المنشأة والموظف.<br><strong>خارجي:</strong> إدخال الاسم ورقم الهوية والهاتف والعنوان والبريد الإلكتروني يدوياً.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">3. تاريخ التسجيل والحالة</span>
                                <span class="carnet-field-badge badge-sync">4 حالات معتمدة</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>يُعبأ تاريخ اليوم افتراضياً، والحالات المعتمدة هي: <strong>نشط / ساري</strong>، <strong>مكتمل المسدد</strong>، <strong>متأخر الاستحقاق</strong>، و<strong>ملغي</strong>.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">4. المنشأة والموظف</span>
                                <span class="carnet-field-badge badge-sync">مزامنة تلقائية</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>عند اختيار المستفيد الداخلي تُعرض المنشآت المصرح بها وموظفوها، وتُزامن المنشأة تلقائياً عند تحديد الموظف.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">5. نوع القسط أو السلفة</span>
                                <span class="carnet-field-badge badge-integ">قابل للإنشاء المباشر</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>تصنيف السجل تحت أنواع مخصصة (ديون، سلف، أخرى) مع إمكانية إضافة نوع جديد مباشرة من نافذة سريعة داخل النموذج.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">6. المبلغ الإجمالي والدفعة المقدمة</span>
                                <span class="carnet-field-badge badge-calc">إعادة حساب تلقائي</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>إدخال المبلغ الكلي بالريال السعودي والدفعة المقدمة (إن وُجدت)، ليُعاد حساب القسط الشهري والمبلغ المتبقي لحظياً.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">7. عدد الأشهر والقسط الشهري</span>
                                <span class="carnet-field-badge badge-calc">قابل للتعديل</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>يُحسب القسط الشهري تلقائياً بقسمة (الإجمالي − الدفعة المقدمة) على عدد الأشهر، مع إمكانية تعديل قيمة القسط الشهري يدوياً عند الحاجة.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">8. المبلغ المسدد والمتبقي</span>
                                <span class="carnet-field-badge badge-calc">تحديث فوري</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>المتبقي = الإجمالي − الدفعة المقدمة − إجمالي السندات المسددة. ويتحدث تلقائياً فور حفظ أي سند سداد، مع إكمال الحالة آلياً عند وصول المتبقي للصفر.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">9. تواريخ الاستحقاق والمنفذ</span>
                                <span class="carnet-field-badge badge-opt">اختياري</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>تحديد تاريخ بداية الاستحقاق والموعد النهائي للسداد، مع تعيين الموظف المنفذ تلقائياً بالمستخدم الحالي (ويُسمح بتغييره للمشرف العام فقط).</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">10. الضامن وبيانات التذكير</span>
                                <span class="carnet-field-badge badge-doc">توثيق مرجعي</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>إمكانية اختيار أو إضافة ضامن، وحقل مرجعي لتسجيل الموظف المسؤول وملاحظات التنبيه للمتابعة الإدارية.</p>
                            </div>
                        </div>

                    </div>
                </section>

                <!-- القسم 4: سداد الأقساط -->
                <section id="sec-payments-inst" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(217, 119, 6, 0.15); color: #d97706;">💸</span>
                        <h2 class="carnet-card-title">شاشة سداد الأقساط — سندات التسديد</h2>
                    </div>
                    <p class="carnet-card-text" style="margin-bottom: 16px;">
                        شاشة مخصصة لتسجيل كل دفعة سداد مقابل قسط أو سلفة قائمة (ومرتبطة أيضاً بجدولة الأقساط الشهرية عند وجودها)، مع خيار «حفظ وطباعة السند» وزر طباعة السند من الجدول:
                    </p>

                    <div class="carnet-field-grid">

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">نوع السداد</span>
                                <span class="carnet-field-badge badge-req">إلزامي</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>تحديد ما إذا كان السند لسداد <strong>قسط</strong> أو <strong>سلفة</strong> لتصفية السجلات المفتوحة المطابقة.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">اختيار القسط المستهدف</span>
                                <span class="carnet-field-badge badge-sync">فلترة ذكية</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>يعرض الأقساط أو السلف ذات المتبقي الأكبر من صفر، ويعبئ القيمة المستحقة ومعلومات المنشأة والموظف تلقائياً.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">مبلغ السداد</span>
                                <span class="carnet-field-badge badge-req">تحديث فوري</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>بمجرد حفظ سند السداد يُجمع المبلغ فوراً ضمن المسدد ويُخصم من المتبقي في القسط الأصلي (وفي القسط المجدول إن كان مرتبطاً به).</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">مصدر السداد</span>
                                <span class="carnet-field-badge badge-integ">3 مصادر معتمدة</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    <strong>نقدي:</strong> يرتبط بحركة خزينة واردة.<br>
                                    <strong>خصم من الراتب:</strong> يرتبط بسجل مسير راتب محدد.<br>
                                    <strong>تحويل بنكي:</strong> لتوثيق التحويلات البنكية.
                                </p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">حالة الاعتماد الإداري</span>
                                <span class="carnet-field-badge badge-doc">صلاحيات محددة</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>يبدأ السند بحالة «غير معتمد» ويمكن اعتماده أو إلغاء اعتماده من الجدول لمن يملك الصلاحية، مع ملاحظة أن الرصيد المتبقي يتحدث فور الحفظ.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">رقم السند والتاريخ</span>
                                <span class="carnet-field-badge badge-calc">توليد آلي</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>يُولد رقم السند التسلسلي تلقائياً عند الحفظ ويُعبأ تاريخ السداد بتاريخ اليوم افتراضياً مع دعم التاريخ الهجري والميلادي.</p>
                            </div>
                        </div>

                    </div>
                </section>

                <!-- القسم 5: دورة إنشاء القسط والسداد -->
                <section id="sec-workflow-inst" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(217, 119, 6, 0.15); color: #d97706;">📋</span>
                        <h2 class="carnet-card-title">دورة إنشاء قسط أو سلفة وسدادها خطوة بخطوة</h2>
                    </div>
                    <div class="carnet-workflow-box">
                        <div class="carnet-step-card">
                            <span class="carnet-step-number" style="background: #d97706;">1</span>
                            <div class="carnet-step-content">
                                <h3>تحديد نوع العملية والمستفيد</h3>
                                <p>اختر قسط أو سلفة، وحدد المستفيد (موظف داخلي أو طرف خارجي) وأدخل بياناته.</p>
                            </div>
                        </div>
                        <div class="carnet-step-card">
                            <span class="carnet-step-number" style="background: #d97706;">2</span>
                            <div class="carnet-step-content">
                                <h3>إدخال المبالغ وخطة الأشهر</h3>
                                <p>أدخل الإجمالي والدفعة المقدمة وعدد الأشهر (أو القسط الشهري)، وتواريخ الاستحقاق والضامن عند الحاجة.</p>
                            </div>
                        </div>
                        <div class="carnet-step-card">
                            <span class="carnet-step-number" style="background: #d97706;">3</span>
                            <div class="carnet-step-content">
                                <h3>تسجيل دفعات السداد من شاشة السداد</h3>
                                <p>سجّل كل دفعة عبر شاشة سداد الأقساط مع تحديد المصدر (نقدي، خصم راتب، أو تحويل بنكي) وطباعة السند.</p>
                            </div>
                        </div>
                        <div class="carnet-step-card">
                            <span class="carnet-step-number" style="background: #d97706;">4</span>
                            <div class="carnet-step-content">
                                <h3>الاعتماد الإداري والإقفال التلقائي</h3>
                                <p>راجع السند واعتمده من جدول السداد، وعند وصول المتبقي إلى صفر يتحول القسط تلقائياً إلى «مكتمل المسدد».</p>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 6: إرشادات وضوابط -->
                <section id="sec-tips-inst" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(217, 119, 6, 0.15); color: #d97706;">⭐</span>
                        <h2 class="carnet-card-title">ضوابط وإرشادات إدارة الأقساط والسلف</h2>
                    </div>

                    <div class="carnet-tips-box">
                        <div class="carnet-tip-item" style="border-color: #d97706;">
                            <span>🔗</span>
                            <div>
                                <strong>فصل السلف عن مسير الرواتب التلقائي:</strong>
                                لا يخصم النظام الأقساط أو السلف تلقائياً من مسير الراتب الشهري؛ لذا يجب تسجيل السداد يدوياً من شاشة سداد الأقساط.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #d97706;">
                            <span>📋</span>
                            <div>
                                <strong>توثيق الإقرار والضامن:</strong>
                                يُنصح بحفظ إقرار الموظف وملاحظات السداد وإضافة الضامن في السجل كمرجع قانوني وإداري.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #d97706;">
                            <span>🧾</span>
                            <div>
                                <strong>تطابق مصدر السداد:</strong>
                                احرص على اختيار المصدر الصحيح في سند السداد (نقدي مع ربط الخزينة، أو خصم راتب، أو تحويل بنكي) لتطابق التقارير.
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 7: الإشعارات (متى تصل ولمن؟) -->
                <section id="sec-notifications-inst" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(217, 119, 6, 0.15); color: #d97706;">🔔</span>
                        <h2 class="carnet-card-title">الإشعارات: متى تصل ولمن تُرسل؟</h2>
                    </div>
                    <div class="carnet-tips-box">
                        <div class="carnet-tip-item" style="border-color: #64748b; background: #f8fafc; color: #334155;">
                            <span>🔕</span>
                            <div>
                                <strong>عدم وجود إشعارات تلقائية حالياً:</strong>
                                عند إنشاء قسط أو سلفة، أو حلول موعد الاستحقاق، أو تسجيل سند سداد أو اعتماده، لا يُرسل النظام إشعارات تلقائية للمستخدمين؛ وتُستخدم حقول «موظف التنبيه» و«ملاحظات التنبيه» كبيانات مرجعية داخل السجل وتُتابع الأقساط من شاشات الملخص والسجل.
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 8: الأسئلة الشائعة حول الأقساط والسلف -->
                <section id="sec-faq-inst" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(217, 119, 6, 0.15); color: #d97706;">❓</span>
                        <h2 class="carnet-card-title">الأسئلة الشائعة حول الأقساط والسلف</h2>
                    </div>

                    <div class="carnet-faq-accordion">
                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>هل يتم خصم القسط أو السلفة تلقائياً من الراتب الشهري؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                لا، السلف والأقساط مفصولة حالياً عن احتساب مسيرات الرواتب، ويتم سدادها عبر شاشة «سداد الأقساط» (سواءً نقدياً أو بتحويل بنكي أو بربط سند بمسير راتب).
                            </div>
                        </details>

                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>متى يتأثر المبلغ المتبقي عند تسجيل سند سداد؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                يتأثر المبلغ المسدد والمتبقي فوراً بمجرد حفظ سند السداد في شاشة سداد الأقساط، حتى قبل الضغط على زر الاعتماد الإداري في الجدول.
                            </div>
                        </details>

                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>هل يمكن تسجيل قسط لشخص خارجي (غير موظف)؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                نعم، عند اختيار نوع المستفيد «خارجي» تظهر حقول إدخال الاسم ورقم الهوية والهاتف والبريد والعنوان يدوياً، مع إمكانية إضافة ضامن.
                            </div>
                        </details>

                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>ماذا يحدث عند وصول المتبقي إلى صفر؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                يتحول القسط أو السلفة تلقائياً إلى حالة «مكتمل المسدد» ويتوقف ظهوره ضمن الأقساط المفتوحة في شاشة السداد.
                            </div>
                        </details>
                    </div>
                </section>

            </main>
        @elseif($activeSub === 'rewards')
        <!-- ==========================================================================
             الصفحة المنفصلة التوضيحية: المكافآت والحوافز (Rewards)
             ========================================================================== -->

        <!-- 1. شريط الأدوات العلوي -->
        <div class="carnet-top-bar">
            <div class="carnet-title-box">
                <div class="carnet-logo-icon bg-icon-purple" style="background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%);">
                    <svg fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M11.48 3.499a.562.562 0 0 1 1.04 0l2.125 5.111a.563.563 0 0 0 .475.345l5.518.442c.499.04.701.663.321.988l-4.204 3.602a.563.563 0 0 0-.182.557l1.285 5.385a.562.562 0 0 1-.84.61l-4.725-2.885a.562.562 0 0 0-.586 0L6.982 20.54a.562.562 0 0 1-.84-.61l1.285-5.386a.562.562 0 0 0-.182-.557l-4.204-3.602a.562.562 0 0 1 .321-.988l5.518-.442a.563.563 0 0 0 .475-.345L11.48 3.5Z" />
                    </svg>
                </div>
                <div class="carnet-title-text">
                    <h1>شرح المكافآت والحوافز</h1>
                    <p>دليل تفصيلي لتسجيل المكافآت وحوافز الأداء في شاشتي الملخص السنوي والسجل التفصيلي، احتساب الساعات والدقائق، وربط المعتمد منها بمسير الرواتب.</p>
                </div>
            </div>

            <div class="carnet-actions-box">
                <input
                    type="search"
                    id="carnetSearchInput"
                    class="carnet-search-input"
                    placeholder="ابحث في دليل المكافآت والحوافز..."
                    onkeyup="filterCarnetContent()"
                >
                <button type="button" onclick="copyCarnetShareLink('rewards')" class="carnet-btn-action">
                    <span>🔗</span>
                    <span>نسخ الرابط</span>
                </button>
                <button type="button" onclick="window.print()" class="carnet-btn-action">
                    <span>🖨️</span>
                    <span>طباعة الدليل</span>
                </button>
                <a href="/employee-rewards" class="carnet-btn-action" style="background: #7c3aed; color: #ffffff; border-color: #7c3aed;">
                    <span>فتح شاشة المكافآت ⇦</span>
                </a>
            </div>
        </div>

        <!-- 2. شريط التبويبات الثانوية -->
        <nav class="carnet-secondary-tabs">
            <a href="#sec-video-rew" class="carnet-tab-link">
                <span>🎬</span>
                <span>فيديو الشرح المسجل</span>
            </a>
            <a href="#sec-concept-rew" class="carnet-tab-link">
                <span>💡</span>
                <span>فكرة المكافآت والتكامل المالي</span>
            </a>
            <a href="#sec-fields-rew" class="carnet-tab-link">
                <span>⚙️</span>
                <span>كيف تعمل الشاشة تفصيلياً (الحقول والمعادلات)</span>
            </a>
            <a href="#sec-workflow-rew" class="carnet-tab-link">
                <span>📋</span>
                <span>خطوات إنشاء واعتماد المكافأة</span>
            </a>
            <a href="#sec-tips-rew" class="carnet-tab-link">
                <span>⭐</span>
                <span>إرشادات وضوابط نظامية</span>
            </a>
            <a href="#sec-notifications-rew" class="carnet-tab-link">
                <span>🔔</span>
                <span>الإشعارات ومواعيد وصولها</span>
            </a>
            <a href="#sec-faq-rew" class="carnet-tab-link">
                <span>❓</span>
                <span>الأسئلة الشائعة</span>
            </a>
        </nav>

        <!-- 3. المحتوى المتدفق والفهرس الجانبي -->
        <div class="carnet-content-grid">

            <!-- الفهرس الجانبي الثابت -->
            <aside class="carnet-index-card">
                <div class="carnet-index-heading">
                    <span>📑</span>
                    <span>فهرس دليل المكافآت والحوافز</span>
                </div>
                <ul class="carnet-index-list">
                    <li class="carnet-index-item">
                        <a href="#sec-video-rew">
                            <span class="icon">🎬</span>
                            <span>فيديو الشرح المسجل</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-concept-rew">
                            <span class="icon">💡</span>
                            <span>فكرة الشاشة والتكامل المالي</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-fields-rew">
                            <span class="icon">⚙️</span>
                            <span>حقول نموذج المكافأة</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-workflow-rew">
                            <span class="icon">📋</span>
                            <span>دورة إنشاء واعتماد المكافأة</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-tips-rew">
                            <span class="icon">⭐</span>
                            <span>ضوابط وإرشادات</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-notifications-rew">
                            <span class="icon">🔔</span>
                            <span>الإشعارات: متى ولمن تصل؟</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-faq-rew">
                            <span class="icon">❓</span>
                            <span>الأسئلة الشائعة</span>
                        </a>
                    </li>
                </ul>
            </aside>

            <!-- المحتوى الرئيسي -->
            <main class="carnet-main-flow">
                @include('filament.pages.documentation.charts.rewards-chart')

                <!-- القسم 1: مشغل فيديو المكافآت -->
                <section id="sec-video-rew" class="carnet-searchable-section">
                    <div class="carnet-video-head">
                        <span class="carnet-play-badge" style="background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%);">▶</span>
                        <h2>مشاهدة فيديو شرح المكافآت والحوافز</h2>
                    </div>
                    <p class="carnet-video-subtitle">
                        شاهد التطبيق العملي الكامل لكيفية تسجيل المكافآت الاستثنائية وحوافز الأداء، احتساب ساعات ودقائق العمل الإضافي، واعتماد الصرف وربطه بالخزينة ومسيرات الرواتب:
                    </p>

                    <div class="carnet-video-box">
                        <video controls preload="auto" class="carnet-video-element" id="playerRewards">
                            <source src="{{ asset('videos/Rewards.mp4') }}" type="video/mp4">
                            <source src="/videos/Rewards.mp4" type="video/mp4">
                            متصفحك لا يدعم تشغيل الفيديو المباشر.
                        </video>
                        <div class="carnet-video-caption">
                            <span>📹 فيديو توضيحي مسجل: دورة المكافآت والحوافز واحتساب الساعات والربط بالرواتب</span>
                        </div>
                    </div>
                </section>

                <!-- القسم 2: فكرة وهدف شاشة المكافآت -->
                <section id="sec-concept-rew" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(124, 58, 237, 0.15); color: #7c3aed;">💡</span>
                        <h2 class="carnet-card-title">فكرة الشاشة والتكامل المالي مع الرواتب</h2>
                    </div>
                    <p class="carnet-card-text">
                        تُدار المكافآت والحوافز عبر شاشتين: <strong>ملخص المكافآت السنوي</strong> (تجميع لكل موظف بالسنة مع بطاقات المؤشرات ونافذة التفاصيل والتصدير) و<strong>السجل التفصيلي</strong> (عرض وإدارة كل مكافأة منفردة):
                    </p>
                    <div class="carnet-tips-box" style="margin-top: 14px;">
                        <div class="carnet-tip-item" style="border-color: #7c3aed;">
                            <span>🏆</span>
                            <div>
                                <strong>توثيق المكافآت والحوافز:</strong>
                                تسجيل مكافآت الموظفين مقابل الأداء المتميز أو الساعات والدقائق الإضافية، مع توثيق السبب والموقع وتاريخ المكافأة.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #7c3aed;">
                            <span>⏱️</span>
                            <div>
                                <strong>احتساب الساعات والدقائق بمعدل الساعة العادي:</strong>
                                يستخرج النظام أجر الساعة بقسمة الراتب الأساسي على 240 ساعة (بدون مضاعفة تلقائية)، وأجر الدقيقة بقسمة أجر الساعة على 60، ثم يجمع مبلغ الساعات والدقائق لصافي المكافأة.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #7c3aed;">
                            <span>🔗</span>
                            <div>
                                <strong>التكامل الدقيق مع مسيرات الرواتب:</strong>
                                يجمع مسير الراتب الشهري تلقائياً المكافآت التي حالتها <strong>معتمدة</strong> فقط والمطابقة لشهر وسنة تاريخ المكافأة، بينما تُستبعد المكافآت المصروفة والمعلقة والملغاة منعاً للازدواجية.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #7c3aed;">
                            <span>📊</span>
                            <div>
                                <strong>الحالات الأربع الفعلية:</strong>
                                تمر المكافأة بأربع حالات معتمدة: <strong>معلقة</strong>، <strong>معتمدة</strong>، <strong>مصروفة</strong>، و<strong>ملغاة</strong>.
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 3: كيف تعمل شاشة المكافآت تفصيلياً -->
                <section id="sec-fields-rew" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(124, 58, 237, 0.15); color: #7c3aed;">⚙️</span>
                        <h2 class="carnet-card-title">كيف تعمل شاشة المكافآت تفصيلياً (10 حقول وعمليات أساسية)</h2>
                    </div>

                    <div class="carnet-field-grid">

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">1. رقم المكافأة والتاريخ</span>
                                <span class="carnet-field-badge badge-calc">توليد آلي</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>يولّد النظام رقم المكافأة التسلسلي الفريد تلقائياً عند الحفظ، ويُعبأ تاريخ المكافأة بتاريخ اليوم افتراضياً ويُحدد به شهر احتسابها في الرواتب.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">2. المنشأة والموظف</span>
                                <span class="carnet-field-badge badge-sync">مزامنة تلقائية</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>اختيار المنشأة والموظف المستحق، ليُستخرج أجر الساعة تلقائياً من الراتب الأساسي للموظف مقسوماً على 240 ساعة.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">3. سبب المكافأة والموقع</span>
                                <span class="carnet-field-badge badge-req">إلزامي</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>تحديد سبب الاستحقاق بوضوح، مع حقل اختياري للموقع أو الفرع الذي تم فيه العمل أو الإنجاز.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">4. حالة المكافأة</span>
                                <span class="carnet-field-badge badge-doc">4 حالات معتمدة</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    <strong>معلقة:</strong> بانتظار المراجعة.<br>
                                    <strong>معتمدة:</strong> تدخل في مسير راتب نفس الشهر.<br>
                                    <strong>مصروفة:</strong> تم صرفها مباشرة من الخزينة.<br>
                                    <strong>ملغاة:</strong> مستبعدة من الصرف والمسير.
                                </p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">5. أجر الساعة</span>
                                <span class="carnet-field-badge badge-calc">قابل للتعديل</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>يُحسب تلقائياً بقسمة الراتب الأساسي على 240 ساعة، ويمكن تعديله يدوياً عند الحاجة ليُعاد حساب المبالغ فوراً.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">6. عدد الساعات ومبلغها</span>
                                <span class="carnet-field-badge badge-calc">معادلة آلية</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>يدعم أجزاء الساعة (بخطوة ربع ساعة)، ويُحسب مبلغ الساعات آلياً بضرب أجر الساعة في عدد الساعات.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">7. الدقائق ومبلغها</span>
                                <span class="carnet-field-badge badge-calc">معادلة آلية</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>إدخال الدقائق (من 0 إلى 59)، ليُحسب أجر الدقيقة (أجر الساعة ÷ 60) ثم مبلغ الدقائق تلقائياً.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">8. صافي المكافأة</span>
                                <span class="carnet-field-badge badge-calc">معادلة نهائية</span>
                            </div>
                            <div class="carnet-field-body">
                                <p><strong>الصافي = مبلغ الساعات + مبلغ الدقائق</strong>، وهو المبلغ النهائي الذي يُرحّل لمسير الراتب عند الاعتماد أو يُصرف من الخزينة.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">9. تاريخ الصرف وسند الخزينة</span>
                                <span class="carnet-field-badge badge-integ">ربط بالخزينة</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>عند تحويل الحالة إلى «مصروفة»، يظهر حقل تاريخ الصرف الفعلي وحقل ربط المكافأة بحركة خزينة صادرة.</p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">10. الملاحظات</span>
                                <span class="carnet-field-badge badge-opt">اختياري</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>مساحة لتوثيق أي تفاصيل إضافية أو مرجع إداري خاص بالمكافأة.</p>
                            </div>
                        </div>

                    </div>
                </section>

                <!-- القسم 4: دورة إنشاء واعتماد المكافأة -->
                <section id="sec-workflow-rew" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(124, 58, 237, 0.15); color: #7c3aed;">📋</span>
                        <h2 class="carnet-card-title">دورة إنشاء واعتماد المكافأة خطوة بخطوة</h2>
                    </div>
                    <div class="carnet-workflow-box">
                        <div class="carnet-step-card">
                            <span class="carnet-step-number" style="background: #7c3aed;">1</span>
                            <div class="carnet-step-content">
                                <h3>اختيار المنشأة والموظف وتاريخ المكافأة</h3>
                                <p>حدد المنشأة والموظف وتاريخ المكافأة وسببها، ليظهر أجر الساعة التلقائي فوراً.</p>
                            </div>
                        </div>
                        <div class="carnet-step-card">
                            <span class="carnet-step-number" style="background: #7c3aed;">2</span>
                            <div class="carnet-step-content">
                                <h3>تحديد الساعات والدقائق واحتساب الصافي</h3>
                                <p>أدخل الساعات والدقائق (وعدّل أجر الساعة إذا لزم معدل خاص) ليُحسب صافي المكافأة آلياً.</p>
                            </div>
                        </div>
                        <div class="carnet-step-card">
                            <span class="carnet-step-number" style="background: #7c3aed;">3</span>
                            <div class="carnet-step-content">
                                <h3>اعتماد المكافأة أو صرفها مباشرة</h3>
                                <p>تُحفظ المكافأة «معلقة»، وعند تغييرها إلى «معتمدة» تدخل تلقائياً في مسير راتب نفس الشهر، أو تُحوّل إلى «مصروفة» مع تاريخ الصرف وسند الخزينة.</p>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 5: إرشادات وضوابط -->
                <section id="sec-tips-rew" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(124, 58, 237, 0.15); color: #7c3aed;">⭐</span>
                        <h2 class="carnet-card-title">ضوابط وإرشادات إدارة المكافآت والحوافز</h2>
                    </div>

                    <div class="carnet-tips-box">
                        <div class="carnet-tip-item" style="border-color: #7c3aed;">
                            <span>📋</span>
                            <div>
                                <strong>توثيق السبب والتاريخ بدقة:</strong>
                                اكتب سبباً واضحاً ومحدداً لكل مكافأة، وتأكد من أن تاريخ المكافأة يقع في الشهر المطلوب إضافتها لمسيره.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #7c3aed;">
                            <span>⏱️</span>
                            <div>
                                <strong>معدل أجر الساعة الافتراضي:</strong>
                                النظام يحسب أجر الساعة بمعدل 100% (الراتب الأساسي ÷ 240)، وإذا تطلب الأمر معدلاً خاصاً (مثل 150%) فيمكن تعديل حقل أجر الساعة يدوياً.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #7c3aed;">
                            <span>🔒</span>
                            <div>
                                <strong>عدم التعديل بعد الصرف:</strong>
                                يُنصح إدارياً بعدم تعديل المكافأة بعد تحويلها إلى «مصروفة» وربطها بسند الخزينة حفاظاً على تطابق السجلات.
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 6: الإشعارات (متى تصل ولمن؟) -->
                <section id="sec-notifications-rew" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(124, 58, 237, 0.15); color: #7c3aed;">🔔</span>
                        <h2 class="carnet-card-title">الإشعارات: متى تصل ولمن تُرسل؟</h2>
                    </div>
                    <div class="carnet-tips-box">
                        <div class="carnet-tip-item" style="border-color: #64748b; background: #f8fafc; color: #334155;">
                            <span>🔕</span>
                            <div>
                                <strong>عدم وجود إشعارات تلقائية للمكافآت:</strong>
                                لا يُرسل النظام إشعارات تلقائية عند تسجيل المكافأة أو اعتمادها أو صرفها أو إلغائها؛ وتُراجع المكافآت من شاشات الملخص السنوي والسجل التفصيلي وتُجمع المعتمدة تلقائياً في مسيرات الرواتب.
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 7: الأسئلة الشائعة -->
                <section id="sec-faq-rew" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(124, 58, 237, 0.15); color: #7c3aed;">❓</span>
                        <h2 class="carnet-card-title">الأسئلة الشائعة حول المكافآت والحوافز</h2>
                    </div>

                    <div class="carnet-faq-accordion">
                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>أي حالة مكافأة تدخل في مسير الراتب الشهري؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                فقط المكافآت التي حالتها «معتمدة» والمطابقة لشهر وسنة تاريخ المكافأة. أما المعلقة والملغاة والمصروفة فلا تُجمع في المسير منعاً للصرف المزدوج.
                            </div>
                        </details>

                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>هل يمكن تعديل أجر الساعة يدوياً؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                نعم، يُحسب أجر الساعة تلقائياً بقسمة الراتب الأساسي على 240 ساعة، ويمكن تعديله يدوياً ليعيد النظام حساب مبلغ الساعات والدقائق والصافي فوراً.
                            </div>
                        </details>

                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>هل يمكن تسجيل أكثر من مكافأة لنفس الموظف في نفس الشهر؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                نعم، لا يوجد حد لعدد المكافآت في الشهر الواحد، ويجمع مسير الراتب كافة المكافآت المعتمدة للموظف في ذلك الشهر تلقائياً.
                            </div>
                        </details>
                    </div>
                </section>

            </main>
        @elseif(in_array($activeSub, ['asset-funds', 'asset_funds', 'asset-fund-vouchers', 'asset-fund-statement']))
        <!-- ==========================================================================
             الصفحة المنفصلة التوضيحية: صندوق الأصول
             شرح مبسّط موجّه لمدير النظام
             ========================================================================== -->

        <!-- 1. شريط الأدوات العلوي -->
        <div class="carnet-top-bar">
            <div class="carnet-title-box">
                <div class="carnet-logo-icon" style="background: linear-gradient(135deg, #4f46e5 0%, #4338ca 100%);">
                    <svg fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m20.25 7.5-.625 10.632a2.25 2.25 0 0 1-2.247 2.118H6.622a2.25 2.25 0 0 1-2.247-2.118L3.75 7.5M10 11.25h4M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125Z" />
                    </svg>
                </div>
                <div class="carnet-title-text">
                    <h1>شرح صندوق الأصول</h1>
                    <p>دليل مبسّط لمدير النظام: كيف تُنشئ صندوقاً، وتسجّل سندات الإيداع والسحب، وتستخرج كشف الحركة وتطبعه.</p>
                </div>
            </div>

            <div class="carnet-actions-box">
                <input
                    type="search"
                    id="carnetSearchInput"
                    class="carnet-search-input"
                    placeholder="ابحث في دليل صندوق الأصول..."
                    onkeyup="filterCarnetContent()"
                >
                <button type="button" onclick="copyCarnetShareLink('asset-funds')" class="carnet-btn-action">
                    <span>🔗</span>
                    <span>نسخ الرابط</span>
                </button>
                <button type="button" onclick="window.print()" class="carnet-btn-action">
                    <span>🖨️</span>
                    <span>طباعة الدليل</span>
                </button>
                <a href="/asset-funds" class="carnet-btn-action" style="background: #4f46e5; color: #ffffff; border-color: #4f46e5;">
                    <span>فتح شاشة الصناديق ⇦</span>
                </a>
            </div>
        </div>

        <!-- 2. شريط التبويبات الثانوية -->
        <nav class="carnet-secondary-tabs">
            <a href="#sec-video" class="carnet-tab-link">
                <span>🎬</span>
                <span>فيديو الشرح المسجل</span>
            </a>
            <a href="#sec-idea-af" class="carnet-tab-link">
                <span>💡</span>
                <span>فكرة الصندوق</span>
            </a>
            <a href="#sec-create-af" class="carnet-tab-link">
                <span>🗂️</span>
                <span>إنشاء الصندوق</span>
            </a>
            <a href="#sec-voucher-af" class="carnet-tab-link">
                <span>🧾</span>
                <span>سندات الإيداع والسحب</span>
            </a>
            <a href="#sec-statement-af" class="carnet-tab-link">
                <span>📊</span>
                <span>كشف الحركة والطباعة</span>
            </a>
            <a href="#sec-tips-af" class="carnet-tab-link">
                <span>🔐</span>
                <span>الصلاحيات والقواعد</span>
            </a>
            <a href="#sec-notifications-af" class="carnet-tab-link">
                <span>🔔</span>
                <span>الإشعارات ومواعيد وصولها</span>
            </a>
            <a href="#sec-faq-af" class="carnet-tab-link">
                <span>❓</span>
                <span>الأسئلة الشائعة</span>
            </a>
        </nav>

        <!-- 3. المحتوى والفهرس الجانبي -->
        <div class="carnet-content-grid">

            <!-- الفهرس الجانبي -->
            <aside class="carnet-index-card">
                <div class="carnet-index-heading">
                    <span>📑</span>
                    <span>فهرس دليل صندوق الأصول</span>
                </div>
                <ul class="carnet-index-list">
                    <li class="carnet-index-item">
                        <a href="#sec-video">
                            <span class="icon">🎬</span>
                            <span>فيديو الشرح المسجل</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-idea-af">
                            <span class="icon">💡</span>
                            <span>ما هو صندوق الأصول؟</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-create-af">
                            <span class="icon">🗂️</span>
                            <span>خطوات إنشاء صندوق</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-voucher-af">
                            <span class="icon">🧾</span>
                            <span>تسجيل سند إيداع أو سحب</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-statement-af">
                            <span class="icon">📊</span>
                            <span>كشف الحركة وطباعته</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-tips-af">
                            <span class="icon">🔐</span>
                            <span>الصلاحيات والقواعد المهمة</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-notifications-af">
                            <span class="icon">🔔</span>
                            <span>الإشعارات: متى ولمن تصل؟</span>
                        </a>
                    </li>
                    <li class="carnet-index-item">
                        <a href="#sec-faq-af">
                            <span class="icon">❓</span>
                            <span>الأسئلة الشائعة</span>
                        </a>
                    </li>
                </ul>
            </aside>

            <main class="carnet-main-flow">
                @include('filament.pages.documentation.charts.asset-funds-chart')

                <!-- القسم: فيديو شرح صندوق الأصول وحركة السندات -->
                <section id="sec-video" class="carnet-searchable-section">
                    <div class="carnet-video-head">
                        <span class="carnet-play-badge" style="background: linear-gradient(135deg, #4f46e5 0%, #4338ca 100%);">▶</span>
                        <h2>{{ __('documentation.finance_guide.asset_funds_video_title') }}</h2>
                    </div>
                    <p class="carnet-video-subtitle">
                        {{ __('documentation.finance_guide.asset_funds_video_desc') }}
                    </p>

                    <div class="carnet-video-box">
                        <video controls preload="metadata" class="carnet-video-element" id="playerAssetFunds">
                            <source src="{{ asset('vidoes/finance_assets.mp4') }}" type="video/mp4">
                            <source src="/vidoes/finance_assets.mp4" type="video/mp4">
                            <source src="{{ asset('videos/finance_assets.mp4') }}" type="video/mp4">
                            <source src="/videos/finance_assets.mp4" type="video/mp4">
                            <source src="{{ asset('vidoes/finance_assets') }}" type="video/mp4">
                            <source src="/vidoes/finance_assets" type="video/mp4">
                            <source src="{{ asset('videos/finance_assets') }}" type="video/mp4">
                            <source src="/videos/finance_assets" type="video/mp4">
                            <source src="{{ asset('vidoes/finance-assets.mp4') }}" type="video/mp4">
                            <source src="/vidoes/finance-assets.mp4" type="video/mp4">
                            <source src="{{ asset('videos/finance-assets.mp4') }}" type="video/mp4">
                            <source src="/videos/finance-assets.mp4" type="video/mp4">
                            متصفحك لا يدعم تشغيل الفيديو المباشر، يرجى استخدام متصفح حديث.
                        </video>
                        <div class="carnet-video-caption">
                            <span>📹 فيديو توضيحي مسجل من واقع شاشات النظام</span>
                        </div>
                    </div>
                </section>

                <!-- القسم 1: فكرة الصندوق -->
                <section id="sec-idea-af" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(79, 70, 229, 0.15); color: #4f46e5;">💡</span>
                        <h2 class="carnet-card-title">ما هو صندوق الأصول؟</h2>
                    </div>
                    <p class="carnet-card-text">
                        صندوق الأصول هو <strong>حساب مستقل داخل النظام</strong> تُحفظ فيه مبالغ ومستحقات محتجزة أو مخصصة لمشاريع ومنشآت محددة، ولا يرتبط برصيد الخزينة العامة. ويُدار عبر ثلاث شاشات متكاملة: <strong>صناديق الأصول</strong>، <strong>سندات الإيداع والسحب</strong>، و<strong>كشف حركة الصندوق</strong>:
                    </p>
                    <div class="carnet-tips-box" style="margin-top: 14px;">
                        <div class="carnet-tip-item" style="border-color: #16a34a; background: #f0fdf4; color: #14532d;">
                            <span>⬇️</span>
                            <div>
                                <strong>سند الإيداع:</strong>
                                يُسجَّل عند إضافة مبلغ إلى الصندوق (شامل الضريبة)، ويحسب النظام الضريبة وصافي ما بعد الضريبة ثم يخصم نسبة الحجز وحصة الصندوق تلقائياً.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #dc2626; background: #fef2f2; color: #7f1d1d;">
                            <span>⬆️</span>
                            <div>
                                <strong>سند السحب:</strong>
                                يُسجَّل لمصروف عام من الصندوق أو كسحب مرتبط بسند إيداع محدد، مع فحص الرصيد المتاح ومنع تجاوزه.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #4f46e5; background: #eef2ff; color: #312e81;">
                            <span>🧮</span>
                            <div>
                                <strong>تحديث الرصيد التلقائي:</strong>
                                يُحسب رصيد الصندوق تلقائياً ويتحدث فور إضافة أو تعديل أو حذف أي سند، مع وجود حماية تمنع السحب بأكبر من الرصيد المتاح.
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 2: إنشاء الصندوق -->
                <section id="sec-create-af" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(79, 70, 229, 0.15); color: #4f46e5;">🗂️</span>
                        <h2 class="carnet-card-title">خطوات إنشاء صندوق جديد</h2>
                    </div>
                    <p class="carnet-card-text" style="margin-bottom: 18px;">
                        من القائمة الجانبية افتح <strong>صناديق الأصول</strong> واضغط زر <strong>جديد</strong>، ثم أدخل البيانات التالية:
                    </p>

                    <div class="carnet-field-grid">
                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">1. رقم الصندوق واسمه</span>
                                <span class="carnet-field-badge badge-calc">توليد آلي</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>يُولّد رقم الصندوق تلقائياً بعد الحفظ، ويُدخل اسم الصندوق وتاريخ الإنشاء وحالته (نشط أو مغلق).</p>
                            </div>
                        </div>
                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">2. نسبة الضريبة الافتراضية</span>
                                <span class="carnet-field-badge badge-req">مطلوب (افتراضي 15%)</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>نسبة مئوية من 0% إلى 100% (الافتراضي 15%)، تُعبأ تلقائياً في حقل الضريبة عند إنشاء أي سند إيداع جديد لهذا الصندوق.</p>
                            </div>
                        </div>
                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">3. مدير الصندوق ومحاسبه</span>
                                <span class="carnet-field-badge badge-opt">اختياري</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>يُختاران من الموظفين السعوديين المسجلين في النظام، ويُمنحان تلقائياً صلاحية الوصول للصندوق وسنداته وكشفه.</p>
                            </div>
                        </div>
                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">4. النبذة والشروط والملاحظات</span>
                                <span class="carnet-field-badge badge-opt">اختياري</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>نصوص توضح الغرض من الصندوق وضوابط الإيداع والسحب المعتمدة عليه.</p>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 3: سندات الإيداع والسحب -->
                <section id="sec-voucher-af" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(79, 70, 229, 0.15); color: #4f46e5;">🧾</span>
                        <h2 class="carnet-card-title">تسجيل سند إيداع أو سحب</h2>
                    </div>
                    <p class="carnet-card-text" style="margin-bottom: 18px;">
                        تُسجَّل الحركات من شاشة <strong>سندات الإيداع والسحب</strong> على الصناديق النشطة فقط، وتختلف الحقول والمعادلات حسب نوع السند:
                    </p>

                    <div class="carnet-field-grid">
                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">أولاً: سند الإيداع</span>
                                <span class="carnet-field-badge badge-calc">استخراج الضريبة والاستقطاعات</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    يُحدد الصندوق والتاريخ ونوع المصدر (ربط بمنشأة أو إدخال حر) واسم المقاول ورقم الفاتورة الضريبية، ثم يُدخل <strong>المبلغ الإجمالي شامل الضريبة</strong>:<br>
                                    • <strong>فصل الضريبة:</strong> يستخرج النظام المبلغ الصافي بعد الضريبة ومبلغ الضريبة تلقائياً وفق النسبة.<br>
                                    • <strong>نسبة الحجز وحصة الصندوق:</strong> يُحسب مبلغ الحجز ومبلغ حصة الصندوق من الصافي بعد الضريبة.<br>
                                    • <strong>الصافي النهائي للسند:</strong> الصافي بعد الضريبة − مبلغ الحجز − حصة الصندوق.
                                </p>
                            </div>
                        </div>

                        <div class="carnet-field-card">
                            <div class="carnet-field-header">
                                <span class="carnet-field-code">ثانياً: سند السحب</span>
                                <span class="carnet-field-badge badge-req">فحص الرصيد المتاح</span>
                            </div>
                            <div class="carnet-field-body">
                                <p>
                                    يُحدد نوع الصرف: <strong>مصروف عام</strong> من الصندوق، أو <strong>مرتبط بسند إيداع</strong> (مع اختيار سند الإيداع المستهدف)، وسبب الصرف والمبلغ بدون ضريبة ونسبة الضريبة ليُحسب الإجمالي (المبلغ + الضريبة):<br>
                                    • <strong>حماية الرصيد:</strong> يمنع النظام برمجياً أي سحب يتجاوز الرصيد المتاح للصندوق أو الرصيد المتبقي لسند الإيداع المرتبط.
                                </p>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 4: كشف الحركة والطباعة -->
                <section id="sec-statement-af" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(79, 70, 229, 0.15); color: #4f46e5;">📊</span>
                        <h2 class="carnet-card-title">كشف حركة الصندوق وتخصيص الطباعة</h2>
                    </div>
                    <p class="carnet-card-text" style="margin-bottom: 18px;">
                        شاشة <strong>كشف حركة الصندوق</strong> تتيح اختيار الصندوق والفترة ونوع العملية (الكل / الإيداعات / السحوبات)، وتوفر:
                    </p>

                    <div class="carnet-workflow-box">
                        <div class="carnet-step-card">
                            <div class="carnet-step-number">1</div>
                            <div class="carnet-step-content">
                                <h3>7 بطاقات ملخص قابلة للاختيار</h3>
                                <p>إجمالي الإيداعات، إجمالي السحوبات، إجمالي الضريبة، إجمالي الحجز، إجمالي حصة الصندوق، صافي الرصيد، والرصيد الإجمالي؛ ويمكنك تحديد البطاقات التي تظهر في الشاشة والطباعة.</p>
                            </div>
                        </div>
                        <div class="carnet-step-card">
                            <div class="carnet-step-number">2</div>
                            <div class="carnet-step-content">
                                <h3>جدولان منفصلان وقوالب أعمدة</h3>
                                <p>يعرض الكشف جدولاً مستقلاً لسندات الإيداع وآخر لسندات السحب، مع قوالب جاهزة (الكل، الضرائب، الاستقطاعات، مخصص) لاختيار الأعمدة المطلوبة.</p>
                            </div>
                        </div>
                        <div class="carnet-step-card">
                            <div class="carnet-step-number">3</div>
                            <div class="carnet-step-content">
                                <h3>طباعة الكشف المخصص</h3>
                                <p>زر الطباعة يُخرج ملفاً عربياً جاهزاً بنفس البطاقات والأعمدة التي قمت بتحديدها للفترة المختارة.</p>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 5: الصلاحيات والقواعد -->
                <section id="sec-tips-af" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(79, 70, 229, 0.15); color: #4f46e5;">🔐</span>
                        <h2 class="carnet-card-title">الصلاحيات والقواعد المهمة</h2>
                    </div>

                    <div class="carnet-tips-box">
                        <div class="carnet-tip-item" style="border-color: #4f46e5;">
                            <span>👤</span>
                            <div>
                                <strong>صلاحيات مدير الصندوق ومحاسبه:</strong>
                                من يُعيَّن في بيانات الصندوق يدخل على صندوقه وسنداته وكشفه تلقائياً، والمالك والمشرف العام يطلعان على كافة الصناديق.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #dc2626; background: #fef2f2; color: #7f1d1d;">
                            <span>⛔</span>
                            <div>
                                <strong>منع السحب الزائد على الرصيد:</strong>
                                يرفض النظام أي سند سحب يتجاوز الرصيد الإجمالي المتاح للصندوق أو المتبقي من سند الإيداع المرتبط به.
                            </div>
                        </div>
                        <div class="carnet-tip-item" style="border-color: #dc2626; background: #fef2f2; color: #7f1d1d;">
                            <span>🗑️</span>
                            <div>
                                <strong>حماية سند الإيداع من الحذف:</strong>
                                يُمنع حذف أي سند إيداع إذا كانت هناك سندات سحب مرتبطة به حتى يتم حذف السحوبات المرتبطة أولاً.
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 6: الإشعارات (متى تصل ولمن؟) -->
                <section id="sec-notifications-af" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(79, 70, 229, 0.15); color: #4f46e5;">🔔</span>
                        <h2 class="carnet-card-title">الإشعارات: متى تصل ولمن تُرسل؟</h2>
                    </div>
                    <div class="carnet-tips-box">
                        <div class="carnet-tip-item" style="border-color: #64748b; background: #f8fafc; color: #334155;">
                            <span>🔕</span>
                            <div>
                                <strong>عدم وجود إشعارات تلقائية لصندوق الأصول:</strong>
                                لا يُرسل النظام إشعارات تلقائية عند إنشاء صندوق أصول أو تسجيل سند إيداع أو سحب، وتُتابع الحركات والأرصدة مباشرة من شاشات الصندوق وكشف الحساب.
                            </div>
                        </div>
                    </div>
                </section>

                <!-- القسم 7: الأسئلة الشائعة -->
                <section id="sec-faq-af" class="carnet-card carnet-searchable-section">
                    <div class="carnet-card-title-group">
                        <span class="carnet-card-icon-badge" style="background: rgba(79, 70, 229, 0.15); color: #4f46e5;">❓</span>
                        <h2 class="carnet-card-title">الأسئلة الشائعة</h2>
                    </div>

                    <div class="carnet-faq-accordion">
                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>هل يمنع النظام تسجيل سحب أكبر من رصيد الصندوق؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                نعم، يتحقق النظام برمجياً قبل الحفظ من أن مبلغ السحب لا يتجاوز الرصيد المتاح للصندوق، وكذلك لا يتجاوز الرصيد المتبقي من سند الإيداع في حال كان السحب مرتبطاً بإيداع محدد.
                            </div>
                        </details>

                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>هل يمكن حذف سند إيداع بعد تسجيل سحوبات عليه؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                لا، يمنع النظام حذف سند الإيداع إذا وُجدت سندات سحب مرتبطة به، ويجب حذف السحوبات المرتبطة أولاً إذا لزم الأمر.
                            </div>
                        </details>

                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>هل حركات صندوق الأصول تؤثر على الخزينة العامة؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                لا، صندوق الأصول مستقل تماماً عن الخزينة العامة ولا يُنشئ أي حركة خزينة.
                            </div>
                        </details>

                        <details class="carnet-faq-item">
                            <summary class="carnet-faq-summary">
                                <span>هل يمكن تخصيص البطاقات والأعمدة عند طباعة كشف الحساب؟</span>
                                <span>▼</span>
                            </summary>
                            <div class="carnet-faq-body">
                                نعم، في شاشة كشف حركة الصندوق يمكنك اختيار البطاقات السبع المطلوبة وتحديد قالب الأعمدة أو تخصيصها يدوياً، وتنطبق نفس الاختيارات على نسخة الطباعة.
                            </div>
                        </details>
                    </div>
                </section>

            </main>
        </div>
        @endif

    @endif

</div>

<!-- دوال التفاعل مع المحتوى والبحث المباشر ونسخ الروابط -->
<script>
    function copyCarnetShareLink(sub = 'payroll') {
        const url = window.location.origin + window.location.pathname + '?activeGroup=finance&activeSub=' + sub + '#sec-video';
        navigator.clipboard.writeText(url).then(function() {
            alert('تم نسخ رابط صفحة الشرح بنجاح!');
        }).catch(function() {
            prompt('انسخ رابط الصفحة من هنا:', url);
        });
    }

    function filterCarnetContent() {
        const query = (document.getElementById('carnetSearchInput')?.value || '').trim().toLowerCase();
        const sections = document.querySelectorAll('.carnet-searchable-section');

        sections.forEach(sec => {
            if (!query) {
                sec.style.display = '';
                return;
            }
            const text = sec.innerText.toLowerCase();
            sec.style.display = text.includes(query) ? '' : 'none';
        });
    }
</script>
