<?php
// Run against a restored backup first. Without --apply, print the migration plan.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
if (count($argv) > 2 || (isset($argv[1]) && $argv[1] !== '--apply')) {
    fwrite(STDERR, "Usage: php migrations/2026-utf8mb4.php [--apply]\n");
    exit(2);
}
$apply = isset($argv[1]);
require __DIR__ . '/../include/secrets.php';
require __DIR__ . '/../include/secrets.local.php';
require __DIR__ . '/../include/db.php';

if (!db_connect($mysql_host, $mysql_user, $mysql_pass, $mysql_db)) {
    fwrite(STDERR, "Database unavailable.\n");
    exit(1);
}

function migration_query($sql) {
    $result = db_query($sql);
    if ($result === false)
        throw new RuntimeException(db_error());
    return $result;
}

function migration_identifier($name) {
    return '`' . str_replace('`', '``', $name) . '`';
}

// In the binary staging column, a completed batch is already valid UTF-8.
// An interrupted run can rescan it without converting those names twice.
function normalize_metainfo_names($table, $field) {
    $lastId = -1;
    do {
        $rows = migration_query("SELECT id, `$field` FROM `$table` WHERE id > $lastId ORDER BY id LIMIT 1000");
        $convert = [];
        while ([$id, $name] = $rows->fetch_row()) {
            $lastId = (int) $id;
            if (!mb_check_encoding($name, 'UTF-8'))
                $convert[] = $lastId;
        }
        if ($convert) {
            $ids = implode(',', $convert);
            migration_query("UPDATE `$table` SET `$field` = CONVERT(CONVERT(`$field` USING cp1251) USING utf8mb4)
                             WHERE id IN ($ids)");
        }
    } while ($rows->num_rows === 1000);
}

try {
    if ($apply) {
        // The connection releases the lock on exit, including after a failed DDL.
        $lock = migration_query("SELECT GET_LOCK(CONCAT('tbdev-utf8-', MD5(DATABASE())), 0)")->fetch_row();
        if ((int) $lock[0] !== 1)
            throw new RuntimeException('Another UTF-8 migration is running on this database.');
        if (!function_exists('mb_check_encoding'))
            throw new RuntimeException('The migration requires the mbstring extension.');
    }
    migration_query("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
    $schema = file_get_contents(__DIR__ . '/../install/database.sql');
    if ($schema === false || !preg_match_all('/^CREATE TABLE `([^`]+)`/m', $schema, $matches))
        throw new RuntimeException('Cannot read the TBDev table list from install/database.sql.');
    $knownTables = array_flip($matches[1]);
    $plan = [];

    // Preserve identifiers and salts as bytes before converting surrounding text.
    foreach (['peers' => ['peer_id'], 'users' => ['secret', 'editsecret']] as $table => $fields) {
        foreach ($fields as $field) {
            $column = migration_query("SHOW COLUMNS FROM `$table` WHERE Field='$field'")->fetch_assoc();
            if (($column['Type'] ?? '') === 'varbinary(20)')
                continue;
            if (($column['Type'] ?? '') !== 'varchar(20)' || $column['Null'] !== 'NO' ||
                !in_array($column['Default'], ['', "''"], true))
                throw new RuntimeException("Unexpected schema for $table.$field.");
            if (migration_query("SELECT 1 FROM `$table` WHERE OCTET_LENGTH(`$field`) > 20 LIMIT 1")->num_rows)
                throw new RuntimeException("$table.$field contains a value longer than 20 bytes.");
            $plan[] = "ALTER TABLE `$table` MODIFY `$field` VARBINARY(20) NOT NULL DEFAULT ''";
        }
    }

    $charset = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
    // Legacy uploads copied these names directly from the binary metainfo.
    foreach (['files' => 'filename', 'torrents' => 'save_as'] as $table => $field) {
        $column = migration_query("SHOW FULL COLUMNS FROM `$table` WHERE Field='$field'")->fetch_assoc();
        if (!$column)
            throw new RuntimeException("Missing $table.$field.");
        if (str_starts_with($column['Collation'] ?? '', 'cp1251_')) {
            if ($column['Type'] !== 'varchar(255)' || $column['Null'] !== 'NO' ||
                !in_array($column['Default'], ['', "''"], true))
                throw new RuntimeException("Unexpected schema for $table.$field.");
            $plan[] = "ALTER TABLE `$table` MODIFY `$field` VARBINARY(1020) NOT NULL DEFAULT ''";
        } elseif ($column['Type'] !== 'varbinary(1020)') {
            continue;
        }
        $plan[] = [$table, $field];
        $plan[] = "ALTER TABLE `$table` MODIFY `$field` VARCHAR(255) $charset NOT NULL DEFAULT ''";
    }

    $tables = migration_query("SELECT t.TABLE_NAME, t.TABLE_COLLATION,
        EXISTS (SELECT 1 FROM information_schema.COLUMNS c
                WHERE c.TABLE_SCHEMA=t.TABLE_SCHEMA AND c.TABLE_NAME=t.TABLE_NAME
                  AND c.COLLATION_NAME <> 'utf8mb4_unicode_ci') AS needs_conversion
        FROM information_schema.TABLES t
        WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_TYPE='BASE TABLE' ORDER BY t.TABLE_NAME");
    foreach ($tables->fetch_all() as [$table, $collation, $needsConversion]) {
        if (!isset($knownTables[$table]))
            continue;
        if ($table === 'torrents' || $table === 'torrents_scrape') {
            $hash = migration_query("SHOW COLUMNS FROM `$table` WHERE Field='info_hash'")->fetch_assoc();
            if (($hash['Type'] ?? '') !== 'varbinary(40)')
                throw new RuntimeException("Unexpected schema for $table.info_hash.");
        }
        if ($needsConversion || $collation !== 'utf8mb4_unicode_ci')
            $plan[] = 'ALTER TABLE ' . migration_identifier($table) . ' CONVERT TO ' . $charset;
    }
    $db = migration_query("SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA
                           WHERE SCHEMA_NAME=DATABASE()")->fetch_row();
    if ($db[0] !== 'utf8mb4_unicode_ci')
        $plan[] = 'ALTER DATABASE ' . migration_identifier($mysql_db) . ' ' . $charset;
    if (!$plan)
        echo "No changes required.\n";

    foreach ($plan as $step) {
        if (is_array($step)) {
            [$table, $field] = $step;
            echo "-- Preserve UTF-8 names and convert remaining CP1251 names in $table.$field.\n";
            if ($apply)
                normalize_metainfo_names($table, $field);
        } else {
            echo $step, ";\n";
            if ($apply)
                migration_query($step);
        }
    }
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
