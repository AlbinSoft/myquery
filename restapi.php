<?php
// MyQuery REST API (v1)
//
// Routes: /restapi/v1/... (rewritten by .htaccess) or restapi.php/v1/... without rewrite.
// Access: "Authorization: Bearer <token>" header.
//
// Tokens are managed from the web interface or from the server command line:
//   php restapi.php token:create <name> [read|write] [conn_id,conn_id,...]
//   php restapi.php token:list
//   php restapi.php token:delete <name>
//   php restapi.php conn:list
//
// A read token only runs SELECT, SHOW, DESCRIBE, EXPLAIN, WITH... and always inside a
// READ ONLY transaction. A write token runs any SQL. A token can be limited to some connections.

require __DIR__ . '/lib.php';

// --- CLI ----------------------------------------------------------------------

function cliFail(string $msg): int {
    fwrite(STDERR, $msg . "\n");
    return 1;
}

// Tokens are written next to restapi.php: whoever runs the command needs write permission on the folder.
function cliCheckWritable(): int {
    if (is_writable(__DIR__)) return 0;
    $owner = function_exists('posix_getpwuid') ? (posix_getpwuid(fileowner(__DIR__))['name'] ?? '') : '';
    $hint  = $owner !== ''
        ? "Run it as the site user: sudo -u $owner php restapi.php ..."
        : 'Run it as the web site user, who is the one allowed to write there.';
    return cliFail('No write permission on ' . __DIR__ . ".\n$hint");
}

function cliMain(array $argv): int {
    $cmd  = $argv[1] ?? '';
    $name = $argv[2] ?? '';

    switch ($cmd) {
        case 'token:create': {
            if ($name === '') return cliFail('Usage: php restapi.php token:create <name> [read|write] [conn_id,conn_id,...]');
            if (cliCheckWritable() !== 0) return 1;
            $scope = $argv[3] ?? 'read';
            $conns = isset($argv[4]) ? array_values(array_filter(array_map('trim', explode(',', $argv[4])))) : null;
            $plain = createToken($name, $scope, $conns);
            echo "Token '$name' ($scope) created. Save it now: it will not be shown again.\n";
            echo $plain . "\n";
            return 0;
        }

        case 'token:list': {
            $tokens = publicTokens();
            if (!$tokens) { echo "No tokens.\n"; return 0; }
            foreach ($tokens as $token) {
                $conns = $token['conns'] === null ? 'all' : (implode(',', $token['conns']) ?: 'none');
                printf("%-24s %-6s %-26s %s\n", $token['name'], $token['scope'], $token['created'], $conns);
            }
            return 0;
        }

        case 'token:delete': {
            if ($name === '') return cliFail('Usage: php restapi.php token:delete <name>');
            if (cliCheckWritable() !== 0) return 1;
            if (!deleteToken($name)) return cliFail("There is no token named '$name'");
            echo "Token '$name' deleted.\n";
            return 0;
        }

        case 'conn:list': {
            $conns = readConns();
            if (!$conns) { echo "No connections.\n"; return 0; }
            foreach ($conns as $conn) {
                printf("%-26s %-24s %s@%s:%s\n", $conn['id'], $conn['name'], $conn['user'], $conn['host'], $conn['port'] ?? 3306);
            }
            return 0;
        }

        default:
            echo "MyQuery REST API\n\n";
            echo "  php restapi.php token:create <name> [read|write] [conn_id,conn_id,...]\n";
            echo "  php restapi.php token:list\n";
            echo "  php restapi.php token:delete <name>\n";
            echo "  php restapi.php conn:list\n";
            return $cmd === '' ? 0 : 1;
    }
}

// --- HTTP responses -----------------------------------------------------------

