<?php
/**
 * Changes participants' badge IDs everywhere they're used in the PlanZ database.
 *
 * For example, when participants were created inside PlanZ and need to take the badge IDs that a
 * registration system (such as ConReg, through OIDC sign-in) will use for them.
 *
 * Usage (from the PlanZ base directory):
 *   php scripts/change_badgeid.php OLD NEW [OLD NEW ...]          dry run: shows what would change
 *   php scripts/change_badgeid.php --sql OLD NEW [OLD NEW ...]    prints the SQL, without running it
 *   php scripts/change_badgeid.php --apply OLD NEW [OLD NEW ...]  makes the changes
 * Instead of pairs on the command line, --file=mapping.csv reads one "OLD,NEW" pair per line.
 *
 * How it works: the foreign keys to Participants.badgeid are all ON UPDATE RESTRICT, so the
 * Participants row can't simply be updated. For each pair it copies the Participants row under the
 * new badge ID, moves every row that refers to the old badge ID across to the new one, then deletes
 * the old Participants row. Foreign key checks stay on throughout, and with --apply everything
 * runs in one transaction, so either all pairs change or none do.
 *
 * The columns to change are read from the live database: every foreign key that references
 * Participants.badgeid, plus the columns below that hold badge IDs without a foreign key. If the
 * database has a badge ID column this script doesn't know about, it stops rather than leave it
 * behind.
 *
 * Take a database backup before using --apply. Anyone signed in as a changed participant has to
 * sign in again afterwards.
 */

// Columns that hold a badge ID but have no foreign key to Participants. Changed if they exist.
const EXTRA_COLUMNS = [
    ['CongoDump', 'badgeid'],
    ['ParticipantSurveyAnswers', 'updatedby'],
    ['ParticipantPasswordResetRequests', 'badgeidentered'],
    ['PreviousParticipants', 'badgeid'],
];

// Columns whose names look like badge IDs but which are deliberately left alone.
const SKIPPED_COLUMNS = [
    'CongoDump.alternatebadgeid' => "the registration system's own alternate ID, not a PlanZ badge ID",
    'Participants.badgeid' => 'handled by copying the row',
    'Permissions.badgeid' => 'an int column for per-badge permissions; checked and reported separately',
];

function fail(string $message): void {
    fwrite(STDERR, "Error: $message\n");
    exit(1);
}

function usage(): void {
    fwrite(STDERR, "Usage: php scripts/change_badgeid.php [--apply | --sql] [--file=mapping.csv] OLD NEW [OLD NEW ...]\n");
    exit(1);
}

function qi(string $identifier): string {
    return '`' . str_replace('`', '``', $identifier) . '`';
}

// ---- Arguments ----

$mode = 'dry-run';
$pairs = [];
$values = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--apply' || $arg === '--sql') {
        $mode = substr($arg, 2);
    } elseif (strpos($arg, '--file=') === 0) {
        $file = substr($arg, 7);
        if (!is_readable($file)) {
            fail("can't read $file");
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $lineNo => $line) {
            if (trim($line) === '' || $line[0] === '#') {
                continue;
            }
            $cells = array_map('trim', str_getcsv($line));
            if (count($cells) !== 2) {
                fail("$file line " . ($lineNo + 1) . ': expected OLD,NEW');
            }
            $pairs[] = $cells;
        }
    } elseif ($arg === '--help' || $arg === '-h') {
        usage();
    } elseif (strpos($arg, '--') === 0) {
        fail("unknown option $arg");
    } else {
        $values[] = $arg;
    }
}
if (count($values) % 2 !== 0) {
    fail('badge IDs must come in OLD NEW pairs');
}
foreach (array_chunk($values, 2) as $pair) {
    $pairs[] = $pair;
}
if (count($pairs) === 0) {
    usage();
}

// ---- Database ----

$config = __DIR__ . '/../webpages/config/db_name.php';
if (!file_exists($config)) {
    fail("database settings not found: $config");
}
require_once $config;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $db = new mysqli(DBHOSTNAME, DBUSERID, DBPASSWORD, DBDB);
    $db->set_charset('utf8mb4');
} catch (mysqli_sql_exception $e) {
    fail('could not connect to the database: ' . $e->getMessage());
}

