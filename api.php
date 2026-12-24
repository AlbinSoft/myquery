<?php
// JSON backend of the SPA. Every action is a POST to api.php?action=... with a JSON body.
// SQL travels base64-encoded so web application firewalls do not block it.

ini_set('display_errors', '0');   // a PHP notice must not break the JSON
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

// Constants and functions shared with restapi.php (connections, PDO, SQL, tokens)
require __DIR__ . '/lib.php';

// Update from GitHub (main branch)
const UPDATE_URL       = 'https://github.com/AlbinSoft/myquery/archive/refs/heads/main.zip';
const UPDATE_PROTECTED = ['connections.data.php', 'auth_config.php', 'restapi_tokens.php', 'restapi.log'];

function ok(mixed $data): void {
    echo json_encode(['ok' => true, 'data' => $data],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function fail(string $msg, ?string $code = null): void {
    echo json_encode(['ok' => false, 'error' => $msg, 'code' => $code], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// Reason of a failed upload. $error is null when PHP received no file at all.
function uploadProblem(?int $error): string {
    $limits = 'upload_max_filesize = ' . ini_get('upload_max_filesize') . ', post_max_size = ' . ini_get('post_max_size');
    $tmpDir = ini_get('upload_tmp_dir') ?: sys_get_temp_dir();
    return match ($error) {   // strict: null (no file) is not 0 (UPLOAD_ERR_OK)
        null                  => 'PHP received no file (file_uploads = ' . (ini_get('file_uploads') ? 'On' : 'Off') . ", $limits)",
        UPLOAD_ERR_INI_SIZE   => "a statement of the file is bigger than the limits ($limits)",
        UPLOAD_ERR_PARTIAL    => 'it arrived incomplete',
        UPLOAD_ERR_NO_TMP_DIR => "the temporary folder of PHP does not exist ($tmpDir)",
        UPLOAD_ERR_CANT_WRITE => "PHP cannot write in its temporary folder ($tmpDir)",
        UPLOAD_ERR_OK         => "PHP cannot read the file from its temporary folder ($tmpDir)",
        default               => "PHP upload error $error",
    };
}

function connOrFail(mixed $id): array {
    return findConn(readConns(), (string)$id) ?? fail('Connection not found');
}

function decodeSql(mixed $encoded): string {
    $sql = base64_decode((string)$encoded, true);
    if ($sql === false) fail('The SQL is not valid base64');
    return $sql;
}

// --- Update -------------------------------------------------------------------

function downloadFile(string $url, string $dest): void {
    if (function_exists('curl_init')) {
        $fh = fopen($dest, 'wb');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fh,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_FAILONERROR    => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_USERAGENT      => 'MyQuery-updater',
        ]);
        $okDl = curl_exec($ch);
        $err  = curl_error($ch);
        curl_close($ch);
        fclose($fh);
        if (!$okDl) throw new RuntimeException("Could not download the update: $err");
        return;
    }
    if (!ini_get('allow_url_fopen')) {
        throw new RuntimeException('Cannot download: the server has neither curl nor allow_url_fopen');
    }
    $ctx  = stream_context_create(['http' => ['user_agent' => 'MyQuery-updater', 'timeout' => 120]]);
    $data = @file_get_contents($url, false, $ctx);
    if ($data === false) throw new RuntimeException('Could not download the update');
    if (file_put_contents($dest, $data) === false) throw new RuntimeException('Could not save the download');
}

// Downloads the main zip and copies its content over the installation.
// Returns the number of files written.
function runUpdate(): int {
    if (!class_exists('ZipArchive')) throw new RuntimeException('The server does not have the PHP zip extension');
    if (!is_writable(__DIR__))       throw new RuntimeException('The application directory is not writable');

    // In the application folder: on some hostings PHP cannot write in the system temporary folder.
    // .htaccess blocks the access by URL to .tmp files.
    $zipPath = __DIR__ . '/update.' . bin2hex(random_bytes(8)) . '.tmp';
    try {
        downloadFile(UPDATE_URL, $zipPath);

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) throw new RuntimeException('The download is not a valid zip');

        // The zip contains a single root folder (myquery-main/)
        $first = $zip->getNameIndex(0);
        $root  = substr($first, 0, strpos($first, '/') + 1);
        if ($root === '' || $zip->locateName($root . 'api.php') === false) {
            $zip->close();
            throw new RuntimeException('The download does not contain a valid MyQuery version');
        }

        $files = 0;
        for ($idx = 0; $idx < $zip->numFiles; $idx++) {
            $name = $zip->getNameIndex($idx);
            if (!str_starts_with($name, $root)) continue;
            $rel  = substr($name, strlen($root));
            if ($rel === '' || str_ends_with($rel, '/')) continue;                // folders
            if (in_array($rel, UPDATE_PROTECTED, true)) continue;                 // local data
            if (str_contains($rel, '..') || str_contains($rel, '\\')) continue;   // suspicious paths

            $dest = __DIR__ . '/' . $rel;
            $dir  = dirname($dest);
            if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
                throw new RuntimeException("Could not create the folder $dir");
            }
            $content = $zip->getFromIndex($idx);
            if ($content === false) throw new RuntimeException("Could not read $rel from the zip");
            atomicWrite($dest, $content);
            if ($rel === 'update.sh') @chmod($dest, 0755);
            $files++;
        }
        $zip->close();
        return $files;
    } finally {
        @unlink($zipPath);
    }
}