function respond(int $status, mixed $data): void {
    http_response_code($status);
    // INVALID_UTF8_SUBSTITUTE: odd data must not break the whole response
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function apiError(int $status, string $code, string $msg, array $extra = []): void {
    respond($status, ['error' => $msg, 'code' => $code] + $extra);
}

// --- Parameters ---------------------------------------------------------------

function arg(array $in, string $name, bool $required = true): string {
    $val = $in[$name] ?? null;
    if ($val === null || $val === '' || !is_scalar($val)) {
        if ($required) apiError(400, 'missing_param', "Missing parameter '$name'");
        return '';
    }
    return (string)$val;
}

// Connection by id, only if the token can use it
function connArg(string $id): array {
    global $token;
    $conn = findConn(readConns(), $id);
    if ($conn === null || !tokenAllows($token, $id)) {
        apiError(404, 'connection_not_found', "Connection '$id' does not exist or this token cannot use it");
    }
    return $conn;
}

// --- Routes -------------------------------------------------------------------

function routeIndex(): void {
    global $token;
    respond(200, [
        'name'      => 'MyQuery REST API',
        'version'   => 'v1',
        'token'     => ['name' => $token['name'], 'scope' => $token['scope']],
        'spec'      => 'openapi.yaml (in the root of the installation)',
        'endpoints' => [
            'GET  /v1/connections',
            'GET  /v1/connections/{conn}/databases',
            'GET  /v1/connections/{conn}/databases/{db}/objects',
            'GET  /v1/connections/{conn}/databases/{db}/tables/{table}/columns',
            'GET  /v1/definition?conn=&db=&type=TABLE|VIEW|PROCEDURE|FUNCTION|TRIGGER|EVENT&name=',
            'POST /v1/query {conn, db?, sql | sql_base64, limit?}',
        ],
    ]);
}

function routeConnections(): void {
    global $token;
    $list = array_filter(readConns(), fn($conn) => tokenAllows($token, $conn['id']));
    respond(200, array_values(array_map('publicConn', $list)));
}

function routeDatabases(array $in, string $connId): void {
    respond(200, listDatabases(pdo(connArg($connId))));
}

function routeObjects(array $in, string $connId, string $db): void {
    respond(200, listObjects(pdo(connArg($connId)), $db));
}

function routeColumns(array $in, string $connId, string $db, string $table): void {
    respond(200, listColumns(pdo(connArg($connId)), $db, $table));
}

function routeDefinition(array $in): void {
    $conn = connArg(arg($in, 'conn'));
    $db   = arg($in, 'db');
    $type = strtoupper(arg($in, 'type'));
    $name = arg($in, 'name');
    if (!isset(SHOW_CREATE[$type])) apiError(400, 'bad_param', "Unknown type: $type");
    respond(200, ['type' => $type, 'name' => $name, 'sql' => showCreate(pdo($conn), $db, $type, $name)]);
}

// Runs a script (one or more statements separated by ';', DELIMITER supported).
// The SQL can come plain ("sql") or base64-encoded ("sql_base64") to get past web firewalls.
function routeQuery(array $in): void {
    global $token;
    $conn  = connArg(arg($in, 'conn'));
    $db    = arg($in, 'db', false);
    $limit = max(1, min(MAX_ROWS, intval($in['limit'] ?? 1000)));

    if (isset($in['sql_base64'])) {
        $sql = base64_decode((string)$in['sql_base64'], true);
        if ($sql === false) apiError(400, 'bad_param', "'sql_base64' is not valid base64");
    } else {
        $sql = arg($in, 'sql');
    }
    $stmts = splitSql($sql);
    if (!$stmts) apiError(400, 'missing_param', 'There is no SQL to run');

    // A read token is checked before running anything
    $readOnly = ($token['scope'] ?? '') !== 'write';
    if ($readOnly) {
        foreach ($stmts as $stmt) {
            if (!isReadStatement($stmt)) {
                apiError(403, 'read_only', 'This token can only run SELECT, SHOW, DESCRIBE, EXPLAIN, WITH, TABLE, VALUES and USE',
                    ['statement' => $stmt]);
            }
        }
    }

    set_time_limit(0);
    $pdo = pdo($conn, $db);
    // Second barrier for read tokens: MySQL itself rejects any write
    if ($readOnly) $pdo->exec('START TRANSACTION READ ONLY');
    $run = runScript($pdo, $stmts, $limit, $db);
    if ($readOnly) {
        try { $pdo->exec('ROLLBACK'); } catch (Throwable $exc) { /* the connection closes anyway */ }
    }

    $failed = hasErrors($run);
    writeLog([
        'time'    => date('c'),
        'token'   => $token['name'] ?? '',
        'scope'   => $token['scope'] ?? '',
        'ip'      => $_SERVER['REMOTE_ADDR'] ?? '',
        'conn'    => $conn['id'],
        'db'      => $db,
        'status'  => $failed ? 'error' : 'ok',
        'sql'     => $stmts,
        'skipped' => $run['skipped'],
    ]);

    $result = ['conn' => $conn['id'], 'read_only' => $readOnly] + $run;
    if ($failed) {
        $last = end($run['results']);
        apiError(422, 'sql_error', $last['error'] ?? 'SQL error', $result);
    }
    respond(200, $result);
}

// --- Bootstrap ----------------------------------------------------------------

if (PHP_SAPI === 'cli') {
    try {
        exit(cliMain($argv));
    } catch (Throwable $exc) {
        // Clean message instead of "Uncaught exception" with the stack trace
        exit(cliFail('Error: ' . $exc->getMessage()));
    }
}

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

// Authentication. With PHP-FPM/CGI the header arrives through the .htaccess rule (REDIRECT_...)
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$plainToken = preg_match('/^Bearer\s+(\S+)$/i', trim($authHeader), $match) ? $match[1] : '';
$token      = findToken($plainToken);
if ($token === null) apiError(401, 'auth_required', 'Invalid or missing token (Authorization: Bearer <token>)');

// Route: ?__route=... from the .htaccess rewrite, or PATH_INFO (restapi.php/v1/...)
$route  = trim($_GET['__route'] ?? $_SERVER['PATH_INFO'] ?? '', '/');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$query  = $_GET;
unset($query['__route']);

// [method, pattern, function]
$routes = [
    ['GET',  '#^v1$#',                                                  'routeIndex'],
    ['GET',  '#^v1/connections$#',                                      'routeConnections'],
    ['GET',  '#^v1/connections/([^/]+)/databases$#',                    'routeDatabases'],
    ['GET',  '#^v1/connections/([^/]+)/databases/([^/]+)/objects$#',    'routeObjects'],
    ['GET',  '#^v1/connections/([^/]+)/databases/([^/]+)/tables/([^/]+)/columns$#', 'routeColumns'],
    ['GET',  '#^v1/definition$#',                                       'routeDefinition'],
    ['POST', '#^v1/query$#',                                            'routeQuery'],
];

try {
    $pathFound = false;
    foreach ($routes as [$routeMethod, $pattern, $handler]) {
        if (!preg_match($pattern, $route, $params)) continue;
        $pathFound = true;
        if ($routeMethod !== $method) continue;

        if ($method === 'GET') {
            $in = $query;
        } else {
            $in = json_decode(file_get_contents('php://input'), true);
            if (!is_array($in)) apiError(400, 'bad_json', 'The body must be a JSON object');
        }

        // Apache and PATH_INFO already deliver the route decoded
        $handler($in, ...array_slice($params, 1));
    }

    if ($pathFound) apiError(405, 'method_not_allowed', "Method $method not allowed on /$route");
    apiError(404, 'not_found', "Unknown route: /$route");

} catch (PDOException $exc) {
    apiError(500, 'db_error', $exc->getMessage());
} catch (Throwable $exc) {
    apiError(500, 'server_error', $exc->getMessage());
}
