<?php
/**
 * Database setup for the hosted site (Supabase PostgreSQL).
 * Loads database/packe.sql ONLY if the Packe tables are not there yet, all in one transaction:
 * either everything is created or nothing is. It never changes or deletes existing data.
 */
require_once __DIR__ . '/core/db_class.php';
header('Content-Type: text/plain; charset=utf-8');

try {
    $c = Database::open();
    $count = "SELECT COUNT(*) FROM information_schema.tables
              WHERE table_schema = 'public' AND table_name IN ('customers', 'social_logins', 'categories', 'products',
                    'customizations', 'cart', 'orders', 'order_items', 'payments', 'deliveries', 'subscriptions')";
    $tables = (int) $c->query($count)->fetchColumn();
    if ($tables === 11) {
        exit('Already set up: nothing needed changing.');
    }
    if ($tables > 0) {
        exit("Setup stopped: only $tables of the 11 Packe tables exist. Nothing was changed; check the database in Supabase.");
    }

    $c->beginTransaction();
    $c->exec(file_get_contents(__DIR__ . '/database/packe.sql'));
    $c->commit();

    $tables = (int) $c->query($count)->fetchColumn();
    $products = (int) $c->query('SELECT COUNT(*) FROM products')->fetchColumn();
    echo "Done: created $tables tables and $products starter products. Open the home page to start.";
} catch (Throwable $e) {
    if (isset($c) && $c->inTransaction()) {
        $c->rollBack();
    }
    error_log('Setup failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Setup failed (error ' . $e->getCode() . '). Check the database settings in Render and try again.');
}