// --- Authentication -----------------------------------------------------------

function readAuthHash(): ?string {
    if (!file_exists(AUTH_FILE)) return null;   // never configured: the first login sets it
    if (filesize(AUTH_FILE)===0) return null;   // never configured: the first login sets it
    $cfg = readPhpData(AUTH_FILE);
    if (!is_array($cfg) || empty($cfg['password_hash'])) {
        // The file exists but is corrupt/empty: it is not treated as "not configured"
        // (that would let anyone set a new password).
        throw new RuntimeException('auth_config.php exists but is corrupt or empty. Check it on the server.');
    }
    return $cfg['password_hash'];
}

function writeAuthHash(string $hash): void {
    writePhpData(AUTH_FILE, ['password_hash' => $hash]);
}

function denyAuth(): void {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Your session has expired. Log in again.', 'code' => 'auth_required']);
    exit;
}

// Own session name and cookie path: another PHP app on the same domain (MyDiff, a WordPress...)
// does not share the session nor its login.
$cookiePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
session_name('MYQUERYSID');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => $cookiePath,
    'httponly' => true,
    'samesite' => 'Strict',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();

// --- Action -------------------------------------------------------------------

$action = $_GET['action'] ?? '';
$body   = json_decode(file_get_contents('php://input'), true);
$body   = is_array($body) ? $body : [];

// 'login' and 'session_check' are the only actions available without a session
$publicActions = ['session_check', 'login'];
if (!in_array($action, $publicActions, true) && empty($_SESSION['myquery_auth'])) {
    denyAuth();
}

// Only login and logout write to the session. Releasing the lock lets a slow query
// run while the tree and the other tabs keep working.
if (!in_array($action, ['login', 'logout'], true)) session_write_close();