function rows(mysqli $db, string $sql, array $params = []): array {
    $stmt = $db->prepare($sql);
    if ($params) {
        $stmt->bind_param(str_repeat('s', count($params)), ...$params);
    }
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function count_rows(mysqli $db, string $table, string $column, string $value): int {
    return (int)rows($db, 'SELECT COUNT(*) AS n FROM ' . qi($table) . ' WHERE ' . qi($column) . ' = ?', [$value])[0]['n'];
}

// ---- Which columns to change ----

$schema = DBDB;
$baseTables = array_column(rows($db, "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE'", [$schema]), 'TABLE_NAME');
$hasTable = array_flip($baseTables);

$foreignKeys = rows($db, <<<EOD
SELECT k.CONSTRAINT_NAME, k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
       (SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE k2
            WHERE k2.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND k2.TABLE_NAME = k.TABLE_NAME
              AND k2.CONSTRAINT_NAME = k.CONSTRAINT_NAME) AS key_columns
    FROM information_schema.KEY_COLUMN_USAGE k
    WHERE k.TABLE_SCHEMA = ? AND k.REFERENCED_TABLE_NAME IN ('Participants', 'CongoDump')
    ORDER BY k.TABLE_NAME, k.COLUMN_NAME
EOD, [$schema]);

$columns = []; // "Table.column" => [table, column]
foreach ($foreignKeys as $fk) {
    if ($fk['REFERENCED_COLUMN_NAME'] !== 'badgeid' || (int)$fk['key_columns'] !== 1) {
        fail("foreign key {$fk['TABLE_NAME']}.{$fk['CONSTRAINT_NAME']} references {$fk['REFERENCED_TABLE_NAME']} in a way this script doesn't handle");
    }
    $columns["{$fk['TABLE_NAME']}.{$fk['COLUMN_NAME']}"] = [$fk['TABLE_NAME'], $fk['COLUMN_NAME']];
}
foreach (EXTRA_COLUMNS as [$table, $column]) {
    if (isset($hasTable[$table]) && rows($db, 'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$schema, $table, $column])) {
        $columns["$table.$column"] = [$table, $column];
    }
}
ksort($columns);

// Any other column that looks like it holds a badge ID is a sign the schema has moved on.
$unknown = [];
foreach (rows($db, "SELECT c.TABLE_NAME, c.COLUMN_NAME FROM information_schema.COLUMNS c JOIN information_schema.TABLES t USING (TABLE_SCHEMA, TABLE_NAME) WHERE c.TABLE_SCHEMA = ? AND t.TABLE_TYPE = 'BASE TABLE' AND c.COLUMN_NAME LIKE '%badge%id%'", [$schema]) as $c) {
    $key = "{$c['TABLE_NAME']}.{$c['COLUMN_NAME']}";
    if (!isset($columns[$key]) && !isset(SKIPPED_COLUMNS[$key])) {
        $unknown[] = $key;
    }
}
if ($unknown) {
    fail('these columns look like badge IDs but the script doesn\'t know about them: ' . implode(', ', $unknown)
        . ". Add them to EXTRA_COLUMNS or SKIPPED_COLUMNS in " . basename(__FILE__) . ' after checking what they hold.');
}

// Triggers that would fire on the updates, so they can be checked.
$affectedTables = array_unique(array_merge(['Participants'], array_column($columns, 0)));
$triggers = array_filter(rows($db, "SELECT TRIGGER_NAME, EVENT_MANIPULATION, EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?", [$schema]),
    fn($t) => in_array($t['EVENT_OBJECT_TABLE'], $affectedTables, true) && $t['EVENT_MANIPULATION'] !== 'INSERT'
        || ($t['EVENT_OBJECT_TABLE'] === 'Participants' && $t['EVENT_MANIPULATION'] === 'INSERT'));

// Participants columns to copy (skipping generated columns).
$participantColumns = array_column(rows($db, "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'Participants' AND EXTRA NOT LIKE '%GENERATED%' ORDER BY ORDINAL_POSITION", [$schema]), 'COLUMN_NAME');

// ---- Check the pairs ----

$problems = [];
$olds = array_column($pairs, 0);
$news = array_column($pairs, 1);
foreach (array_count_values($olds) as $id => $n) {
    if ($n > 1) $problems[] = "old badge ID $id is listed more than once";
}
foreach (array_count_values($news) as $id => $n) {
    if ($n > 1) $problems[] = "new badge ID $id is listed more than once";
}
foreach (array_intersect($olds, $news) as $id) {
    $problems[] = "$id is both an old and a new badge ID. Chains and swaps need two runs, through a temporary ID";
}
foreach ($pairs as [$old, $new]) {
    if ($new === '' || strlen($new) > 15) {
        $problems[] = "new badge ID \"$new\" must be 1 to 15 characters";
        continue;
    }
    if ($old === $new) {
        $problems[] = "$old: old and new badge IDs are the same";
        continue;
    }
    if (!rows($db, 'SELECT 1 FROM Participants WHERE badgeid = ?', [$old])) {
        $problems[] = "$old: no participant has this badge ID";
    }
    // Comparisons use the column collation (case-insensitive), so this also finds "abc" for "ABC".
    $existing = rows($db, 'SELECT badgeid FROM Participants WHERE badgeid = ?', [$new]);
    foreach ($existing as $r) {
        $problems[] = "$new: already used by participant {$r['badgeid']}";
    }
    // Otherwise, leftover rows in tables without a foreign key would be merged into the new participant.
    foreach ($existing ? [] : $columns as $key => [$table, $column]) {
        if ($table !== 'Participants' && ($n = count_rows($db, $table, $column, $new)) > 0) {
            $problems[] = "$new: $n row(s) in $key already use this badge ID";
        }
    }
}
if ($problems) {
    fail("nothing was changed:\n  - " . implode("\n  - ", array_unique($problems)));
}

// ---- Build the statements ----

// Columns that MySQL sets to the current time on any update (ON UPDATE CURRENT_TIMESTAMP).
// Assigning them to themselves keeps their values, so "last updated" times aren't changed.
$keepColumns = [];
foreach (rows($db, "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND EXTRA LIKE '%on update%'", [$schema]) as $c) {
    $keepColumns[$c['TABLE_NAME']][] = $c['COLUMN_NAME'];
}

$copyColumns = implode(', ', array_map('qi', $participantColumns));
$plan = []; // per pair: list of [description, sql, params]
foreach ($pairs as [$old, $new]) {
    $selectColumns = implode(', ', array_map(fn($c) => $c === 'badgeid' ? '?' : qi($c), $participantColumns));
    $steps = [];
    $steps[] = ['Participants: copy row', "INSERT INTO Participants ($copyColumns) SELECT $selectColumns FROM Participants WHERE badgeid = ?", [$new, $old]];
    foreach ($columns as $key => [$table, $column]) {
        $keep = implode('', array_map(fn($c) => ', ' . qi($c) . ' = ' . qi($c), array_diff($keepColumns[$table] ?? [], [$column])));
        $steps[] = [$key, 'UPDATE ' . qi($table) . ' SET ' . qi($column) . " = ?$keep WHERE " . qi($column) . ' = ?', [$new, $old]];
    }
    $steps[] = ['Participants: delete old row', 'DELETE FROM Participants WHERE badgeid = ?', [$old]];
    $plan[] = [$old, $new, $steps];
}

function sql_literal(mysqli $db, string $value): string {
    return "'" . $db->real_escape_string($value) . "'";
}

function inline_sql(mysqli $db, string $sql, array $params): string {
    foreach ($params as $p) {
        $sql = preg_replace('/\?/', str_replace(['\\', '$'], ['\\\\', '\\$'], sql_literal($db, $p)), $sql, 1);
    }
    return $sql . ';';
}

// ---- Warnings ----

$warnings = [];
foreach ($triggers as $t) {
    $warnings[] = "trigger {$t['TRIGGER_NAME']} runs on {$t['EVENT_MANIPULATION']} of {$t['EVENT_OBJECT_TABLE']}; check what it does first";
}
if (isset($hasTable['Permissions'])) {
    foreach ($olds as $old) {
        if (preg_match('/^\d+$/', $old) && (int)$old !== 0 && rows($db, 'SELECT 1 FROM Permissions WHERE badgeid = ?', [(string)(int)$old])) {
            $warnings[] = "$old has per-badge rows in Permissions (badgeid " . (int)$old . "). These are not changed; update them by hand if they're still wanted";
        }
    }
}

// ---- Run ----

if ($mode === 'sql') {
    echo "-- Generated by scripts/change_badgeid.php on " . date('Y-m-d H:i:s') . " for database " . DBDB . ".\n";
    echo "-- The column list depends on this database's schema; generate it against the database you'll run it on.\n";
    foreach ($warnings as $w) {
        echo "-- WARNING: $w\n";
    }
    echo "START TRANSACTION;\n";
    foreach ($plan as [$old, $new, $steps]) {
        echo "\n-- $old -> $new\n";
        foreach ($steps as [, $sql, $params]) {
            echo inline_sql($db, $sql, $params), "\n";
        }
    }
    echo "\nCOMMIT;\n";
    exit(0);
}

foreach ($warnings as $w) {
    echo "Warning: $w\n";
}

if ($mode === 'dry-run') {
    echo "Dry run: nothing will be changed. Use --apply to make these changes, or --sql to see the SQL.\n";
    foreach ($plan as [$old, $new]) {
        $name = rows($db, "SELECT TRIM(CONCAT(IFNULL(firstname, ''), ' ', IFNULL(lastname, ''))) AS name FROM CongoDump WHERE badgeid = ?", [$old])[0]['name'] ?? '';
        echo "\n$old -> $new" . ($name !== '' ? " ($name)" : '') . "\n";
        foreach ($columns as $key => [$table, $column]) {
            $n = count_rows($db, $table, $column, $old);
            if ($n > 0) {
                printf("  %-50s %d row(s)\n", $key, $n);
            }
        }
    }
    exit(0);
}

try {
    $db->begin_transaction();
    foreach ($plan as [$old, $new, $steps]) {
        echo "$old -> $new\n";
        foreach ($steps as [$label, $sql, $params]) {
            $stmt = $db->prepare($sql);
            $stmt->bind_param(str_repeat('s', count($params)), ...$params);
            $stmt->execute();
            if ($stmt->affected_rows > 0) {
                printf("  %-50s %d row(s)\n", $label, $stmt->affected_rows);
            }
        }
        // Nothing should still use the old badge ID.
        foreach ($columns as $key => [$table, $column]) {
            if (count_rows($db, $table, $column, $old) > 0) {
                throw new RuntimeException("$key still has rows for $old");
            }
        }
        if (rows($db, 'SELECT 1 FROM Participants WHERE badgeid = ?', [$old])) {
            throw new RuntimeException("Participants still has $old");
        }
    }
    $db->commit();
    echo "Done. Anyone signed in as a changed participant needs to sign in again.\n";
} catch (Throwable $e) {
    $db->rollback();
    fail('nothing was changed (rolled back): ' . $e->getMessage());
}
