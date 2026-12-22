<?php

return [
    'max_bytes' => (int) env('TENANT_DATABASE_MAX_MB', 100) * 1024 * 1024,
    'max_rows' => (int) env('TENANT_DATABASE_MAX_ROWS', 500000),
    'disk' => 'local',
    'chunk_rows' => 1000,
    'queue_connection' => 'tenant-database-exports',
    'queue' => 'database-transfers',
    // Platform history is retained independently of a business database restore.
    'excluded' => ['tenant_data_purges', 'tenant_database_backups', 'tenant_database_exports'],
    'references' => ['permissions', 'menu_items', 'cities', 'districts', 'provinces', 'currencies', 'locales', 'tracking_modes', 'grn_statuses', 'return_grn_statuses'],
    'json_ids' => [
        'stock_transfers' => ['serial_ids' => 'product_serials'],
    ],
    'implicit_foreign_keys' => [
        'delivery_addresses.city_id' => 'cities',
        'loyalty_earn_rules.created_by' => 'users',
        'loyalty_earn_rules.updated_by' => 'users',
    ],
    'natural_identifiers' => [
        'employees.employee_id', 'sales_reps.employee_id', 'passkeys.credential_id',
        'serial_repair_history.repaired_by',
        // Immutable evidence for retired tables, not a live relationship.
        'income_statement_rollback_archive.source_id',
    ],
    'polymorphic' => [
        'audit_logs' => ['type' => 'subject_type', 'id' => 'subject_id'],
        'loyalty_point_transactions' => ['type' => 'reference_type', 'id' => 'reference_id'],
        'loyalty_earn_rules' => ['type' => 'scope_type', 'id' => 'scope_id'],
    ],
    'file_columns' => ['image_url', 'profile_image', 'branding_logo_url', 'invoice_business_logo', 'pos_customer_display_media_url', 'file_path', 'attachment_path'],
];
