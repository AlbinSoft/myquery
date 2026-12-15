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
    $stmts   = [];
    $delim   = ';';
    $buf     = '';
    $hasCode = false;   // the buffer has something besides whitespace and comments
    $len     = strlen($sql);
    $pos     = 0;

    $push = function() use (&$stmts, &$buf, &$hasCode) {
        if ($hasCode) $stmts[] = trim($buf);
        $buf     = '';
        $hasCode = false;
    };

    while ($pos < $len) {
        $char = $sql[$pos];

        // DELIMITER: only at the start of a line, before any code of the statement
        if (!$hasCode && ($pos === 0 || $sql[$pos - 1] === "\n")
            && preg_match('/\G[ \t]*DELIMITER[ \t]+(\S+)[^\n]*/i', $sql, $match, 0, $pos)) {
            $delim = $match[1];
            $buf   = '';
            $pos  += strlen($match[0]);
            continue;
        }

        // End of statement
        if (substr($sql, $pos, strlen($delim)) === $delim) {
            $push();
            $pos += strlen($delim);
            continue;
        }

        // Strings and quoted identifiers
        if ($char === "'" || $char === '"' || $char === '`') {
            $end = $pos + 1;
            while ($end < $len) {
                if ($sql[$end] === '\\' && $char !== '`') { $end += 2; continue; }
                if ($sql[$end] === $char) {
                    if ($end + 1 < $len && $sql[$end + 1] === $char) { $end += 2; continue; }   // doubled quote
                    break;
                }
                $end++;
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
    $push();
    return $stmts;
}

// First keyword of a statement, skipping whitespace, comments and opening parentheses
function firstKeyword(string $sql): string {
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
        break;
    }
    return preg_match('/^[A-Za-z]+/', $rest, $match) ? strtoupper($match[0]) : '';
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
