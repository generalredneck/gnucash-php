<?php

return [
    // Path to the GnuCash SQLite book (see config/database.php, connection "gnucash").
    'db_path' => env('GNUCASH_DB_PATH', storage_path('gnucash/book.gnucash')),

    // Directory holding receipt attachments referenced by the "assoc_uri" slot.
    // CSV import: uploaded files and saved settings live here (never in the book, never committed).
    'import_dir' => env('GNUCASH_IMPORT_DIR', storage_path('app/private/import')),
    'import_max_kb' => (int) env('GNUCASH_IMPORT_MAX_KB', 5120),
    'import_max_rows' => (int) env('GNUCASH_IMPORT_MAX_ROWS', 2000),
    // How many days a bank may post a transaction before or after the date you recorded it, when matching.
    'import_match_days' => (int) env('GNUCASH_IMPORT_MATCH_DAYS', 4),

    'receipts_path' => env('GNUCASH_RECEIPTS_PATH', storage_path('gnucash/receipts')),

    // Master switch for every write. Set GNUCASH_WRITABLE=false to make the app strictly read-only.
    // Largest receipt file accepted (KB). PHP's own upload limits (see compose.yaml) must be at least this high.
    'receipt_max_kb' => (int) env('GNUCASH_RECEIPT_MAX_KB', 15360),

    'writable' => (bool) env('GNUCASH_WRITABLE', true),

    // Snapshots taken (via SQLite VACUUM INTO) before a write session.
    'backup_dir' => env('GNUCASH_BACKUP_DIR', storage_path('gnucash/backups')),
    'backup_min_interval_minutes' => (int) env('GNUCASH_BACKUP_INTERVAL', 10),
    'backup_keep' => (int) env('GNUCASH_BACKUP_KEEP', 40),

    // Tables/columns the app reads. SchemaGuard fails fast if any are missing.
    // (We check structure rather than exact table versions: GnuCash 4.x/5.x
    // write newer version numbers than piecash's 3.0 list.)
    'required_schema' => [
        'books' => ['guid', 'root_account_guid', 'root_template_guid'],
        'accounts' => ['guid', 'name', 'account_type', 'commodity_guid', 'parent_guid', 'code', 'description', 'hidden', 'placeholder', 'commodity_scu'],
        'transactions' => ['guid', 'currency_guid', 'num', 'post_date', 'enter_date', 'description'],
        'splits' => ['guid', 'tx_guid', 'account_guid', 'memo', 'action', 'reconcile_state', 'reconcile_date', 'value_num', 'value_denom', 'quantity_num', 'quantity_denom'],
        'commodities' => ['guid', 'namespace', 'mnemonic', 'fraction'],
        'slots' => ['obj_guid', 'name', 'slot_type', 'string_val'],
        'gnclock' => ['hostname', 'pid'],
        'versions' => ['table_name', 'table_version'],
    ],
];
