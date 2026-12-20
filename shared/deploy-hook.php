<?php
// deploy-hook.php — режим Webhook + HTTP (curl + tar.gz).
//
// Поддержка фильтра «только папки» (dirs_only).
// Для существующей установки БЕЗ переустановки:
//   1) замените этим файлом старый deploy-hook.php в корне сайта;
//   2) в .deploy/config.php у нужного репозитория добавьте 'dirs_only' => true,
//      например:  'myrepo' => ['url' => '...', 'target' => '...', 'branch' => 'main',
//                   'tar_url' => '', 'dirs_only' => true],
//   Если флага нет или он false — поведение прежнее, ничего не фильтруется.
define('DEPLOY_HOOK', 1);
define('BASE_DIR',    __DIR__ . '/.deploy');
define('CONFIG_FILE', BASE_DIR . '/config.php');
define('LOG_FILE',    BASE_DIR . '/webhook.log');
define('TMP_DIR',     BASE_DIR . '/tmp');
function log_msg(string $m): void {
    @file_put_contents(LOG_FILE, '[' . date('c') . '] ' . $m . "\n", FILE_APPEND | LOCK_EX);
}

function raw_request_body(): string {
    return (string)file_get_contents('php://input');
}

function get_payload_json(string $rawBody): array {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) return $decoded;
    // x-www-form-urlencoded: тело лежит в $_POST['payload']
    if (isset($_POST['payload'])) {
        $decoded = json_decode((string)$_POST['payload'], true);
        if (is_array($decoded)) return $decoded;
    }
    return [];
}

function verify_webhook_secret(array $cfg, string $rawBody, array $headers): bool {
    // GitHub: X-Hub-Signature-256 = sha256=HMAC(тело, secret)
    $gh = $_SERVER['HTTP_X_HUB_SIGNATURE_256']
       ?? $headers['X-Hub-Signature-256']
       ?? '';
    if ($gh !== '') {
        $expected = 'sha256=' . hash_hmac('sha256', $rawBody, (string)$cfg['secret']);
        return hash_equals($expected, (string)$gh);
    }
    // GitFlic: Gitflic-Webhook-Secret = plain secret
    $gf = $_SERVER['HTTP_GITFLIC_WEBHOOK_SECRET']
       ?? $headers['Gitflic-Webhook-Secret']
       ?? '';
    if ($gf !== '') {
        return hash_equals((string)$cfg['secret'], (string)$gf);
    }
    // GitLab: X-Gitlab-Token = plain secret
    $gl = $_SERVER['HTTP_X_GITLAB_TOKEN']
       ?? $headers['X-Gitlab-Token']
       ?? '';
    if ($gl !== '') {
        return hash_equals((string)$cfg['secret'], (string)$gl);
    }
    return false;
}

function http_download(string $url, string $dest, ?string $auth = null): bool {
    $fp = @fopen($dest, 'wb');
    if (!$fp) { log_msg("http_download: cannot open $dest"); return false; }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 180,
        CURLOPT_USERAGENT => 'deploy/1.0',
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    if ($auth) curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: ' . $auth]);
    $ok = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ctype = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $err = curl_error($ch);
    fclose($fp);
    if (!$ok || $code >= 400) {
        log_msg("curl fail code=$code err=$err url=$url");
        @unlink($dest); return false;
    }
    // Сервер отдаёт HTML/JSON вместо архива (логин, 404, нет прав) с кодом 200:
    // приватный репозиторий, неверная ветка или токен без нужного scope.
    if (stripos($ctype, 'text/') === 0 || stripos($ctype, 'application/json') === 0) {
        log_msg("not an archive: server returned $ctype");
        @unlink($dest); return false;
    }
    return true;
}

function build_tar_url(string $repo_url, string $branch): ?array {
    $u = parse_url($repo_url);
    if (!$u || empty($u['host'])) return null;
    $host = strtolower($u['host']);
    $user = $u['user'] ?? ''; $pass = $u['pass'] ?? '';
    $path = preg_replace('/\.git$/', '', trim($u['path'] ?? '', '/'));

    if ($host === 'github.com') {
        $t = $pass ?: $user;
        return ['url' => "https://api.github.com/repos/$path/tarball/$branch",
                'auth'=> $t ? 'Bearer ' . urldecode($t) : null];
    }
    if ($host === 'gitlab.com') {
        $t = $pass ?: $user;
        return ['url' => "https://gitlab.com/$path/-/archive/$branch/" . basename($path) . "-$branch.tar.gz",
                'auth'=> $t ? 'Bearer ' . urldecode($t) : null];
    }
    if (strpos($host, 'gitflic.ru') !== false) {
        $t = $pass ?: $user;
        $p = preg_replace('#^project/#', '', $path);
        return ['url' => "https://gitflic.ru/project/$p/file/getArchive?branch=" . rawurlencode($branch) . "&format=tar.gz",
                'auth'=> $t ? 'Bearer ' . urldecode($t) : null];
    }
    return null;
}

function extract_targz_to(string $path, string $target, bool $dirs_only = false): bool {
    $gz = @gzopen($path, 'rb');
    if (!$gz) { log_msg("gzopen fail: $path"); return false; }
    $data = '';
    while (!gzeof($gz)) {
        $chunk = gzread($gz, 65536);
        if ($chunk === false) break;
        $data .= $chunk;
    }
    gzclose($gz);
    return extract_tar_to($data, $target, $dirs_only);
}

