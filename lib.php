<?php
// Functions shared by api.php (the SPA backend) and restapi.php (the REST API).
// Only defines constants and functions: requesting it by URL produces no output.

const APP_NAME     = 'MyQuery';
const CONN_FILE    = __DIR__ . '/connections.data.php';
const AUTH_FILE    = __DIR__ . '/auth_config.php';
const TOKENS_FILE  = __DIR__ . '/restapi_tokens.php';
const API_LOG      = __DIR__ . '/restapi.log';
const TOKEN_PREFIX = 'myq_';
const MAX_ROWS     = 100000;   // upper bound for the row limit of a query

// Statements a read token can run (they are also executed inside a READ ONLY transaction)
const READ_KEYWORDS = ['SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'WITH', 'TABLE', 'VALUES', 'USE', 'HELP'];
// Statements that change the structure: the client refreshes its object tree after them
const DDL_KEYWORDS  = ['CREATE', 'DROP', 'ALTER', 'RENAME'];

// SHOW CREATE statement and the result column holding the SQL, by object type
const SHOW_CREATE = [
    'TABLE'     => ['SHOW CREATE TABLE',     'Create Table'],
    'VIEW'      => ['SHOW CREATE VIEW',      'Create View'],
    'PROCEDURE' => ['SHOW CREATE PROCEDURE', 'Create Procedure'],
    'FUNCTION'  => ['SHOW CREATE FUNCTION',  'Create Function'],
    'TRIGGER'   => ['SHOW CREATE TRIGGER',   'SQL Original Statement'],
    'EVENT'     => ['SHOW CREATE EVENT',     'Create Event'],
];

const SYSTEM_DBS = ['information_schema', 'mysql', 'performance_schema', 'sys'];

// PDO MySQL attributes: PHP 8.4 moved them to Pdo\Mysql and later versions deprecate the old names.
// Without pdo_mysql they do not exist: new PDO() will then fail with a clear "could not find driver".
if (defined('Pdo\Mysql::ATTR_MULTI_STATEMENTS')) {
    define('MYQ_ATTR_MULTI_STMTS', constant('Pdo\Mysql::ATTR_MULTI_STATEMENTS'));
    define('MYQ_ATTR_BUFFERED',    constant('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY'));
} elseif (defined('PDO::MYSQL_ATTR_MULTI_STATEMENTS')) {
    define('MYQ_ATTR_MULTI_STMTS', constant('PDO::MYSQL_ATTR_MULTI_STATEMENTS'));
    define('MYQ_ATTR_BUFFERED',    constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY'));
} else {
    define('MYQ_ATTR_MULTI_STMTS', -1);
    define('MYQ_ATTR_BUFFERED',    -1);
}

// --- Files --------------------------------------------------------------------

function atomicWrite(string $path, string $content): void {
    // Writes to a temporary file and renames it: the real file is never left half-written
    // if the write is interrupted (seen on some shared hostings).
    $tmp = $path . '.' . uniqid('', true) . '.tmp';
    if (file_put_contents($tmp, $content) === false) {
        throw new RuntimeException("Could not write the temporary file for $path");
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException("Could not update $path");
    }
}

// Data files are .php instead of .json: if someone requests them by URL, the server runs them
// and the first line (exit) produces an empty output instead of the credentials.
// They are read as text, never with include: OPcache would serve a stale copy of the file
// for a while after each change (seconds, or until restart on some hostings).
const DATA_HEADER = "<?php exit; ?>\n";

function readPhpData(string $path): ?array {
    if (!file_exists($path)) return [];
    $raw = @file_get_contents($path);
    if ($raw === false || !str_starts_with($raw, DATA_HEADER)) return null;
    $data = json_decode(substr($raw, strlen(DATA_HEADER)), true);
    // Corrupt file: null, the caller decides what that means
    return is_array($data) ? $data : null;
}

function writePhpData(string $path, array $data): void {
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    atomicWrite($path, DATA_HEADER . $json . "\n");
}

// --- Connections --------------------------------------------------------------

function readConns(): array {
    // Corrupt: it fails instead of returning [], or the next save would wipe every connection
    return readPhpData(CONN_FILE) ?? throw new RuntimeException('connections.data.php is corrupt. Check it on the server.');
}

function writeConns(array $conns): void {
    writePhpData(CONN_FILE, array_values($conns));
}

function findConn(array $conns, string $id): ?array {
    foreach ($conns as $conn) { if ($conn['id'] === $id) return $conn; }
    return null;
}

// Connection without its password, to send it to a client
function publicConn(array $conn): array {
    return [
        'id'   => $conn['id'],
        'name' => $conn['name'],
        'host' => $conn['host'],
        'port' => $conn['port'] ?? 3306,
        'user' => $conn['user'],
    ];
}

function pdo(array $conn, ?string $db = null): PDO {
    $host = $conn['host'];
    $port = (int)($conn['port'] ?? 3306);
    $pdo  = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $conn['user'], $conn['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_STRINGIFY_FETCHES  => true,    // BIGINT and DECIMAL must not lose precision in JSON
        PDO::ATTR_TIMEOUT            => 5,
        MYQ_ATTR_MULTI_STMTS         => false,   // scripts are split here, one statement per call
    ]);
    // USE instead of dbname in the DSN: any database name works, even with ';'
    if ($db !== null && $db !== '') $pdo->exec('USE ' . bkt($db));
    return $pdo;
}

function bkt(string $name): string {
    return '`' . str_replace('`', '``', $name) . '`';
}

// Single value of a query. The cursor is closed: the connection may be in unbuffered mode.
function scalar(PDO $pdo, string $sql, array $params = []): mixed {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $val  = $stmt->fetchColumn();
    $stmt->closeCursor();
    return $val;
}

function fetchAllParams(PDO $pdo, string $sql, array $params = []): array {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

// --- Schema -------------------------------------------------------------------

function listDatabases(PDO $pdo): array {
    $names = $pdo->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
    return array_map(fn($name) => [
        'name'   => $name,
        'system' => in_array(strtolower($name), SYSTEM_DBS, true),
    ], $names);
}

function listObjects(PDO $pdo, string $db): array {
    $tables = [];
    $views  = [];
    $rows   = fetchAllParams($pdo, "
        SELECT TABLE_NAME, TABLE_TYPE, TABLE_ROWS, ENGINE, TABLE_COMMENT
        FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME", [$db]);
    foreach ($rows as $row) {
        if ($row['TABLE_TYPE'] === 'VIEW') {
            $views[] = ['name' => $row['TABLE_NAME']];
        } else {
            $tables[] = [
                'name'    => $row['TABLE_NAME'],
                'rows'    => $row['TABLE_ROWS'] !== null ? (int)$row['TABLE_ROWS'] : null,   // estimate on InnoDB
                'engine'  => $row['ENGINE'],
                'comment' => $row['TABLE_COMMENT'],
            ];
        }
    }

    $procs = [];
    $funcs = [];
    $rows  = fetchAllParams($pdo, "
        SELECT ROUTINE_NAME, ROUTINE_TYPE
        FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? ORDER BY ROUTINE_NAME", [$db]);
    foreach ($rows as $row) {
        if ($row['ROUTINE_TYPE'] === 'PROCEDURE') $procs[] = ['name' => $row['ROUTINE_NAME']];
        else                                      $funcs[] = ['name' => $row['ROUTINE_NAME']];
    }

    $triggers = array_map(fn($row) => ['name' => $row['TRIGGER_NAME'], 'table' => $row['EVENT_OBJECT_TABLE']],
        fetchAllParams($pdo, "
            SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE
            FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? ORDER BY TRIGGER_NAME", [$db]));

    // Some hostings do not grant access to the events: they are left out instead of failing
    try {
        $events = array_map(fn($row) => ['name' => $row['EVENT_NAME']],
            fetchAllParams($pdo, "
                SELECT EVENT_NAME FROM information_schema.EVENTS WHERE EVENT_SCHEMA = ? ORDER BY EVENT_NAME", [$db]));
    } catch (PDOException $exc) {
        $events = [];
    }

    return [
        'tables'     => $tables,
        'views'      => $views,
        'procedures' => $procs,
        'functions'  => $funcs,
        'triggers'   => $triggers,
        'events'     => $events,
    ];
}

function listColumns(PDO $pdo, string $db, string $table): array {
    $rows = fetchAllParams($pdo, "
        SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY, COLUMN_DEFAULT, EXTRA, COLUMN_COMMENT
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
        ORDER BY ORDINAL_POSITION", [$db, $table]);
    return array_map(fn($row) => [
        'name'     => $row['COLUMN_NAME'],
        'type'     => $row['COLUMN_TYPE'],
        'nullable' => $row['IS_NULLABLE'] === 'YES',
        'key'      => $row['COLUMN_KEY'],
        'default'  => $row['COLUMN_DEFAULT'],
        'extra'    => $row['EXTRA'],
        'comment'  => $row['COLUMN_COMMENT'],
    ], $rows);
}

function showCreate(PDO $pdo, string $db, string $type, string $name): string {
    if (!isset(SHOW_CREATE[$type])) throw new InvalidArgumentException("Unknown object type: $type");
    [$stmtSql, $col] = SHOW_CREATE[$type];
    $stmt = $pdo->query("$stmtSql " . bkt($db) . '.' . bkt($name));
    $row  = $stmt->fetch();
    $stmt->closeCursor();
    return $row[$col] ?? '';
}

// --- SQL scripts --------------------------------------------------------------

// Splits a script into statements. Respects quotes, backticks and comments, and understands
// the DELIMITER command of the mysql client (needed to create procedures, functions and triggers).
function splitSql(string $sql): array {
    $stmts = [];
    foreach (scanSql($sql) as $item) { if ($item['sql'] !== null) $stmts[] = $item['sql']; }
    return $stmts;
}

// Same, one statement at a time and able to work on a piece of a bigger script.
// Each item: sql (null when only a DELIMITER or an empty statement was read), end (offset right
// after it) and delim (the delimiter from there on): enough to go on later from that point.
// With $final = false the text is cut at any place: what is left after the last delimiter is
// incomplete and is not returned.
function scanSql(string $sql, string $delim = ';', bool $final = true): Generator {
    $buf     = '';
    $hasCode = false;   // the buffer has something besides whitespace and comments
    $len     = strlen($sql);
    $pos     = 0;

    while ($pos < $len) {
        $char = $sql[$pos];

        // DELIMITER: only at the start of a line, before any code of the statement
        if (!$hasCode && ($pos === 0 || $sql[$pos - 1] === "\n")
            && preg_match('/\G[ \t]*DELIMITER[ \t]+(\S+)[^\n]*/i', $sql, $match, 0, $pos)) {
            $end = $pos + strlen($match[0]);
            if (!$final && $end >= $len) return;   // the line may be cut
            $delim = $match[1];
            $buf   = '';
            $pos   = $end;
            yield ['sql' => null, 'end' => $pos, 'delim' => $delim];
            continue;
        }

        // End of statement
        if (substr($sql, $pos, strlen($delim)) === $delim) {
            $pos += strlen($delim);
            yield ['sql' => $hasCode ? trim($buf) : null, 'end' => $pos, 'delim' => $delim];
            $buf     = '';
            $hasCode = false;
            continue;
        }

        // Strings and quoted identifiers
        if ($char === "'" || $char === '"' || $char === '`') {
            $end  = $pos + 1;
            $stop = $char === '`' ? '`' : $char . '\\';
            while ($end < $len) {
                $end += strcspn($sql, $stop, $end);
                if ($end >= $len) break;
                if ($sql[$end] === '\\' && $char !== '`') { $end += 2; continue; }
                if ($end + 1 < $len && $sql[$end + 1] === $char) { $end += 2; continue; }   // doubled quote
                break;
            }
            $buf    .= substr($sql, $pos, $end - $pos + 1);
            $hasCode = true;
            $pos     = $end + 1;
            continue;
        }

        // Line comments: # and "-- " (the space is required by MySQL)
        $isDashes = $char === '-' && substr($sql, $pos, 2) === '--' && ($pos + 2 >= $len || ctype_space($sql[$pos + 2]));
        if ($char === '#' || $isDashes) {
            $end  = strpos($sql, "\n", $pos);
            $end  = $end === false ? $len : $end;
            $buf .= substr($sql, $pos, $end - $pos);
            $pos  = $end;
            continue;
        }

        // Block comments. /*! ... */ is executable code for MySQL
        if ($char === '/' && substr($sql, $pos, 2) === '/*') {
            $end   = strpos($sql, '*/', $pos + 2);
            $end   = $end === false ? $len : $end + 2;
            $chunk = substr($sql, $pos, $end - $pos);
            $buf  .= $chunk;
            if (str_starts_with($chunk, '/*!')) $hasCode = true;
            $pos   = $end;
            continue;
        }

        $buf .= $char;
        if (!ctype_space($char)) $hasCode = true;
        $pos++;
    }
    if ($final) yield ['sql' => $hasCode ? trim($buf) : null, 'end' => $len, 'delim' => $delim];
}

// Skips the whitespace, comments and opening parentheses before the code of a statement
function skipComments(string $sql): string {
    $rest = $sql;
    while (true) {
        $rest = ltrim($rest, " \t\r\n(");
        if (str_starts_with($rest, '/*') && !str_starts_with($rest, '/*!')) {
            $end = strpos($rest, '*/');
            if ($end === false) return '';
            $rest = substr($rest, $end + 2);
            continue;
        }
        if (str_starts_with($rest, '#') || preg_match('/^--(\s|$)/', $rest)) {
            $end = strpos($rest, "\n");
            if ($end === false) return '';
            $rest = substr($rest, $end + 1);
            continue;
        }
        return $rest;
    }
}

// First keyword of a statement, skipping whitespace, comments and opening parentheses
function firstKeyword(string $sql): string {
    return preg_match('/^[A-Za-z]+/', skipComments($sql), $match) ? strtoupper($match[0]) : '';
}

function isReadStatement(string $sql): bool {
    if (!in_array(firstKeyword($sql), READ_KEYWORDS, true)) return false;
    // SELECT ... INTO OUTFILE writes files on the database server
    return !preg_match('/\bINTO\s+(OUTFILE|DUMPFILE)\b/i', $sql);
}

// Value of a cell ready for JSON: binary data does not break the response, it goes as hex
function cellValue(?string $val): ?string {
    if ($val === null || preg_match('//u', $val)) return $val;
    $hex = '0x' . strtoupper(bin2hex(substr($val, 0, 512)));
    return strlen($val) > 512 ? $hex . '...' : $hex;
}

function fetchRowset(PDOStatement $stmt, int $nCols, int $limit): array {
    $cols = [];
    for ($idx = 0; $idx < $nCols; $idx++) {
        $meta   = $stmt->getColumnMeta($idx) ?: [];
        $cols[] = [
            'name'  => $meta['name'] ?? "col$idx",
            'type'  => $meta['native_type'] ?? '',
            'table' => $meta['table'] ?? '',
        ];
    }

    // FETCH_NUM: two columns with the same name (a.id, b.id) must not collide
    $rows      = [];
    $truncated = false;
    while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
        if (count($rows) >= $limit) { $truncated = true; break; }
        $rows[] = array_map('cellValue', $row);
    }

    return ['kind' => 'rows', 'columns' => $cols, 'rows' => $rows, 'count' => count($rows), 'truncated' => $truncated];
}

// Runs one statement. Returns one entry per result set (a CALL can return several).
function runStatement(PDO $pdo, string $sql, int $limit, string $keyword): array {
    $stmt = $pdo->query($sql);
    $sets = [];
    do {
        $nCols = $stmt->columnCount();
        if ($nCols > 0) {
            $sets[] = fetchRowset($stmt, $nCols, $limit);
        } else {
            $set = ['kind' => 'affected', 'affected' => $stmt->rowCount()];
            if (in_array($keyword, ['INSERT', 'REPLACE'], true)) {
                $insertId = $pdo->lastInsertId();
                if ($insertId && $insertId !== '0') $set['insert_id'] = $insertId;
            }
            $sets[] = $set;
        }
    } while ($stmt->nextRowset());
    $stmt->closeCursor();

    // A CALL ends with an empty status result: it is noise when there were result sets
    if (count($sets) > 1 && end($sets)['kind'] === 'affected') array_pop($sets);
    return $sets;
}

// Runs the statements in order and stops at the first error.
// $db is the current database; USE changes it for the next statements.
function runScript(PDO $pdo, array $stmts, int $limit, ?string $db): array {
    // Unbuffered: a big result is not loaded into PHP memory beyond the row limit
    $pdo->setAttribute(MYQ_ATTR_BUFFERED, false);

    $results = [];
    $skipped = 0;
    $curDb   = $db !== '' ? $db : null;
    foreach ($stmts as $idx => $sql) {
        $keyword = firstKeyword($sql);
        $start   = microtime(true);
        $base    = ['sql' => $sql, 'ddl' => in_array($keyword, DDL_KEYWORDS, true)];
        try {
            $sets = runStatement($pdo, $sql, $limit, $keyword);
            if ($keyword === 'USE') $curDb = scalar($pdo, 'SELECT DATABASE()') ?: null;
            $ms   = round((microtime(true) - $start) * 1000, 1);
            foreach ($sets as $set) $results[] = $base + ['db' => $curDb, 'time_ms' => $ms] + $set;
        } catch (Throwable $exc) {
            $ms        = round((microtime(true) - $start) * 1000, 1);
            $results[] = $base + ['db' => $curDb, 'time_ms' => $ms, 'kind' => 'error', 'error' => $exc->getMessage()];
            $skipped   = count($stmts) - $idx - 1;
            break;
        }
    }
    return ['results' => $results, 'db' => $curDb, 'skipped' => $skipped];
}

function hasErrors(array $run): bool {
    foreach ($run['results'] as $res) { if ($res['kind'] === 'error') return true; }
    return false;
}

// --- Import of script files ---------------------------------------------------
// The browser sends a big file in pieces, one request each: no upload or time limit of the
// hosting is reached. Every request is a new MySQL connection, so the session the script
// builds (USE, SET, @variables, open transaction...) is saved at the end of each one and
// restored in the next. Temporary tables and LOCK TABLES cannot be carried over.

const IMPORT_SECONDS    = 10;    // a request starts no more statements after this time
const IMPORT_MAX_ERRORS = 50;    // errors detailed per request (all of them are counted)
const LOST_CONNECTION   = [1053, 1927, 2006, 2013, 4031];
const NUMERIC_TYPES     = ['TINY', 'SHORT', 'LONG', 'LONGLONG', 'INT24', 'FLOAT', 'DOUBLE', 'NEWDECIMAL', 'DECIMAL'];

// Names of the session variables and @variables a statement may have changed
function touchedVars(string $sql): array {
    $code  = preg_replace('~^/\*!\d*\s*~', '', skipComments($sql));
    $isSet = (bool)preg_match('/^SET\s/i', $code);
    $vars  = [];
    $users = [];
    if ($isSet && !preg_match('/^SET\s+(@@)?(GLOBAL|PERSIST|PERSIST_ONLY|PASSWORD|DEFAULT\s+ROLE)\b/i', $code)) {
        preg_match_all('/[a-z][a-z0-9_]*/', strtolower($code), $match);
        $vars = $match[0];
        if (array_intersect(['names', 'charset', 'character'], $vars)) {
            array_push($vars, 'character_set_client', 'character_set_connection', 'character_set_results', 'collation_connection');
        }
        // These are restored apart, or belong to a single statement
        $vars = array_diff(array_unique($vars), ['insert_id', 'last_insert_id', 'identity']);
    }
    if ($isSet || preg_match('/^CALL\s/i', $code) || preg_match('/\bINTO\s+@|@[\w.$]+\s*:=/i', $code)) {
        preg_match_all('/(?<!@)@(?:`([^`]+)`|([\w.$]+))/', $code, $match, PREG_SET_ORDER);
        foreach ($match as $item) $users[] = strtolower($item[2] ?? $item[1]);
    }
    return [$vars, array_unique($users)];
}

function saveSession(PDO $pdo, array $vars, array $users): array {
    // In hex: with another character_set_results the name would not arrive as UTF-8
    $db    = scalar($pdo, 'SELECT HEX(CONVERT(DATABASE() USING utf8mb4))');
    $state = ['db' => $db !== null ? hex2bin($db) : '', 'vars' => [], 'users' => [], 'insert_id' => scalar($pdo, 'SELECT LAST_INSERT_ID()')];

    if ($vars) {
        // Any word of a SET ends up here: only the ones that are variables matter
        $list  = implode(',', array_map(fn($name) => "'$name'", $vars));
        $stmt  = $pdo->query("SHOW SESSION VARIABLES WHERE Variable_name IN ($list)");
        $names = array_map('strtolower', $stmt->fetchAll(PDO::FETCH_COLUMN));
        sort($names);   // character_set_connection goes before collation_connection, which it resets
        foreach ($names as $name) {
            try { $state['vars'][$name] = scalar($pdo, "SELECT @@SESSION.$name"); }
            catch (PDOException $exc) {}   // global only
        }
    }

    foreach ($users as $name) {
        $var  = '@' . bkt($name);
        $stmt = $pdo->query("SELECT $var, HEX($var), CHARSET($var), COLLATION($var)");
        $type = ($stmt->getColumnMeta(0) ?: [])['native_type'] ?? '';
        [$val, $hex, $charset, $collation] = $stmt->fetch(PDO::FETCH_NUM);
        $stmt->closeCursor();
        if ($val === null) continue;   // same as not defined
        $state['users'][$name] = in_array($type, NUMERIC_TYPES, true)
            ? ['num' => $val]
            : ['hex' => $hex, 'charset' => $charset, 'collation' => $collation];
    }
    return $state;
}

function restoreSession(PDO $pdo, array $state): void {
    foreach ($state['users'] ?? [] as $name => $item) {
        $val = $item['num'] ?? "_{$item['charset']} X'{$item['hex']}' COLLATE {$item['collation']}";
        $pdo->exec('SET @' . bkt((string)$name) . " = $val");
    }
    foreach ($state['vars'] ?? [] as $name => $val) {
        // Numeric variables do not accept a quoted number
        if ($val === null)                                $val = 'NULL';
        elseif (!preg_match('/^-?\d+(\.\d+)?$/D', $val)) $val = $pdo->quote($val);
        $pdo->exec('SET SESSION ' . bkt($name) . " = $val");
    }
    if (!empty($state['in_tx']))     $pdo->exec('START TRANSACTION');
    if (!empty($state['insert_id'])) scalar($pdo, 'SELECT LAST_INSERT_ID(' . $state['insert_id'] . ')');
}

// Runs the complete statements of a piece of a script until the time is over.
// $state is what the previous piece returned (only 'db' in the first one).
// 'consumed' tells where the next piece must start: 0 = not even one statement fits, send more.
function importChunk(array $conn, string $sql, array $state, bool $final, bool $force): array {
    $pdo = pdo($conn, $state['db'] ?? '');
    $pdo->setAttribute(MYQ_ATTR_BUFFERED, false);
    restoreSession($pdo, $state);

    $vars     = array_fill_keys(array_keys($state['vars']  ?? []), true);
    $users    = array_fill_keys(array_keys($state['users'] ?? []), true);
    $delim    = $state['delim'] ?? ';';
    $start    = microtime(true);
    $consumed = 0;
    $lines    = 0;
    $count    = 0;
    $affected = 0;
    $nErrors  = 0;
    $errors   = [];
    $stopped  = false;

    foreach (scanSql($sql, $delim, $final) as $item) {
        $piece = substr($sql, $consumed, $item['end'] - $consumed);
        if ($item['sql'] !== null) {
            try {
                foreach (runStatement($pdo, $item['sql'], 1, firstKeyword($item['sql'])) as $set) {
                    $affected += max(0, $set['affected'] ?? 0);
                }
                $count++;
                [$newVars, $newUsers] = touchedVars($item['sql']);
                $vars  += array_fill_keys($newVars,  true);
                $users += array_fill_keys($newUsers, true);
            } catch (PDOException $exc) {
                $nErrors++;
                if (count($errors) < IMPORT_MAX_ERRORS) {
                    $blank    = strlen($piece) - strlen(ltrim($piece));
                    $errors[] = [
                        'line'  => $lines + substr_count($piece, "\n", 0, $blank),   // from the start of this piece
                        'error' => $exc->getMessage(),
                        'sql'   => substr($item['sql'], 0, 300),
                    ];
                }
                $stopped = !$force || in_array($exc->errorInfo[1] ?? 0, LOST_CONNECTION, true);
                if ($stopped) break;
            }
        }
        $consumed = $item['end'];
        $delim    = $item['delim'];
        $lines   += substr_count($piece, "\n");
        if (microtime(true) - $start > IMPORT_SECONDS) break;
    }

    $result = [
        'consumed' => $consumed, 'lines' => $lines, 'statements' => $count, 'affected' => $affected,
        'errors'   => $errors, 'error_count' => $nErrors, 'stopped' => $stopped, 'rolled_back' => false, 'state' => null,
    ];
    if ($stopped) {
        // The connection ends here, and MySQL undoes the transaction that was open
        $result['rolled_back'] = $pdo->inTransaction();
        return $result;
    }

    // A transaction cannot outlive the connection: it is committed and opened again in the next piece
    $inTx = $pdo->inTransaction();
    if ($inTx) $pdo->exec('COMMIT');
    $result['state'] = saveSession($pdo, array_keys($vars), array_map('strval', array_keys($users))) + ['delim' => $delim, 'in_tx' => $inTx];
    return $result;
}

// --- API tokens ---------------------------------------------------------------
// Each token: name, hash (sha256, the plain token is never stored), scope (read|write),
// conns (null = every connection, otherwise the list of allowed connection ids), created.

function readTokens(): array {
    // Corrupt: it fails, so nobody gets in and nothing overwrites it
    return readPhpData(TOKENS_FILE) ?? throw new RuntimeException('restapi_tokens.php is corrupt. Check it on the server.');
}

function writeTokens(array $tokens): void {
    writePhpData(TOKENS_FILE, array_values($tokens));
}

function findToken(string $plain): ?array {
    if ($plain === '') return null;
    $hash = hash('sha256', $plain);
    foreach (readTokens() as $token) {
        if (hash_equals($token['hash'] ?? '', $hash)) return $token;
    }
    return null;
}

function tokenAllows(array $token, string $connId): bool {
    $conns = $token['conns'] ?? null;
    return $conns === null || in_array($connId, $conns, true);
}

// Returns the plain token: it is shown once and never again
function createToken(string $name, string $scope, ?array $conns): string {
    if (!preg_match('/^[\w.-]{1,40}$/', $name)) {
        throw new InvalidArgumentException('The token name can only have letters, digits, "_", "-" and "." (40 max)');
    }
    if (!in_array($scope, ['read', 'write'], true)) throw new InvalidArgumentException('The scope must be read or write');

    $tokens = readTokens();
    foreach ($tokens as $token) {
        if ($token['name'] === $name) throw new InvalidArgumentException("A token named '$name' already exists");
    }
    if ($conns !== null) {
        $known = array_column(readConns(), 'id');
        foreach ($conns as $connId) {
            if (!in_array($connId, $known, true)) throw new InvalidArgumentException("Connection '$connId' does not exist");
        }
        $conns = array_values(array_unique($conns));
    }

    $plain    = TOKEN_PREFIX . bin2hex(random_bytes(24));
    $tokens[] = ['name' => $name, 'hash' => hash('sha256', $plain), 'scope' => $scope, 'conns' => $conns, 'created' => date('c')];
    writeTokens($tokens);
    return $plain;
}

function deleteToken(string $name): bool {
    $tokens = readTokens();
    $kept   = array_filter($tokens, fn($token) => $token['name'] !== $name);
    if (count($kept) === count($tokens)) return false;
    writeTokens($kept);
    return true;
}

// A deleted connection disappears from the tokens restricted to it.
// An empty list means "no connection", never "every connection".
function removeConnFromTokens(string $connId): void {
    $tokens  = readTokens();
    $changed = false;
    foreach ($tokens as &$token) {
        if (is_array($token['conns'] ?? null) && in_array($connId, $token['conns'], true)) {
            $token['conns'] = array_values(array_diff($token['conns'], [$connId]));
            $changed        = true;
        }
    }
    unset($token);
    if ($changed) writeTokens($tokens);
}

// Tokens without their hash, to list them
function publicTokens(): array {
    return array_map(fn($token) => [
        'name'    => $token['name'],
        'scope'   => $token['scope'],
        'conns'   => $token['conns'] ?? null,
        'created' => $token['created'] ?? '',
    ], readTokens());
}

// One JSON line per entry. .htaccess prevents serving .log files by URL.
function writeLog(array $entry): bool {
    $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    return @file_put_contents(API_LOG, $line . "\n", FILE_APPEND | LOCK_EX) !== false;
}
