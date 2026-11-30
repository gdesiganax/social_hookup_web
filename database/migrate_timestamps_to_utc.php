<?php
/**
 * One-time conversion of stored DATETIME values to UTC.
 *
 * Before this release the database connection used the database server's own
 * time zone, so NOW() / CURRENT_TIMESTAMP wrote server-local time (on a US
 * host that is 5-6 hours behind Nigeria). The app now stores and compares UTC
 * (app/Database.php sets time_zone = '+00:00') and converts for display.
 * This script converts the existing rows once, keeping every moment exact
 * (daylight saving included, because MariaDB/MySQL converts each value with
 * the server zone's own rules).
 *
 * Usage (from the project root, right after uploading the new code):
 *   php database/migrate_timestamps_to_utc.php            # dry run: shows what would change
 *   php database/migrate_timestamps_to_utc.php --apply    # converts, once
 *   php database/migrate_timestamps_to_utc.php --apply --from=+01:00
 *       (only if the old server time zone must be given explicitly)
 *
 * It records the run in settings (timestamps_utc_migrated_at) and refuses to
 * run twice, so values can never be shifted two times.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

$apply = in_array('--apply', $argv, true);
$from = null;
foreach ($argv as $arg) {
    if (strpos($arg, '--from=') === 0) {
        $from = substr($arg, 7);
    }
}

$pdo = db();
$marker = 'timestamps_utc_migrated_at';

$done = get_setting($marker, '');
if ($done !== '') {
    fwrite(STDOUT, "Already converted to UTC on {$done} (UTC). Nothing to do.\n");
    exit(0);
}

// The zone the old connections used: the server's global time zone.
if ($from === null) {
    $from = (string) $pdo->query('SELECT @@global.time_zone')->fetchColumn();
}
$check = $pdo->prepare("SELECT CONVERT_TZ('2026-01-15 12:00:00', :from, '+00:00') AS winter,
                               CONVERT_TZ('2026-07-15 12:00:00', :from2, '+00:00') AS summer,
                               @@system_time_zone AS system_zone");
$check->execute(['from' => $from, 'from2' => $from]);
$probe = $check->fetch();
if (!$probe || $probe['winter'] === null) {
    fwrite(STDERR, "Cannot convert from time zone '{$from}' (time zone tables missing?). Re-run with --from=+HH:MM.\n");
    exit(1);
}
fwrite(STDOUT, "Old time zone: {$from} (system: {$probe['system_zone']}). 2026-01-15 12:00:00 becomes {$probe['winter']} UTC, "
    . "2026-07-15 12:00:00 becomes {$probe['summer']} UTC.\n");

$columns = $pdo->query(
    "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE = 'datetime'
     ORDER BY TABLE_NAME, ORDINAL_POSITION"
)->fetchAll();
$byTable = [];
foreach ($columns as $column) {
    $byTable[$column['TABLE_NAME']][] = $column['COLUMN_NAME'];
}

if (!$apply) {
    foreach ($byTable as $table => $cols) {
        $rows = (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
        fwrite(STDOUT, sprintf("  %-28s %6d rows: %s\n", $table, $rows, implode(', ', $cols)));
    }
    fwrite(STDOUT, "Dry run only. Run again with --apply to convert.\n");
    exit(0);
}

$pdo->beginTransaction();
try {
    $total = 0;
    foreach ($byTable as $table => $cols) {
        // All DATETIME columns of a table in one UPDATE, so "ON UPDATE
        // CURRENT_TIMESTAMP" columns are converted instead of reset.
        $sets = [];
        $params = [];
        foreach ($cols as $i => $col) {
            $sets[] = sprintf(
                "`%1\$s` = IF(`%1\$s` IS NULL OR `%1\$s` < '1970-01-02', `%1\$s`, CONVERT_TZ(`%1\$s`, :f%2\$d, '+00:00'))",
                $col,
                $i
            );
            $params['f' . $i] = $from;
        }
        $stmt = $pdo->prepare('UPDATE `' . $table . '` SET ' . implode(', ', $sets));
        $stmt->execute($params);
        $total += $stmt->rowCount();
        fwrite(STDOUT, sprintf("  %-28s %6d rows converted\n", $table, $stmt->rowCount()));
    }
    set_setting($marker, db_now());
    $pdo->commit();
    fwrite(STDOUT, "Done: {$total} rows converted to UTC.\n");
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'Failed, nothing was changed: ' . $e->getMessage() . "\n");
    exit(1);
}
