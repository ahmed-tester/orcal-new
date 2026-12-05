<?php

return [
    'single' => 'Customer',
    'plural' => 'Customers',
    'actions' => [
        'create' => 'Add Customer',
        'created' => 'Customer added successfully',
        'edit' => 'Edit Customer',
        'edit_shared_description' => 'Note: Updating these details modifies the main customer profile across the system and will appear on all linked invoices, offers, and vouchers when viewed or reprinted.',
        'updated' => 'Customer updated successfully',
    ],
    'sections' => [
        'basic_info' => 'Basic Customer Information',
        'basic_info_desc' => 'Define customer type (individual/company), name and identification data',
        'contact_info' => 'Contact & Address Information',
        'contact_info_desc' => 'Phone, email and national address',
    ],
    'fields' => [
        'customer_type' => 'Customer Type',
        'name' => 'Name',
        'national_id' => 'National ID / Iqama',
        'cr_number' => 'Commercial Registration No.',
        'tax_number' => 'Tax Number',
        'phone' => 'Phone / Mobile',
        'email' => 'Email',
        'address' => 'Address',
        'city' => 'City',
        'status' => 'Status',
        'notes' => 'Additional Notes',
    ],
    'types' => [
        'individual' => 'Individual',
        'company' => 'Company',
        'establishment' => 'Establishment',
        'government' => 'Government Entity',
        'other' => 'Other',
    ],
    'statuses' => [
        'active' => 'Active',
        'inactive' => 'Inactive',
    ],
];