try {

    switch ($action) {

        // -- Authentication ----------------------------------------------------

        case 'session_check':
            ok(['authenticated' => !empty($_SESSION['myquery_auth']), 'configured' => readAuthHash() !== null]);

        case 'login': {
            $pass = (string)($body['password'] ?? '');
            $hash = readAuthHash();

            if ($hash === null) {
                // First start: this password becomes the master password
                if (strlen($pass) < 8) fail('The password must be at least 8 characters long');
                writeAuthHash(password_hash($pass, PASSWORD_DEFAULT));
                session_regenerate_id(true);
                $_SESSION['myquery_auth'] = true;
                ok(true);
            }

            $lockedUntil = $_SESSION['login_locked_until'] ?? 0;
            if (time() < $lockedUntil) fail('Too many attempts. Wait a few seconds.');

            if (password_verify($pass, $hash)) {
                unset($_SESSION['login_attempts'], $_SESSION['login_locked_until']);
                session_regenerate_id(true);
                $_SESSION['myquery_auth'] = true;
                ok(true);
            }

            $attempts = ($_SESSION['login_attempts'] ?? 0) + 1;
            $_SESSION['login_attempts'] = $attempts;
            if ($attempts >= 5) {
                $_SESSION['login_locked_until'] = time() + 30;
                $_SESSION['login_attempts']     = 0;
            }
            fail('Wrong password');
        }

        case 'logout':
            $_SESSION = [];
            session_destroy();
            ok(true);

        case 'change_password': {
            $hash = readAuthHash();
            if (!$hash || !password_verify((string)($body['old_password'] ?? ''), $hash)) fail('Wrong current password');
            $new = (string)($body['new_password'] ?? '');
            if (strlen($new) < 8) fail('The new password must be at least 8 characters long');
            writeAuthHash(password_hash($new, PASSWORD_DEFAULT));
            ok(true);
        }

        // -- Update ------------------------------------------------------------

        case 'update':
            ok(['files' => runUpdate()]);

        // -- Saved connections (passwords never go back to the browser) --------

        case 'connections':
            ok(array_map('publicConn', readConns()));

        case 'save_connection': {
            $conns = readConns();
            $id    = (string)($body['id'] ?? '');
            $old   = $id !== '' ? findConn($conns, $id) : null;
            $conn  = [
                'id'   => $old ? $id : uniqid('c', true),
                'name' => trim((string)($body['name'] ?? '')),
                'host' => trim((string)($body['host'] ?? '')),
                'port' => intval($body['port'] ?? 3306) ?: 3306,
                'user' => trim((string)($body['user'] ?? '')),
                // keep_pass: the password field was not touched while editing
                'pass' => $old && !empty($body['keep_pass']) ? $old['pass'] : (string)($body['pass'] ?? ''),
            ];
            if ($conn['name'] === '' || $conn['host'] === '') fail('Name and host are required');

            $found = false;
            foreach ($conns as &$item) {
                if ($item['id'] === $conn['id']) { $item = $conn; $found = true; break; }
            }
            unset($item);
            if (!$found) $conns[] = $conn;
            writeConns($conns);
            ok(publicConn($conn));
        }

        // Done here because the browser does not have the password.
        // Tokens limited to the original connection do not get access to the copy.
        case 'duplicate_connection': {
            $conns = readConns();
            $conn  = findConn($conns, (string)($body['id'] ?? '')) ?? fail('Connection not found');
            $copy  = ['id' => uniqid('c', true), 'name' => $conn['name'] . ' - copy'] + $conn;
            $conns[] = $copy;
            writeConns($conns);
            ok(publicConn($copy));
        }

        case 'delete_connection': {
            $id    = (string)($body['id'] ?? '');
            $conns = array_filter(readConns(), fn($conn) => $conn['id'] !== $id);
            writeConns($conns);
            removeConnFromTokens($id);
            ok(true);
        }

        case 'test_connection': {
            // Editing without touching the password: the saved one is used
            $old  = !empty($body['keep_pass']) ? findConn(readConns(), (string)($body['id'] ?? '')) : null;
            $test = [
                'host' => trim((string)($body['host'] ?? '')),
                'port' => intval($body['port'] ?? 3306) ?: 3306,
                'user' => trim((string)($body['user'] ?? '')),
                'pass' => $old ? $old['pass'] : (string)($body['pass'] ?? ''),
            ];
            ok(['version' => scalar(pdo($test), 'SELECT VERSION()')]);
        }

        // -- Object tree -------------------------------------------------------

        case 'databases':
            ok(listDatabases(pdo(connOrFail($body['conn'] ?? ''))));

        case 'objects': {
            $db = (string)($body['db'] ?? '');
            ok(listObjects(pdo(connOrFail($body['conn'] ?? '')), $db));
        }

        case 'columns': {
            $db    = (string)($body['db']    ?? '');
            $table = (string)($body['table'] ?? '');
            ok(listColumns(pdo(connOrFail($body['conn'] ?? '')), $db, $table));
        }

        case 'definition': {
            $db   = (string)($body['db']   ?? '');
            $type = strtoupper((string)($body['type'] ?? ''));
            $name = (string)($body['name'] ?? '');
            ok(['sql' => showCreate(pdo(connOrFail($body['conn'] ?? '')), $db, $type, $name)]);
        }

        // -- Queries -----------------------------------------------------------

        case 'query': {
            $conn  = connOrFail($body['conn'] ?? '');
            $db    = (string)($body['db'] ?? '');
            $limit = max(1, min(MAX_ROWS, intval($body['limit'] ?? 1000)));
            $stmts = splitSql(decodeSql($body['sql'] ?? ''));
            if (!$stmts) fail('There is no SQL to run');

            set_time_limit(0);
            ok(runScript(pdo($conn, $db), $stmts, $limit, $db));
        }

        // Runs a piece of a script file. Multipart instead of JSON: firewalls limit the size
        // of a normal body much more than the size of an uploaded file.
        case 'import': {
            // Where file uploads do not work, the client sends the piece again as a normal field
            $piece = $_POST['piece'] ?? null;
            if ($piece === null) {
                $error = $_FILES['piece']['error'] ?? null;
                $piece = $error === UPLOAD_ERR_OK ? @file_get_contents($_FILES['piece']['tmp_name']) : false;
                if ($piece === false) fail('The server did not accept the upload: ' . uploadProblem($error), 'upload_failed');
            }
            $conn = connOrFail($_POST['conn'] ?? '');
            $sql  = decodeSql($piece);
            if (str_starts_with($sql, "\x1F\x8B")) {   // gzip
                if (!function_exists('gzdecode')) fail('The server does not have the PHP zlib extension');
                $sql = gzdecode($sql);
                if ($sql === false) fail('The piece of the file arrived damaged');
            }
            $state = json_decode(decodeSql($_POST['state'] ?? ''), true);
            if (!is_array($state)) fail('Invalid import state');

            set_time_limit(0);
            $result = importChunk($conn, $sql, $state, !empty($_POST['final']), !empty($_POST['force']));
            // The client only keeps it and sends it back
            $result['db']    = $result['state']['db'] ?? null;
            $result['state'] = base64_encode(json_encode($result['state'], JSON_THROW_ON_ERROR));
            ok($result);
        }

        // Runs a read statement again without row limit and streams it as a file
        case 'export': {
            $conn   = connOrFail($body['conn'] ?? '');
            $db     = (string)($body['db'] ?? '');
            $format = $body['format'] ?? 'csv';
            $sql    = trim(decodeSql($body['sql'] ?? ''));
            if (!in_array($format, ['csv', 'json'], true)) fail("Unknown format: $format");
            if (!isReadStatement($sql)) fail('Only SELECT, SHOW, DESCRIBE, EXPLAIN and WITH statements can be exported');

            set_time_limit(0);
            $pdo  = pdo($conn, $db);
            $pdo->setAttribute(MYQ_ATTR_BUFFERED, false);
            $stmt = $pdo->query($sql);   // an error here still goes back as JSON
            $cols = [];
            for ($idx = 0; $idx < $stmt->columnCount(); $idx++) {
                $cols[] = ($stmt->getColumnMeta($idx) ?: [])['name'] ?? "col$idx";
            }

            $file = 'query-' . date('Ymd-His') . '.' . $format;
            header($format === 'csv' ? 'Content-Type: text/csv; charset=utf-8' : 'Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $file . '"');
            $out = fopen('php://output', 'wb');

            if ($format === 'csv') {
                fwrite($out, "\xEF\xBB\xBF");   // BOM: Excel opens the UTF-8 correctly
                fputcsv($out, $cols, ',', '"', '');
                while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                    fputcsv($out, array_map('cellValue', $row), ',', '"', '');
                }
            } else {
                fwrite($out, "[\n");
                $first = true;
                while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                    $line  = json_encode(array_combine($cols, array_map('cellValue', $row)),
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                    fwrite($out, ($first ? '' : ",\n") . $line);
                    $first = false;
                }
                fwrite($out, "\n]\n");
            }
            fclose($out);
            exit;
        }

        // -- REST API tokens ---------------------------------------------------

        case 'tokens':
            ok(publicTokens());

        case 'token_create': {
            $conns = $body['conns'] ?? null;   // null = every connection
            if ($conns !== null && !is_array($conns)) fail('conns must be a list of connection ids');
            $plain = createToken(trim((string)($body['name'] ?? '')), (string)($body['scope'] ?? 'read'), $conns);
            ok(['token' => $plain]);
        }

        case 'token_delete':
            if (!deleteToken((string)($body['name'] ?? ''))) fail('Token not found');
            ok(true);

        default:
            fail("Unknown action: $action");
    }

} catch (Throwable $exc) {
    fail($exc->getMessage());
}