function extract_tar_to(string $tar, string $target, bool $dirs_only = false): bool {
    $len = strlen($tar); $pos = 0; $prefix = null; $ok = true;
    while ($pos + 512 <= $len) {
        $block = substr($tar, $pos, 512);
        if (rtrim($block, "\0") === '') break;
        $name = rtrim(substr($block, 0, 100), "\0");
        $size_raw = trim(substr($block, 124, 12), "\0 ");
        $size = $size_raw === '' ? 0 : octdec($size_raw);
        $type = substr($block, 156, 1);
        $ustar_prefix = rtrim(substr($block, 345, 155), "\0");
        $pos += 512;
        $padded = $size + ((512 - ($size % 512)) % 512);
        if (in_array($type, ['x','g','L','K','5'], true)) { $pos += $padded; continue; }
        if ($type !== '' && $type !== '0') { $pos += $padded; continue; }
        $full = ($ustar_prefix !== '') ? ($ustar_prefix . '/' . $name) : $name;
        if ($prefix === null) {
            $s = strpos($full, '/');
            $prefix = ($s === false) ? '' : substr($full, 0, $s + 1);
        }
        $rel = $full;
        if ($prefix !== '' && strpos($rel, $prefix) === 0) $rel = substr($rel, strlen($prefix));
        if ($dirs_only && $rel !== '') {
            $slash = strpos($rel, '/');
            if ($slash === false) { $pos += $padded; continue; }
            if ($rel[0] === '.')  { $pos += $padded; continue; }
        }
        if ($rel !== '') {
            $dest = $target . '/' . $rel;
            $dir = dirname($dest);
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            $out = @fopen($dest, 'wb');
            if ($out) { fwrite($out, substr($tar, $pos, $size)); fclose($out); }
            else { log_msg("write fail: $dest"); $ok = false; }
        }
        $pos += $padded;
    }
    return $ok;
}

function deploy_repo(string $key, array $cfg): bool {
    $url = $cfg['url'] ?? ''; $target = $cfg['target'] ?? '';
    $branch = $cfg['branch'] ?? 'main'; $tarurl = $cfg['tar_url'] ?? '';
    $dirs_only = !empty($cfg['dirs_only']);
    if (!$url || !$target) { log_msg("$key: missing url/target"); return false; }
    $auth = null;
    if ($tarurl !== '') { $dl = $tarurl; }
    else {
        $info = build_tar_url($url, $branch);
        if (!$info) { log_msg("$key: cannot build tar url from $url"); return false; }
        $dl = $info['url']; $auth = $info['auth'];
    }
    if (!is_dir(TMP_DIR)) @mkdir(TMP_DIR, 0755, true);
    $tmp = TMP_DIR . '/' . $key . '-' . bin2hex(random_bytes(4)) . '.tar.gz';
    log_msg("$key: download $dl");
    if (!http_download($dl, $tmp, $auth)) { log_msg("$key: download failed"); return false; }
    log_msg("$key: downloaded " . filesize($tmp) . " bytes");
    log_msg("$key: extract -> $target");
    $ok = extract_targz_to($tmp, $target, $dirs_only);
    @unlink($tmp);
    log_msg($ok ? "$key: OK" : "$key: extract FAILED");
    return $ok;
}

function route_request(): void {
    $cfg = @include CONFIG_FILE;
    if (!is_array($cfg) || empty($cfg['repos'])) {
        http_response_code(500); exit('deploy not configured');
    }
    $rawBody = (string)file_get_contents('php://input');
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $payload = json_decode($rawBody, true);
    if (!is_array($payload) && isset($_POST['payload'])) {
        $payload = json_decode((string)$_POST['payload'], true);
    }
    if (is_array($payload) && ($payload['action'] ?? '') === 'TEST_WEBHOOK') {
        log_msg('TEST_WEBHOOK OK');
        header('Content-Type: text/plain'); echo 'ok'; exit;
    }

    // GitHub: X-Hub-Signature-256 (HMAC), GitFlic/GitLab: plain token
    $gh = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? $headers['X-Hub-Signature-256'] ?? '';
    $gf = $_SERVER['HTTP_GITFLIC_WEBHOOK_SECRET'] ?? $headers['Gitflic-Webhook-Secret'] ?? '';
    $gl = $_SERVER['HTTP_X_GITLAB_TOKEN'] ?? $headers['X-Gitlab-Token'] ?? '';

    $secret_ok = false;
    if ($gh !== '') {
        $secret_ok = hash_equals('sha256=' . hash_hmac('sha256', $rawBody, (string)$cfg['secret']), $gh);
    } elseif ($gf !== '') {
        $secret_ok = hash_equals((string)$cfg['secret'], $gf);
    } elseif ($gl !== '') {
        $secret_ok = hash_equals((string)$cfg['secret'], $gl);
    }

    if (!$secret_ok) {
        log_msg('SECRET FAIL gh=' . substr($gh, 0, 12) . ' gf_len=' . strlen($gf));
        http_response_code(403); exit('forbidden');
    }

    $key = $_GET['repo'] ?? '';
    if (!isset($cfg['repos'][$key])) {
        log_msg("unknown repo '$key'");
        http_response_code(400); exit('bad repo');
    }
    log_msg("Deploy $key");
    if (function_exists('set_time_limit')) @set_time_limit(180);
    $ok = deploy_repo($key, $cfg['repos'][$key]);
    log_msg($ok ? "Done $key" : "Failed $key");
    header('Content-Type: text/plain; charset=utf-8');
    echo $ok ? "ok: $key\n" : "fail: $key\n";
}
route_request();
