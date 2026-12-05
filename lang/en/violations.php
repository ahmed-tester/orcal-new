<?php

return [
    // ====================================================
    // Violations and Payments Summary
    // ====================================================
    'summary' => [
        'title' => 'Violations and Payments Summary',
        'create_violation' => 'Register Violation',
        'detailed' => 'Detailed Violations Register',
        'companies' => 'Registered Companies',
        'companies_unit' => 'company',
        'company' => 'Company',
        'commercial_registration' => 'Commercial Registration',
        'violation_count' => 'Violations Count',
        'violations_unit' => 'violations registered',
        'total_sum' => 'Total Violations',
        'paid_sum' => 'Recorded Payments',
        'remaining_sum' => 'Outstanding Balance',
        'overdue_sum' => 'Overdue / Execution',
        'currency' => 'SAR',
        'currency_sar' => 'SAR',
        'no_company' => 'No company',
        'filter_title' => 'Filter and search violations',
        'search_placeholder' => 'Search by violation number, external ref, authority, or company...',
        'date_from' => 'Violation date from',
        'date_to' => 'Violation date to',
        'open' => 'Outstanding',
        'empty' => 'No violations match the filters.',
        'statement' => 'Company Violations Statement',
        'no_transactions' => 'No payment transactions recorded for this violation.',
        'pay_violation' => 'Record Payment',
        'print_summary' => 'Print Summary',
        'print_statement' => 'Print Company Statement',
        'export' => 'Export CSV',
        'export_excel' => 'Export Excel',
        'print' => 'Print',
        'close' => 'Close',
        'print_date' => 'Print Date',
        'total' => 'Total',
        'violations_records' => 'Violations Register',
        'transactions_records' => 'Payment Transactions',
        'category' => 'Category',
        'type' => 'Type',
        'all_categories' => 'All Categories',
        'all_types' => 'All Types',
        'all_stages' => 'All Stages',
    ],

    // ====================================================
    // Violation Categories
    // ====================================================
    'categories' => [
        'single' => 'Violation Category',
        'plural' => 'Violation Categories & Classifications',
        'sections' => [
            'category_info' => 'Category Information',
            'category_info_desc' => 'Category name, description and status',
        ],
        'fields' => [
            'name' => 'Category Name (Arabic)',
            'name_en' => 'Category Name (English)',
            'description' => 'Description',
            'icon' => 'Icon',
            'is_active' => 'Active',
            'sort_order' => 'Sort Order',
            'types_count' => 'Types Count',
        ],
        'placeholders' => [
            'name' => 'e.g. Administrative Violations',
            'name_en' => 'e.g. Administrative Violations',
            'description' => 'Brief description of this category...',
        ],
        'table_heading' => 'Violation Categories — :count categories',
    ],

    // ====================================================
    // Violation Types
    // ====================================================
    'types' => [
        'single' => 'Violation Type',
        'plural' => 'Violation Types & Names',
        'sections' => [
            'type_info' => 'Violation Type Information',
            'type_info_desc' => 'Parent category, name and description',
        ],
        'fields' => [
            'category' => 'Category',
            'name' => 'Type Name (Arabic)',
            'name_en' => 'Type Name (English)',
            'description' => 'Description',
            'is_active' => 'Active',
            'sort_order' => 'Sort Order',
        ],
        'placeholders' => [
            'name' => 'e.g. Warning / Corrective / Financial',
            'name_en' => 'e.g. Warning / Corrective / Financial',
            'description' => 'Brief description of this type...',
        ],
        'table_heading' => 'Violation Types — :count types',
    ],

    // ====================================================
    // Violations
    // ====================================================
    'violations' => [
        'single' => 'Violation',
        'plural' => 'Violations Register',
        'sections' => [
            'company_info' => 'Company Information',
            'company_info_desc' => 'Select the company and its data will be fetched automatically',
            'violation_info' => 'Violation Details',
            'violation_info_desc' => 'Category, type, number, date, issuing authority and amount',
            'stages' => 'Violation Stages & Periods',
            'stages_desc' => 'Auto-calculated from violation date, can be modified',
            'payment' => 'Payment Status',
            'payment_desc' => 'Payment status, paid and remaining amounts',
        ],
        'fields' => [
            'violation_number' => 'Violation No. (Auto)',
            'company' => 'Company / Entity',
            'commercial_registration' => 'Commercial Registration No.',
            'company_phone' => 'Company Phone',
            'company_address' => 'Company Address',
            'category' => 'Violation Category',
            'type' => 'Violation Type',
            'external_violation_number' => 'External Violation Number',
            'violation_date' => 'Violation Date',
            'issuing_authority' => 'Issuing Authority',
            'violation_amount' => 'Violation Amount (SAR)',
            'description' => 'Description',
            'attachment' => 'Attachment',
            'correction_deadline' => 'Correction Period (14 days)',
            'objection_deadline' => 'Objection Period (60 days)',
            'grace_deadline' => 'Grace Period (90 days)',
            'legal_deadline' => 'Legal Deadline',
            'admin_execution_date' => 'Admin Execution Date',
            'stage' => 'Current Stage',
            'payment_status' => 'Payment Status',
            'paid_amount' => 'Paid Amount (SAR)',
            'remaining_amount' => 'Remaining Amount (SAR)',
            'closure_date' => 'Closure Date',
            'recorded_by' => 'Recorded By',
            'notes' => 'Notes',
        ],
        'placeholders' => [
            'auto_number' => 'Auto (e.g. VIO-C1-0001)',
            'external_number' => 'Violation number from issuing authority',
            'issuing_authority' => 'e.g. Municipality / Ministry of Labor / GOSI...',
            'description' => 'Violation details and description...',
            'notes' => 'Additional notes...',
        ],
        'filters' => [
            'search_placeholder' => 'Search by violation number, external number, issuing authority, company, or description...',
            'all_categories' => 'All Categories',
            'all_types' => 'All Types',
            'all_payment_statuses' => 'All Payment Statuses',
        ],
        'helpers' => [
            'correction_deadline' => 'Auto-calculated = Violation date + 14 days',
            'objection_deadline' => 'Auto-calculated = Violation date + 60 days',
            'grace_deadline' => 'Auto-calculated = Violation date + 90 days',
            'legal_deadline' => 'Alert when exceeding 60 days',
            'remaining_amount' => 'Remaining = Total Amount − Paid Amount',
        ],
        'table_heading' => 'Violations Register — :count violations',
        'actions' => [
            'export_pdf' => 'Export Violations PDF 🖨️',
        ],
    ],

    // ====================================================
    // Violation Stages
    // ====================================================
    'stages' => [
        'correction' => 'Correction Period (14 days)',
        'objection' => 'Objection Period (60 days)',
        'grace' => 'Grace Period (90 days)',
        'legal' => 'Legal Deadline',
        'admin_execution' => 'Administrative Execution',
        'suspended' => 'Payment Due / Suspended',
    ],

    // ====================================================
    // Payment Statuses
    // ====================================================
    'payment_statuses' => [
        'unpaid' => 'Unpaid',
        'pending' => 'Active — Pending Payment',
        'partial' => 'Active — Partial Payment',
        'paid' => 'Closed — Fully Paid',
    ],

    // ====================================================
    // Violation Treasury (Transactions)
    // ====================================================
    'transactions' => [
        'single' => 'Violation Fund Transaction',
        'plural' => 'Violations Collection Fund',
        'sections' => [
            'transaction_info' => 'Transaction Details',
            'transaction_info_desc' => 'Receipt or disbursement voucher for violation amounts with fund balance update',
        ],
        'fields' => [
            'voucher_number' => 'Voucher No. (Auto)',
            'transaction_date' => 'Transaction Date',
            'company' => 'Company / Entity',
            'link_type' => 'Violation Linkage',
            'link_types' => [
                'single' => 'Link to Specific Violation',
                'multiple' => 'Select Multiple Violations',
                'unlinked' => 'Free (Fund Reserve)',
                'unlinked_outgoing' => 'Free (Unlinked)',
            ],
            'selected_violations' => 'Violations to Pay / Link',
            'select_company_first' => 'Please select a company first to view its violations.',
            'unlinked_note' => 'Free receipt voucher not linked to any specific violation — the amount will be recorded as a reserve balance for the company\'s violations fund.',
            'unlinked_outgoing_note' => 'Free disbursement voucher not linked to any specific violation — the amount will be deducted from the company\'s violations fund balance.',
            'multiple_amount_hint' => 'Amount is calculated automatically from total selected violations',
            'remaining_badge' => 'Remaining: :amount SAR',
            'multiple_badge' => 'Multiple Violations (:count)',
            'unlinked_section_title' => 'Free Vouchers (Unlinked)',
            'reserve_deposit' => 'Reserve deposit',
            'reserve_fund' => 'Violations fund reserve',
            'errors' => [
                'multiple_amount_mismatch' => 'Voucher amount does not match the actual remaining total of selected violations (:expected SAR). Please refresh the selection and try again.',
                'legacy_multiple_edit_blocked' => 'Cannot modify the amount or linked violations of this legacy multiple-violation voucher because per-violation payment distribution is unavailable; only description or date can be edited.',
            ],
            'violation' => 'Linked Violation',
            'transaction_type' => 'Voucher Type',
            'amount' => 'Amount (SAR)',
            'description' => 'Statement / Description',
            'executed_by' => 'Executed By',
            'balance_after' => 'Fund Balance After (Auto)',
        ],
        'placeholders' => [
            'auto_voucher' => 'Auto (e.g. VT-C1-0001)',
            'description' => 'Transaction statement and details...',
        ],
        'table_heading' => 'Violation Fund Transactions — :count transactions',
        'stats' => [
            'total_collected' => 'Total Collected',
            'total_collected_desc' => 'All receipt vouchers',
            'total_disbursed' => 'Total Disbursed',
            'total_disbursed_desc' => 'All payment & settlement vouchers',
            'current_balance' => 'Current Fund Balance',
            'current_balance_desc' => 'Collected − Disbursed',
            'pending_violations' => 'Pending Violations',
            'pending_violations_desc' => 'Violations not fully paid',
            'unit' => 'SAR',
        ],
        'reports' => [
            'title' => 'Violation Fund Reports',
            'all' => 'All',
            'by_company' => 'By Company',
            'by_period' => 'By Period',
        ],
        'actions' => [
            'print_voucher' => 'Print Voucher PDF',
        ],
        'export_statement_modal' => [
            'btn_label' => 'Export Fund Statement PDF 📑',
            'heading' => 'Export Violation Fund Statement',
            'description' => 'Select company, statement type, and date range to export the statement as PDF.',
            'submit_label' => 'Generate Statement',
            'company_label' => 'Company / Entity',
            'all_companies' => 'All Companies (All)',
            'type_label' => 'Statement Type',
            'type_all' => 'All (Receipts & Disbursements)',
            'type_incoming' => 'Collections Only (Receipts)',
            'type_outgoing' => 'Fund Disbursements Only',
            'from_date' => 'From Date',
            'to_date' => 'To Date',
        ],
    ],

    // ====================================================
    // Transaction Types
    // ====================================================
    'transaction_types' => [
        'incoming' => 'Receipt Voucher (Add to Fund)',
        'outgoing' => 'Disbursement Voucher (Pay Authority)',
    ],

    // ====================================================
    // Violation Regulations
    // ====================================================
    'regulations' => [
        'single' => 'Regulation / Policy',
        'plural' => 'Violations Regulations & Policies',
        'sections' => [
            'regulation_info' => 'Regulation Information',
            'regulation_info_desc' => 'Title and explanatory content',
        ],
        'fields' => [
            'title' => 'Title (Arabic)',
            'title_en' => 'Title (English)',
            'content' => 'Content & Explanation',
            'content_en' => 'Content (English)',
            'sort_order' => 'Sort Order',
            'is_active' => 'Active',
        ],
        'placeholders' => [
            'title' => 'Regulation or policy title',
            'content' => 'Write regulation details and explanation here...',
        ],
        'table_heading' => 'Violations Regulations — :count regulations',
    ],

    // ====================================================
    // Notifications
    // ====================================================
    'notifications' => [
        'legal_deadline_warning_title' => 'Warning: Legal Deadline Exceeded',
        'legal_deadline_warning_body' => 'Violation :number for :company has exceeded 60 days of the legal deadline',
        'admin_execution_title' => 'Alert: Administrative Execution Stage',
        'admin_execution_body' => 'Violation :number has entered administrative execution stage',
        'suspended_title' => 'Alert: Payment Due / Suspended',
        'suspended_body' => 'Violation :number for :company is now payment due',
        'stage_expiring_title' => 'Alert: Stage Expiring Soon',
        'stage_expiring_body' => 'Violation :number — :stage expires in :days days',
    ],
    'import' => [
        'unauthorized_company' => 'You are not authorized to add violations to the selected company.',
    ],
    'quick_actions' => [
        'create_category_heading' => 'Add Violation Category',
        'edit_category_heading' => 'Edit Violation Category',
        'edit_category_tooltip' => 'Edit selected category',
        'category_created_notification' => 'Violation category created successfully',
        'category_updated_notification' => 'Violation category updated successfully',
        'choose_active_category' => 'The category was saved as inactive. Please choose an active category to continue.',
        'create_type_heading' => 'Add Violation Type',
        'edit_type_heading' => 'Edit Violation Type',
        'edit_type_tooltip' => 'Edit selected type',
        'type_created_notification' => 'Violation type created successfully',
        'type_updated_notification' => 'Violation type updated successfully',
        'choose_active_type' => 'The type was saved as inactive. Please choose an active type to continue.',
        'select_category_first' => 'Please select a violation category before adding a new type.',
        'type_category_mismatch' => 'The selected violation type does not belong to the chosen category.',
        'type_category_in_use' => 'The category cannot be changed while this type is linked to recorded violations.',
    ],
];
