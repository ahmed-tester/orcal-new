<?php

return [
    'single' => 'Contract Category',
    'plural' => 'Offers & Contract Categories',
    'title' => 'Manage Contract Categories',
    'sections' => [
        'details_desc' => 'Define category details and the default terms & conditions template',
    ],
    'fields' => [
        'company' => 'Company (Optional)',
        'name' => 'Category Name',
        'code' => 'Category Code',
        'default_template' => 'Default Terms & Template',
        'is_active' => 'Active',
        'sort_order' => 'Sort Order',
    ],
    'helpers' => [
        'default_template' => 'Inserted automatically as terms and conditions when choosing this category on new offers or contracts.',
    ],
    'actions' => [
        'create' => 'Add Category',
        'edit' => 'Edit Category',
        'delete' => 'Delete Category',
    ],
    'placeholders' => [
        'name' => 'e.g. Construction Contract, Supply Contract...',
        'code' => 'e.g. CON-STRUCT',
        'general_to_all' => 'General for all companies',
    ],
    'quick_actions' => [
        'create_heading' => 'Add Contract Category',
        'edit_heading' => 'Edit Contract Category',
        'edit_tooltip' => 'Edit selected category',
        'select_company' => 'Select company',
        'created_notification' => 'Contract category created successfully',
        'updated_notification' => 'Contract category updated successfully',
        'not_selectable_for_offer' => 'The category was saved, but it is inactive or belongs to another company so it is not selected on this offer.',
        'invalid_company' => 'The selected company is invalid.',
        'invalid_category_for_company' => 'The selected contract category is not valid for the chosen company or is outside your authorized scope.',
        'company_change_conflicts' => 'Cannot change this category\'s company because existing offers from another company are linked to it.',
        'quotation_code_protected' => 'The default quotation category code (QUOTATION) cannot be changed.',
        'quotation_cannot_disable' => 'The default quotation category (QUOTATION) cannot be disabled.',
        'quotation_company_protected' => 'The global default quotation category (QUOTATION) cannot be restricted to a single company.',
        'quotation_cannot_delete' => 'The default quotation category (QUOTATION) cannot be deleted.',
        'category_has_offers' => 'Cannot delete this category while offers are linked to it.',
    ],
];
