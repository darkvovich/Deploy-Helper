<?php

/**
 * deploy-install.php — универсальный UI-установщик деплоя для shared-хостинга.
 *
 * Три режима:
 *   1. Webhook + Git   — вебхук + git через shell. Мгновенно. Требует shell + git.
 *   2. Webhook + HTTP  — вебхук + скачивание .tar.gz через curl. Мгновенно. Требует curl + gzip.
 *   3. Cron + HTTP     — то же, но по расписанию. Для хостингов без вебхуков/SSH.
 *
 * ⚠️ УДАЛИТЕ ЭТОТ ФАЙЛ ПОСЛЕ УСТАНОВКИ.
 */

declare(strict_types=1);
define('DEPLOY_INSTALLER', 1);
session_start();

$BASE       = __DIR__;
$DEPLOY_DIR = $BASE . '/.deploy';

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

/* ============================================================ HELPERS ==== */

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** POSIX-экранирование аргумента — замена escapeshellarg(). */
function arg(string $s): string
{
    return "'" . str_replace("'", "'\\''", $s) . "'";
}

function available_shell_functions(): array
{
    $out = [];
    foreach (['shell_exec', 'exec', 'passthru', 'system', 'popen', 'proc_open'] as $f) {
        if (function_exists($f)) $out[] = $f;
    }
    return $out;
}

function has_shell(): bool
{
    return count(available_shell_functions()) > 0;
}
function has_curl(): bool
{
    return function_exists('curl_init');
}
function has_gz(): bool
{
    return function_exists('gzopen') && function_exists('gzread')
        && function_exists('gzeof')  && function_exists('gzclose');
}

function sh_exec(string $cmd): string
{
    $prefix = 'HOME=/tmp GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null ';
    $full   = $prefix . $cmd . ' 2>&1';
    if (function_exists('shell_exec')) return trim((string)@shell_exec($full));
    if (function_exists('exec')) {
        $o = [];
        @exec($full, $o);
        return trim(implode("\n", $o));
    }
    if (function_exists('passthru')) {
        ob_start();
        @passthru($full);
        return trim((string)ob_get_clean());
    }
    if (function_exists('system')) {
        ob_start();
        @system($full);
        return trim((string)ob_get_clean());
    }
    if (function_exists('popen')) {
        $h = @popen($full, 'r');
        if (!is_resource($h)) return '';
        $o = (string)stream_get_contents($h);
        @pclose($h);
        return trim($o);
    }
    if (function_exists('proc_open')) {
        $spec = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $p = @proc_open($full, $spec, $pipes);
        if (!is_resource($p)) return '';
        $o = (string)stream_get_contents($pipes[1]);
        $e = (string)stream_get_contents($pipes[2]);
        @fclose($pipes[1]);
        @fclose($pipes[2]);
        @proc_close($p);
        return trim($o . $e);
    }
    return '';
}

function can_write(): bool
{
    $test = __DIR__ . '/.deploy-write-test-' . bin2hex(random_bytes(4)) . '.tmp';
    $ok = @file_put_contents($test, 'x') !== false;
    if ($ok) @unlink($test);
    return $ok;
}

function env_caps(): array
{
    $shell     = available_shell_functions();
    $has_shell = !empty($shell);

    $git_ver = 'shell недоступен';
    $has_git = false;
    if ($has_shell) {
        $git_ver = sh_exec('git --version');
        $has_git = strpos($git_ver, 'git version') === 0;
        if ($git_ver === '') $git_ver = '(нет ответа)';
    }

    $curl = has_curl();
    $gz   = has_gz();
    $has_pitmaster = is_file(__DIR__ . '/.deploy/vendor/autoload.php');

    return [
        'has_shell'             => $has_shell,
        'shell_funcs'           => $shell,
        'has_git'               => $has_git,
        'git_version'           => $git_ver,
        'has_curl'              => $curl,
        'has_gz'                => $gz,
        'has_pitmaster'         => $has_pitmaster,
        'can_webhook_git'       => $has_shell && $has_git,
        'can_webhook_http'      => $curl && $gz,
        'can_cron_http'         => $curl && $gz,
        'can_webhook_pitmaster' => $has_pitmaster,
        'write_ok'              => can_write(),
    ];
}

/**
 * Выгрузка режима Webhook + Pitmaster по кнопке, без shell:
 * использует .deploy/vendor/autoload.php (pitmaster/pitmaster).
 * Принимает: конфигурацию (.deploy/config.php), путь к папке .deploy.
 * Возвращает: [ключ => ['ok' => bool, 'target' => string, 'out' => string]].
 */
function deploy_pitmaster_now(array $cfg, string $deploy_dir): array
{
    $autoload = $deploy_dir . '/vendor/autoload.php';
    $log_file = $deploy_dir . '/webhook.log';
    $results  = [];

    if (!is_file($autoload)) {
        foreach (($cfg['repos'] ?? []) as $key => $r) {
            $results[$key] = [
                'ok'     => false,
                'target' => $r['target'] ?? '',
                'out'    => 'ERR: не найден ' . $autoload,
            ];
        }
        return $results;
    }

    require_once $autoload;

    foreach (($cfg['repos'] ?? []) as $key => $r) {
        $url    = (string)($r['url'] ?? '');
        $branch = (string)($r['branch'] ?? 'master');
        $target = (string)($r['target'] ?? '');
        $ok     = false;
        $out    = '';
        try {
            if (\Pitmaster\Pitmaster::isRepository($target)) {
                $repo = \Pitmaster\Pitmaster::open($target);
                $repo->fetch('origin');
                $repo->reset('refs/remotes/origin/' . $branch, 'hard');
            } else {
                if (!is_dir($target)) @mkdir($target, 0755, true);
                $repo = \Pitmaster\Pitmaster::clone($url, $target);
            }
            $ok  = true;
            $out = "OK ($branch)";
        } catch (Throwable $e) {
            $out = 'ERR: ' . $e->getMessage();
        }

        $results[$key] = ['ok' => $ok, 'target' => $target, 'out' => $out];
        @file_put_contents(
            $log_file,
            '[' . date('c') . '] button-deploy ' . $key . ' ' . ($ok ? 'OK' : 'FAIL') . ': ' . $out . "\n",
            FILE_APPEND | LOCK_EX
        );
    }
    return $results;
}

/**
 * Выгрузка HTTP-режимов по кнопке, без shell: библиотека common_http_lib()
 * пишется во временный файл, подключается и вызывает deploy_repo() по репозиториям.
 * Принимает: конфигурацию (.deploy/config.php), путь к папке .deploy.
 * Возвращает: [ключ => ['ok' => bool, 'target' => string, 'out' => string]].
 */
function deploy_http_now(array $cfg, string $deploy_dir): array
{
    $log_file = $deploy_dir . '/' . (($cfg['mode'] ?? '') === 'cron-http' ? 'deploy.log' : 'webhook.log');
    $tmp_dir  = $deploy_dir . '/tmp';
    if (!is_dir($tmp_dir)) @mkdir($tmp_dir, 0755, true);

    $lib_file = $tmp_dir . '/lib-' . bin2hex(random_bytes(4)) . '.php';
    if (@file_put_contents($lib_file, "<?php\n" . common_http_lib()) === false) {
        return ['(lib)' => ['ok' => false, 'target' => '', 'out' => 'не удалось записать ' . $lib_file]];
    }
    define('DEPLOY_CLI', 1);
    define('BASE_DIR', $deploy_dir);
    define('CONFIG_FILE', $deploy_dir . '/config.php');
    define('LOG_FILE', $log_file);
    define('TMP_DIR', $tmp_dir);
    require $lib_file;
    @unlink($lib_file);

    $results = [];
    foreach ($cfg['repos'] as $key => $r) {
        clearstatcache(true, $log_file);
        $start = is_file($log_file) ? (int)filesize($log_file) : 0;
        $ok = deploy_repo((string)$key, $r);
        @file_put_contents(
            $log_file,
            '[' . date('c') . '] button-deploy ' . $key . ' ' . ($ok ? 'OK' : 'FAIL') . "\n",
            FILE_APPEND | LOCK_EX
        );
        clearstatcache(true, $log_file);
        $tail = '';
        if (is_file($log_file) && filesize($log_file) > $start) {
            $fh = @fopen($log_file, 'rb');
            if ($fh) {
                fseek($fh, $start);
                $tail = trim((string)stream_get_contents($fh));
                fclose($fh);
            }
        }
        $results[$key] = [
            'ok'     => $ok,
            'target' => (string)($r['target'] ?? ''),
            'out'    => $tail,
        ];
    }
    return $results;
}

/* =================================================== EXISTING CONFIG ==== */

$existing_cfg = null;
if (file_exists($DEPLOY_DIR . '/config.php')) {
    $loaded = @include $DEPLOY_DIR . '/config.php';
    if (is_array($loaded)) $existing_cfg = $loaded;
}

/* ====================================================== INSTALL LOGIC ==== */

$errors    = [];
$success   = false;
$installed = null;
$inst_mode = null;
$deploy_done    = false;
$deploy_results = [];
$deploy_mode    = '';
$diag_done      = false;
$diag_result    = null;
$caps      = env_caps();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'deploy') {
    $deploy_mode = (string)($existing_cfg['mode'] ?? '');
    if (($_POST['csrf'] ?? '') !== $_SESSION['csrf']) {
        $errors[] = 'CSRF token mismatch — обновите страницу';
    } elseif (!$existing_cfg || !in_array($deploy_mode, ['webhook-git', 'webhook-http', 'cron-http', 'webhook-pitmaster'], true)
        || empty($existing_cfg['repos'])) {
        $errors[] = 'Нет установленной конфигурации — выгрузить нечего';
    } elseif ($deploy_mode === 'webhook-git') {
        if (function_exists('set_time_limit')) @set_time_limit(180);
        $script = $DEPLOY_DIR . '/pull-deploy.sh';
        foreach ($existing_cfg['repos'] as $key => $r) {
            $repo_path = $DEPLOY_DIR . '/' . $key . '.git';
            $out = sh_exec('sh ' . arg($script) . ' ' . arg($repo_path));
            $bad = preg_match('/(^|\n)\s*(fatal|error):/i', $out) === 1
                || strpos($out, 'ERR:') !== false
                || strpos($out, 'OK') === false;
            $deploy_results[$key] = [
                'ok'     => !$bad,
                'target' => $r['target'] ?? '',
                'out'    => $out,
            ];
            @file_put_contents(
                $DEPLOY_DIR . '/webhook.log',
                '[' . date('c') . '] button-deploy ' . $key . ' ' . ($bad ? 'FAIL' : 'OK') . ":\n" . $out . "\n",
                FILE_APPEND | LOCK_EX
            );
        }
        $deploy_done = true;
    } elseif ($deploy_mode === 'webhook-pitmaster') {
        if (function_exists('set_time_limit')) @set_time_limit(180);
        $deploy_results = deploy_pitmaster_now($existing_cfg, $DEPLOY_DIR);
        $deploy_done = true;
    } else {
        if (function_exists('set_time_limit')) @set_time_limit(180);
        $deploy_results = deploy_http_now($existing_cfg, $DEPLOY_DIR);
        $deploy_done = true;
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'diagnose') {
    if (($_POST['csrf'] ?? '') !== $_SESSION['csrf']) {
        $errors[] = 'CSRF token mismatch — обновите страницу';
    } else {
        $diag_cfg = null;
        if (file_exists($DEPLOY_DIR . '/config.php')) {
            $loaded_cfg = @include $DEPLOY_DIR . '/config.php';
            if (is_array($loaded_cfg)) $diag_cfg = $loaded_cfg;
        }
        if (!$diag_cfg || empty($diag_cfg['repos'])) {
            $errors[] = 'Нет установленной конфигурации — диагностировать нечего';
        } else {
            $diag_result = collect_diagnostics($diag_cfg, $DEPLOY_DIR);
            $diag_done   = true;
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $inst_mode = (string)($_POST['mode'] ?? '');
    $mode_ok   = in_array($inst_mode, ['webhook-git', 'webhook-http', 'cron-http', 'webhook-pitmaster'], true);

    if (($_POST['csrf'] ?? '') !== $_SESSION['csrf']) {
        $errors[] = 'CSRF token mismatch — обновите страницу';
    } elseif (!$mode_ok) {
        $errors[] = 'Неизвестный режим установки';
    } else {
        $secret    = trim((string)($_POST['secret'] ?? ''));
        $repos_raw = $_POST['repos'] ?? [];
        $needs_secret = in_array($inst_mode, ['webhook-git', 'webhook-http', 'webhook-pitmaster'], true);

        if ($needs_secret && strlen($secret) < 16) {
            $errors[] = 'Секрет слишком короткий — минимум 16 символов';
        }
        if ($inst_mode === 'webhook-git'  && !$caps['can_webhook_git']) {
            $errors[] = 'Режим Webhook+Git недоступен на этом сервере';
        }
        if ($inst_mode === 'webhook-http' && !$caps['can_webhook_http']) {
            $errors[] = 'Режим Webhook+HTTP недоступен (нужны curl + gzip)';
        }
        if ($inst_mode === 'cron-http'    && !$caps['can_cron_http']) {
            $errors[] = 'Режим Cron+HTTP недоступен (нужны curl + gzip)';
        }
        if ($inst_mode === 'webhook-pitmaster' && !$caps['can_webhook_pitmaster']) {
            $errors[] = 'Режим Webhook+Pitmaster недоступен (не найден .deploy/vendor/autoload.php)';
        }

        $repos     = [];
        $used_keys = [];

        foreach ($repos_raw as $i => $r) {
            if (empty($r['enable'])) continue;

            $key    = trim((string)($r['key']    ?? ''));
            $url    = trim((string)($r['url']    ?? ''));
            $target = trim((string)($r['target'] ?? ''));
            $branch = trim((string)($r['branch'] ?? 'main')) ?: 'main';
            $tarurl = trim((string)($r['tarurl'] ?? ''));
            $dirs_only = !empty($r['dirs_only']);

            if ($key === '' || $url === '' || $target === '') {
                $errors[] = 'Строка #' . ($i + 1) . ': заполните ключ, URL и папку';
                continue;
            }
            if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/i', $key)) {
                $errors[] = "Ключ '$key' невалиден (буквы/цифры/-/_ , до 32)";
                continue;
            }
            if (isset($used_keys[$key])) {
                $errors[] = "Ключ '$key' повторяется";
                continue;
            }
            $used_keys[$key] = true;

            if ($target[0] !== '/') {
                $target = $BASE . '/' . ltrim($target, '/');
            }
            $target = rtrim($target, '/');

            $repos[$key] = [
                'url'       => $url,
                'target'    => $target,
                'branch'    => $branch,
                'tar_url'   => $tarurl,
                'dirs_only' => $dirs_only,
            ];
        }

        if (!$repos && !$errors) $errors[] = 'Добавьте хотя бы один репозиторий';

        if (!$errors) {
            try {
                if (!is_dir($DEPLOY_DIR)) {
                    if (!@mkdir($DEPLOY_DIR, 0755, true)) {
                        throw new Exception('Не удалось создать ' . $DEPLOY_DIR);
                    }
                }
                @chmod($DEPLOY_DIR, 0755);
                @file_put_contents($DEPLOY_DIR . '/.htaccess', "Require all denied\n");
                @chmod($DEPLOY_DIR . '/.htaccess', 0644);

                /* config.php — общий */
                $cfg_data = [
                    'mode'   => $inst_mode,
                    'secret' => $secret,
                    'repos'  => $repos,
                ];
                $cfg_php =
                    "<?php\n"
                    . "if (!defined('DEPLOY_INSTALLER') && !defined('DEPLOY_HOOK') && !defined('DEPLOY_CLI')) {\n"
                    . "    http_response_code(403); exit;\n"
                    . "}\n"
                    . "return " . var_export($cfg_data, true) . ";\n";
                @file_put_contents($DEPLOY_DIR . '/config.php', $cfg_php);
                @chmod($DEPLOY_DIR . '/config.php', 0640);

                /* ============== РЕЖИМ 1: WEBHOOK + GIT ============== */
                if ($inst_mode === 'webhook-git') {
                    $pull_script = "#!/bin/sh\n"
                        . "set -e\n"
                        . "REPO=\"\$1\"\n"
                        . "if [ -z \"\$REPO\" ] || [ ! -d \"\$REPO\" ]; then\n"
                        . "    echo \"ERR: no repo path\"\n    exit 1\nfi\n"
                        . "TARGET=\$(git --git-dir=\"\$REPO\" config --get deploy.target || true)\n"
                        . "BRANCH=\$(git --git-dir=\"\$REPO\" config --get deploy.branch || echo \"main\")\n"
                        . "if [ -z \"\$TARGET\" ]; then\n    echo \"ERR: no deploy.target\"\n    exit 1\nfi\n"
                        . "echo \"Fetch \$BRANCH\"\n"
                        . "if ! git --git-dir=\"\$REPO\" fetch --no-tags origin \"+refs/heads/\$BRANCH:refs/heads/\$BRANCH\"; then\n"
                        . "    echo \"ERR: fetch failed (branch '\$BRANCH'?)\"\n    exit 1\nfi\n"
                        . "echo \"Deploy \$BRANCH -> \$TARGET\"\n"
                        . "mkdir -p \"\$TARGET\"\n"
                        . "git --git-dir=\"\$REPO\" --work-tree=\"\$TARGET\" reset --hard \"\$BRANCH\"\n"
                        . "echo \"OK\"\n";
                    @file_put_contents($DEPLOY_DIR . '/pull-deploy.sh', $pull_script);
                    @chmod($DEPLOY_DIR . '/pull-deploy.sh', 0755);

                    foreach ($repos as $key => $r) {
                        $repo_path = $DEPLOY_DIR . '/' . $key . '.git';
                        if (is_dir($repo_path)) {
                            sh_exec('git --git-dir=' . arg($repo_path)
                                . ' remote set-url origin ' . arg($r['url']));
                        } else {
                            $out = sh_exec('git clone --bare '
                                . arg($r['url']) . ' ' . arg($repo_path));
                            if (!is_dir($repo_path)) {
                                throw new Exception("Не удалось клонировать '$key': $out");
                            }
                        }
                        sh_exec('git --git-dir=' . arg($repo_path)
                            . ' config deploy.target ' . arg($r['target']));
                        sh_exec('git --git-dir=' . arg($repo_path)
                            . ' config deploy.branch ' . arg($r['branch']));
                        sh_exec('git --git-dir=' . arg($repo_path)
                            . ' config remote.origin.mirror false');
                        sh_exec('git --git-dir=' . arg($repo_path)
                            . ' config remote.origin.fetch '
                            . arg('+refs/heads/' . $r['branch'] . ':refs/heads/' . $r['branch']));
                        sh_exec('git --git-dir=' . arg($repo_path)
                            . ' config fetch.prune false');
                        sh_exec('chmod -R 775 ' . arg($repo_path));
                        sh_exec('find ' . arg($repo_path)
                            . ' -type f -exec chmod 664 {} \\;');
                    }

                    if (!file_exists($DEPLOY_DIR . '/webhook.log')) @touch($DEPLOY_DIR . '/webhook.log');
                    @chmod($DEPLOY_DIR . '/webhook.log', 0666);

                    @file_put_contents($BASE . '/deploy-hook.php', build_hook_git());
                    @chmod($BASE . '/deploy-hook.php', 0644);
                }

                /* ============== РЕЖИМ 2: WEBHOOK + HTTP ============== */ elseif ($inst_mode === 'webhook-http') {
                    @mkdir($DEPLOY_DIR . '/tmp', 0755, true);
                    if (!file_exists($DEPLOY_DIR . '/webhook.log')) @touch($DEPLOY_DIR . '/webhook.log');
                    @chmod($DEPLOY_DIR . '/webhook.log', 0666);

                    @file_put_contents($BASE . '/deploy-hook.php', build_hook_http());
                    @chmod($BASE . '/deploy-hook.php', 0644);
                }

                /* ============== РЕЖИМ 3: CRON + HTTP ============== */ elseif ($inst_mode === 'cron-http') {
                    @mkdir($DEPLOY_DIR . '/tmp', 0755, true);
                    if (!file_exists($DEPLOY_DIR . '/deploy.log')) @touch($DEPLOY_DIR . '/deploy.log');
                    @chmod($DEPLOY_DIR . '/deploy.log', 0666);

                    @file_put_contents($DEPLOY_DIR . '/pull-all.php', build_pull_all());
                    @chmod($DEPLOY_DIR . '/pull-all.php', 0644);
                }

                /* ============== РЕЖИМ 4: WEBHOOK + PITMASTER ============== */ elseif ($inst_mode === 'webhook-pitmaster') {
                    if (!file_exists($DEPLOY_DIR . '/webhook.log')) @touch($DEPLOY_DIR . '/webhook.log');
                    @chmod($DEPLOY_DIR . '/webhook.log', 0666);

                    @file_put_contents($BASE . '/deploy-hook.php', build_hook_pitmaster());
                    @chmod($BASE . '/deploy-hook.php', 0644);
                }

                $success   = true;
                $installed = $cfg_data;
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }
    }
}

/* ======================================================== GENERATORS ==== */

function common_http_lib(): string
{
    return <<<'LIB'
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
LIB;
}

function build_hook_git(): string
{
    $out = <<<'PHP'
<?php
// deploy-hook.php — режим Webhook + Git (shell + git).
// Внимание: чекбокс «Папки» (dirs_only) в этом режиме не применяется —
// он работает только в режимах HTTP (Webhook + HTTP / Cron + HTTP).
define('DEPLOY_HOOK', 1);
define('BASE_DIR',    __DIR__ . '/.deploy');
define('CONFIG_FILE', BASE_DIR . '/config.php');
define('LOG_FILE',    BASE_DIR . '/webhook.log');

function log_msg(string $m): void {
    @file_put_contents(LOG_FILE, '[' . date('c') . '] ' . $m . "\n", FILE_APPEND | LOCK_EX);
}

function arg(string $s): string {
    return "'" . str_replace("'", "'\\''", $s) . "'";
}

function sh_exec(string $cmd): string {
    $prefix = 'HOME=/tmp GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null ';
    $full = $prefix . $cmd . ' 2>&1';
    if (function_exists('shell_exec')) return trim((string)@shell_exec($full));
    if (function_exists('exec')) { $o=[]; @exec($full,$o); return trim(implode("\n",$o)); }
    if (function_exists('passthru')) { ob_start(); @passthru($full); return trim((string)ob_get_clean()); }
    if (function_exists('system'))   { ob_start(); @system($full);   return trim((string)ob_get_clean()); }
    if (function_exists('popen')) {
        $h=@popen($full,'r'); if(!is_resource($h)) return '';
        $o=(string)stream_get_contents($h); @pclose($h); return trim($o);
    }
    if (function_exists('proc_open')) {
        $spec=[1=>['pipe','w'],2=>['pipe','w']];
        $p=@proc_open($full,$spec,$pipes);
        if(!is_resource($p)) return '';
        $o=(string)stream_get_contents($pipes[1]); $e=(string)stream_get_contents($pipes[2]);
        @fclose($pipes[1]); @fclose($pipes[2]); @proc_close($p);
        return trim($o.$e);
    }
    return '';
}

$headers = function_exists('getallheaders') ? getallheaders() : [];
$key = $_GET['repo'] ?? '';
// Лог входящего хука — до проверки секрета, чтобы в журнале был виден каждый запрос.
$log_key = preg_replace('/[^A-Za-z0-9._-]/', '', (string)$key);
log_msg('Deploy ' . ($log_key !== '' ? $log_key : '(no repo)') . ' (git)');

$cfg = @include CONFIG_FILE;
if (!is_array($cfg) || empty($cfg['secret']) || empty($cfg['repos'])) {
    http_response_code(500); exit('deploy not configured');
}

$rawBody = file_get_contents('php://input');
$payload = json_decode((string)$rawBody, true);
if (is_array($payload) && ($payload['action'] ?? '') === 'TEST_WEBHOOK') {
    log_msg('TEST_WEBHOOK OK');
    header('Content-Type: text/plain'); echo 'ok'; exit;
}

$provided = $_SERVER['HTTP_GITFLIC_WEBHOOK_SECRET']
         ?? $headers['Gitflic-Webhook-Secret'] ?? '';
if (!hash_equals((string)$cfg['secret'], (string)$provided)) {
    log_msg('SECRET FAIL git');
    http_response_code(403); exit('forbidden');
}

if (!isset($cfg['repos'][$key])) {
    log_msg("unknown repo '$key'");
    http_response_code(400); exit('bad repo');
}

$repo_path = BASE_DIR . '/' . $key . '.git';
$script    = BASE_DIR . '/pull-deploy.sh';
$out = sh_exec('sh ' . arg($script) . ' ' . arg($repo_path));
log_msg("OUTPUT:\n" . ($out !== '' ? $out : '(empty)'));
log_msg("Done $key");
header('Content-Type: text/plain; charset=utf-8');
echo $out;
PHP;
    return rtrim($out, "\n") . "\n";
}


/**
 * Генерирует deploy-hook.php для режима Webhook + Pitmaster (только GitFlic, без shell).
 * Принимает: ничего.
 * Возвращает: PHP-код файла deploy-hook.php.
 */
function build_hook_pitmaster(): string
{
    return <<<'PHP'
<?php
// deploy-hook.php — режим Webhook + Pitmaster (только GitFlic, без shell).
define('DEPLOY_HOOK', 1);
define('BASE_DIR',    __DIR__ . '/.deploy');
define('CONFIG_FILE', BASE_DIR . '/config.php');
define('LOG_FILE',    BASE_DIR . '/webhook.log');

function log_msg(string $m): void {
    @file_put_contents(LOG_FILE, '[' . date('c') . '] ' . $m . "\n", FILE_APPEND | LOCK_EX);
}

$headers = function_exists('getallheaders') ? getallheaders() : [];
$key = $_GET['repo'] ?? '';
$log_key = preg_replace('/[^A-Za-z0-9._-]/', '', (string)$key);
log_msg('Deploy ' . ($log_key !== '' ? $log_key : '(no repo)') . ' (pitmaster)');

$cfg = @include CONFIG_FILE;
if (!is_array($cfg) || empty($cfg['secret']) || empty($cfg['repos'])) {
    http_response_code(500); exit('deploy not configured');
}

$rawBody = file_get_contents('php://input');
$payload = json_decode((string)$rawBody, true);
if (is_array($payload) && ($payload['action'] ?? '') === 'TEST_WEBHOOK') {
    log_msg('TEST_WEBHOOK OK');
    header('Content-Type: text/plain'); echo 'ok'; exit;
}

$provided = $_SERVER['HTTP_GITFLIC_WEBHOOK_SECRET']
         ?? $headers['Gitflic-Webhook-Secret'] ?? '';
if (!hash_equals((string)$cfg['secret'], (string)$provided)) {
    log_msg('SECRET FAIL');
    http_response_code(403); exit('invalid secret');
}

if ($key === '' || !isset($cfg['repos'][$key])) {
    log_msg('UNKNOWN REPO: ' . $log_key);
    http_response_code(404); exit('unknown repo');
}

$autoload = BASE_DIR . '/vendor/autoload.php';
if (!is_file($autoload)) {
    log_msg('ERR: missing ' . $autoload);
    http_response_code(500); exit('pitmaster not installed');
}
require_once $autoload;

$r      = $cfg['repos'][$key];
$url    = (string)($r['url'] ?? '');
$branch = (string)($r['branch'] ?? 'master');
$target = (string)($r['target'] ?? '');

try {
    if (\Pitmaster\Pitmaster::isRepository($target)) {
        $repo = \Pitmaster\Pitmaster::open($target);
        $repo->fetch('origin');
        $repo->reset('refs/remotes/origin/' . $branch, 'hard');
    } else {
        if (!is_dir($target)) @mkdir($target, 0755, true);
        $repo = \Pitmaster\Pitmaster::clone($url, $target);
    }
    log_msg("$key: OK ($branch)");
    header('Content-Type: text/plain'); echo 'ok';
} catch (Throwable $e) {
    log_msg("$key: ERR " . $e->getMessage());
    http_response_code(500); echo 'error';
}
PHP;
}

function build_hook_http(): string
{
    $lib = common_http_lib();
    $head = <<<'PHP'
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

PHP;
    $tail = "\nroute_request();\n";
    return $head . $lib . $tail;
}

function build_pull_all(): string
{
    $lib = common_http_lib();
    $head = <<<'PHP'
<?php
// pull-all.php — CLI, режим Cron + HTTP.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('DEPLOY_CLI',  1);
define('BASE_DIR',    __DIR__);
define('CONFIG_FILE', BASE_DIR . '/config.php');
define('LOG_FILE',    BASE_DIR . '/deploy.log');
define('TMP_DIR',     BASE_DIR . '/tmp');

PHP;
    $tail = <<<'PHP'

$cfg = @include CONFIG_FILE;
if (!is_array($cfg) || empty($cfg['repos'])) { log_msg('config missing'); exit(1); }
if (!is_dir(TMP_DIR)) @mkdir(TMP_DIR, 0755, true);
foreach ($cfg['repos'] as $key => $r) {
    deploy_repo($key, $r);
}
log_msg('Done');
PHP;
    return $head . $lib . $tail;
}

/* ====================================================== DIAGNOSTICS ==== */

/**
 * Проверяет, может ли PHP создавать и удалять файлы в каталоге.
 * Принимает: путь к каталогу. Возвращает: true — запись и удаление возможны.
 */
function diag_dir_writable(string $dir): bool
{
    if (!is_dir($dir)) return false;
    $test = $dir . '/.deploy-diag-' . bin2hex(random_bytes(4)) . '.tmp';
    $ok = @file_put_contents($test, 'x') !== false;
    if ($ok) @unlink($test);
    return $ok;
}

/**
 * Разбивает вывод команды на строки без пустых.
 * Принимает: строку вывода. Возвращает: массив строк.
 */
function diag_lines(string $raw): array
{
    if (trim($raw) === '') return [];
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
        if ($line !== '') $out[] = $line;
    }
    return $out;
}

/**
 * Ограничивает длину списка файлов в выводе диагностики.
 * Принимает: массив строк, максимальное число строк. Возвращает: усечённый массив строк.
 */
function diag_list(array $items, int $max = 60): array
{
    $items = array_values($items);
    $total = count($items);
    if ($total <= $max) return $items;
    $cut = array_slice($items, 0, $max);
    $cut[] = '... и ещё ' . ($total - $max) . ' файлов';
    return $cut;
}

/**
 * Выполняет команду и определяет, отработала ли она без ошибок.
 * Принимает: строку команды. Возвращает: ['ok' => bool, 'out' => string].
 */
function diag_run(string $cmd): array
{
    $out = sh_exec($cmd);
    $markers = ['fatal:', 'not recognized', 'No such file', 'not found', 'Permission denied', 'command not found', 'cannot be run'];
    foreach ($markers as $m) {
        if (stripos($out, $m) !== false) return ['ok' => false, 'out' => $out];
    }
    return ['ok' => true, 'out' => $out];
}

/**
 * Возвращает листинг каталога с правами: сначала строка каталога, затем содержимое.
 * Принимает: путь к каталогу. Возвращает: массив строк.
 */
function diag_dir_listing(string $dir): array
{
    $ls = diag_run('ls -ld ' . arg($dir));
    if (!$ls['ok']) return ['не удалось выполнить ls -ld ' . $dir];
    $la = diag_run('ls -la ' . arg($dir) . ' | head -60');
    if (!$la['ok']) return array_merge(diag_lines($ls['out']), ['---', 'не удалось выполнить ls -la ' . $dir]);
    return array_merge(diag_lines($ls['out']), ['---'], diag_lines($la['out']));
}

/**
 * Ищет в логе деплоя последний задеплоенный коммит конкретного репозитория.
 * Лог общий для всех репозиториев, поэтому коммит ищется только внутри блока,
 * относящегося к нужному репозиторию (маркеры «button-deploy <repo>» и «Deploy <repo> (»).
 * Принимает: массив строк лога, ключ репозитория. Возвращает: ['hash' => string, 'msg' => string].
 */
function diag_deployed_commit(array $log_lines, string $key): array
{
    $cur  = '';
    $hash = '';
    $msg  = '';
    foreach ($log_lines as $l) {
        if (preg_match('/button-deploy (\S+)/', $l, $m)) { $cur = $m[1]; continue; }
        if (preg_match('/Deploy (\S+) \(/', $l, $m)) { $cur = $m[1]; continue; }
        if (preg_match('/HEAD is now at ([0-9a-f]{7,40})\s*(.*)$/', $l, $m)) {
            if ($cur === $key) { $hash = $m[1]; $msg = trim($m[2]); }
        }
    }
    return ['hash' => $hash, 'msg' => $msg];
}

/**
 * Диагностика одного репозитория в режиме Webhook + Git.
 * Принимает: ключ репозитория, путь к bare-репозиторию, целевую папку, имя ветки, путь к логу деплоя.
 * Возвращает: ['blocks' => [['title' => string, 'lines' => string[]], ...], 'warns' => string[]].
 */
function diag_git_repo(string $key, string $repo_path, string $target, string $branch, string $log_file): array
{
    if (!is_dir($repo_path)) {
        return ['blocks' => [], 'warns' => ['Bare-репозиторий не найден: ' . $repo_path]];
    }

    $cmds = [
        'symbolic-ref HEAD'   => 'git --git-dir=' . arg($repo_path) . ' symbolic-ref HEAD',
        'ls-tree ' . $branch  => 'git --git-dir=' . arg($repo_path) . ' ls-tree -r --name-only ' . arg($branch),
        'ls-files'            => 'git --git-dir=' . arg($repo_path) . ' ls-files',
        'ls-files -o'         => 'git --git-dir=' . arg($repo_path) . ' --work-tree=' . arg($target) . ' ls-files -o --exclude-standard',
    ];
    $res    = [];
    $failed = [];
    foreach ($cmds as $name => $cmd) {
        $r = diag_run($cmd);
        $res[$name] = $r;
        if (!$r['ok']) {
            $first = strtok($r['out'], "\n");
            $failed[] = $name . ' → ' . trim((string)$first);
        }
    }
    if ($failed) {
        return ['blocks' => [], 'warns' => array_merge(
            ['Команды git не выполнились (нет shell-доступа или команда недоступна на сервере):'],
            $failed
        )];
    }

    $head_raw    = trim($res['symbolic-ref HEAD']['out']);
    $head_branch = (strpos($head_raw, 'refs/heads/') === 0) ? substr($head_raw, strlen('refs/heads/')) : $head_raw;

    $idx_files    = diag_lines($res['ls-files']['out']);
    $branch_files = diag_lines($res['ls-tree ' . $branch]['out']);
    $host_files   = diag_lines($res['ls-files -o']['out']);

    $will_delete = array_values(array_diff($idx_files, $branch_files));
    $will_write  = array_values(array_diff($branch_files, $idx_files));
    $in_sync     = (count($will_delete) === 0 && count($will_write) === 0);
    $writable    = diag_dir_writable($target);

    $log_res   = diag_run('tail -n 200 ' . arg($log_file));
    $log_lines = $log_res['ok'] ? diag_lines($log_res['out']) : ['лог деплоя недоступен: ' . $log_file];
    $deployed  = diag_deployed_commit($log_lines, $key);
    $branch_commit = trim(sh_exec('git --git-dir=' . arg($repo_path) . ' log --oneline -1 ' . arg($branch)));
    $branch_hash   = ($branch_commit !== '') ? explode(' ', $branch_commit)[0] : '';

    $state = [];
    $state[] = 'Целевая папка:                    ' . $target;
    $state[] = 'Ветка деплоя:                    ' . $branch;
    $state[] = 'HEAD bare-репозитория:           ' . ($head_branch !== '' ? 'refs/heads/' . $head_branch : $head_raw);
    $state[] = 'Коммит в ветке:                   ' . $branch_commit;
    $state[] = 'Последний задеплоенный коммит:    ' . ($deployed['hash'] !== '' ? $deployed['hash'] . ' ' . $deployed['msg'] : 'не найден в логе');
    $state[] = 'Синхронизация с веткой:          ' . ($in_sync
        ? 'полная'
        : 'расхождение — лишних ' . count($will_delete) . ', не хватает/обновится ' . count($will_write));
    $state[] = 'Файлов в индексе (git = репа):    ' . count($idx_files);
    $state[] = 'Файлов в ветке ' . $branch . ':                 ' . count($branch_files);
    $state[] = 'Файлов на хосте вне репозитория: ' . count($host_files);
    $state[] = 'Каталог доступен для записи:      ' . ($writable ? 'да' : 'НЕТ');

    $blocks = [];
    $blocks[] = ['title' => 'Состояние', 'lines' => $state];
    $blocks[] = ['title' => 'Git удалит при следующем деплое (были в репе, теперь нет)', 'lines' => diag_list($will_delete)];
    $blocks[] = ['title' => 'Git создаст или перезапишет при следующем деплое', 'lines' => diag_list($will_write)];
    $blocks[] = ['title' => 'Ваши файлы на хосте — git их не тронет', 'lines' => diag_list($host_files, 100)];
    $blocks[] = ['title' => 'Последние коммиты ветки', 'lines' => diag_lines(sh_exec('git --git-dir=' . arg($repo_path) . ' log --oneline -5 ' . arg($branch)))];
    $blocks[] = ['title' => 'Права и содержимое целевой папки', 'lines' => diag_dir_listing($target)];
    $blocks[] = ['title' => 'Хвост лога деплоя', 'lines' => array_slice($log_lines, -30)];

    $warns = [];
    if ($head_branch !== '' && $head_branch !== $branch) {
        $warns[] = 'HEAD bare-репозитория указывает на ветку ' . $head_branch . ', а деплоится ' . $branch
            . '. reset --hard переносит ветку HEAD на деплоимую, поэтому локальная копия ' . $head_branch
            . ' переписывается историей ' . $branch . '. Выровнять: git --git-dir=' . $repo_path
            . ' symbolic-ref HEAD refs/heads/' . $branch;
    }
    if (!$in_sync) {
        $warns[] = 'Хост не совпадает с веткой ' . $branch . ': git удалит ' . count($will_delete)
            . ' файл(ов) и создаст/обновит ' . count($will_write) . ' при следующем деплое.';
        if ($deployed['hash'] !== '') {
            $warns[] = 'Последний задеплоенный по логу коммит: ' . $deployed['hash'] . ' ' . $deployed['msg']
                . '; в ветке ' . $branch . ': ' . $branch_commit
                . '. Дождитесь вебхука или нажмите «Выгрузить сейчас».';
        }
    }
    if (count($host_files) > 0) {
        $warns[] = count($host_files) . ' файл(ов) на хосте не в репозитории: git их не тронет, пока в репе не появятся те же пути.';
    }
    if (!is_dir($target)) {
        $warns[] = 'Целевая папка не существует: ' . $target;
    } elseif (!$writable) {
        $warns[] = 'Нет прав на запись в целевую папку — деплой не сможет создавать и удалять файлы.';
    }

    return ['blocks' => $blocks, 'warns' => $warns];
}

/**
 * Диагностика одного репозитория в режимах HTTP (Webhook + HTTP, Cron + HTTP).
 * Принимает: целевую папку, флаг dirs_only, путь к логу деплоя.
 * Возвращает: ['blocks' => [['title' => string, 'lines' => string[]], ...], 'warns' => string[]].
 */
function diag_http_repo(string $target, bool $dirs_only, string $log_file): array
{
    $writable = diag_dir_writable($target);

    $state = [];
    $state[] = 'Целевая папка:                ' . $target;
    $state[] = 'Режим:                        HTTP (файлы только записываются)';
    $state[] = 'dirs_only:                    ' . ($dirs_only ? 'включён' : 'выключен');
    $state[] = 'Каталог доступен для записи:  ' . ($writable ? 'да' : 'НЕТ');

    $log_res = diag_run('tail -n 30 ' . arg($log_file));
    $blocks = [];
    $blocks[] = ['title' => 'Состояние', 'lines' => $state];
    $blocks[] = ['title' => 'Права и содержимое целевой папки', 'lines' => diag_dir_listing($target)];
    $blocks[] = ['title' => 'Хвост лога деплоя', 'lines' => $log_res['ok'] ? diag_lines($log_res['out']) : ['лог деплоя недоступен: ' . $log_file]];

    $warns = ['В HTTP-режиме удалённые из репозитория файлы НЕ удаляются с хоста: распаковщик только записывает файлы, очистки нет.'];
    if (!is_dir($target)) {
        $warns[] = 'Целевая папка не существует: ' . $target;
    } elseif (!$writable) {
        $warns[] = 'Нет прав на запись в целевую папку — деплой не сможет создавать файлы.';
    }
    if ($dirs_only && is_dir($target)) {
        $entries = @scandir($target);
        $entries = $entries ? array_diff($entries, ['.', '..']) : [];
        if (!$entries) {
            $warns[] = 'Папка пуста, а «Папки» (dirs_only) включён: фильтр отбрасывает файлы в корне архива, '
                . 'поэтому распаковка может записать 0 файлов. Снимите галку у репозитория или держите файлы в подпапке.';
        }
    }

    return ['blocks' => $blocks, 'warns' => $warns];
}

/**
 * Собирает диагностику по всем репозиториям установленной конфигурации.
 * Принимает: конфигурацию (.deploy/config.php), путь к папке .deploy.
 * Возвращает: ['mode' => string, 'repos' => [ключ => ['blocks' => [], 'warns' => []]]].
 */
function collect_diagnostics(array $cfg, string $deploy_dir): array
{
    $mode = (string)($cfg['mode'] ?? '');
    $out  = ['mode' => $mode, 'repos' => []];
    $log  = $deploy_dir . '/' . ($mode === 'cron-http' ? 'deploy.log' : 'webhook.log');
    foreach ($cfg['repos'] as $key => $r) {
        $target = (string)($r['target'] ?? '');
        $branch = (string)($r['branch'] ?? 'main');
        if ($mode === 'webhook-git') {
            $out['repos'][$key] = diag_git_repo($key, $deploy_dir . '/' . $key . '.git', $target, $branch, $log);
        } else {
            $out['repos'][$key] = diag_http_repo($target, !empty($r['dirs_only']), $log);
        }
    }
    return $out;
}

/**
 * Рисует карточку с кнопкой запуска диагностики хоста.
 * Принимает: подпись кнопки. Возвращает: HTML карточки.
 */
function diag_card(string $label = '🩺 Запустить диагностику'): string
{
    return '<div class="card">'
        . '<h3>🩺 Диагностика хоста</h3>'
        . '<p class="muted" style="margin-top:0">Показывает, что git считает файлами репозитория, что останется на хосте, совпадает ли ветка и хватает ли прав на запись.</p>'
        . '<form method="post" autocomplete="off">'
        . '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'
        . '<input type="hidden" name="action" value="diagnose">'
        . '<button type="submit" class="primary">' . h($label) . '</button>'
        . '</form>'
        . '</div>';
}

/* ================================================================ UI ==== */

$scheme = 'http';
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') $scheme = 'https';
elseif (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') $scheme = 'https';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$path = rtrim(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$hook_base_url = $scheme . '://' . $host . $path . '/deploy-hook.php';

/* режим, выбранный в UI */
$sel_mode = $_POST['mode'] ?? $_GET['mode'] ?? null;
if (!in_array($sel_mode, ['webhook-git', 'webhook-http', 'cron-http', 'webhook-pitmaster'], true)) $sel_mode = null;

/* pre-populate формы */
$old_secret = $_POST['secret'] ?? ($existing_cfg['secret'] ?? bin2hex(random_bytes(24)));
$old_repos  = $_POST['repos']  ?? null;
if (!$old_repos && !empty($existing_cfg['repos'])) {
    $old_repos = [];
    foreach ($existing_cfg['repos'] as $k => $r) {
        $old_repos[] = [
            'enable' => 1,
            'key' => $k,
            'url' => $r['url'] ?? '',
            'target' => $r['target'] ?? '',
            'branch' => $r['branch'] ?? 'main',
            'tarurl' => $r['tar_url'] ?? '',
            'dirs_only' => !empty($r['dirs_only']),
        ];
    }
}
if (!$old_repos) $old_repos = [[
    'enable' => 1,
    'key' => '',
    'url' => '',
    'target' => '',
    'branch' => 'main',
    'tarurl' => '',
]];

$pull_all_php = $DEPLOY_DIR . '/pull-all.php';
$hook_php     = $BASE . '/deploy-hook.php';

/* Описания режимов */
$MODE_LABELS = [
    'webhook-git'       => 'Webhook + Git',
    'webhook-http'      => 'Webhook + HTTP',
    'cron-http'         => 'Cron + HTTP',
    'webhook-pitmaster' => 'Webhook + Pitmaster',
];
$MODE_DESC = [
    'webhook-git'       => 'Мгновенный деплой: GitFlic дёргает вебхук, PHP запускает git pull в bare-репозитории. Требует shell + git на хостинге.',
    'webhook-http'      => 'Мгновенный деплой: вебхук скачивает .tar.gz ветки и распаковывает (не работает с GitFlic). Требует только curl + gzip.',
    'cron-http'         => 'По расписанию: PHP-скрипт раз в N минут скачивает .tar.gz и распаковывает (не работает с GitFlic). Никаких вебхуков и shell.',
    'webhook-pitmaster' => 'Мгновенный деплой (только GitFlic): PHP-библиотека pitmaster/pitmaster (.deploy/vendor) без shell и системного git.',
];
$MODE_OK = [
    'webhook-git'       => $caps['can_webhook_git'],
    'webhook-http'      => $caps['can_webhook_http'],
    'cron-http'         => $caps['can_cron_http'],
    'webhook-pitmaster' => $caps['can_webhook_pitmaster'],
];

// Страница в UTF-8: без явного заголовка хостинг подставляет свой charset и кириллица превращается в мусор.
header('Content-Type: text/html; charset=utf-8');

?>
<!DOCTYPE html>
<html lang="ru">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Deploy Installer</title>
    <style>
        :root {
            --bg: #f5f5f7;
            --card: #fff;
            --border: #e3e3e8;
            --text: #1d1d1f;
            --muted: #6e6e73;
            --ok: #16a34a;
            --fail: #dc2626;
            --accent: #2563eb;
            --warn: #d97706;
            --dis: #c7c7cc
        }

        * {
            box-sizing: border-box
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: var(--bg);
            color: var(--text);
            max-width: 1040px;
            margin: 0 auto;
            padding: 32px 20px 80px;
            line-height: 1.5
        }

        h1 {
            font-size: 24px;
            margin: 0 0 8px
        }

        h2 {
            font-size: 18px;
            margin: 28px 0 12px;
            padding-bottom: 8px;
            border-bottom: 1px solid var(--border)
        }

        h3 {
            font-size: 14px;
            margin: 16px 0 8px;
            color: var(--muted);
            text-transform: uppercase;
            letter-spacing: .5px
        }

        p.lead {
            color: var(--muted);
            margin-top: 0
        }

        .card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 16px
        }

        table.checks {
            width: 100%;
            border-collapse: collapse;
            font-size: 14px
        }

        table.checks td {
            padding: 8px 4px;
            border-bottom: 1px solid var(--border)
        }

        table.checks tr:last-child td {
            border-bottom: none
        }

        .badge {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600
        }

        .badge.ok {
            background: #dcfce7;
            color: var(--ok)
        }

        .badge.fail {
            background: #fee2e2;
            color: var(--fail)
        }

        label {
            display: block;
            margin: 12px 0 4px;
            font-size: 13px;
            font-weight: 500
        }

        input[type=text],
        input[type=url] {
            width: 100%;
            padding: 8px 10px;
            border: 1px solid var(--border);
            border-radius: 8px;
            font: inherit;
            font-size: 14px
        }

        input:focus {
            outline: 2px solid var(--accent);
            outline-offset: -1px;
            border-color: var(--accent)
        }

        button {
            padding: 8px 14px;
            border: 1px solid var(--border);
            background: #fff;
            border-radius: 8px;
            font: inherit;
            font-size: 14px;
            cursor: pointer
        }

        button.primary {
            background: var(--accent);
            color: #fff;
            border-color: var(--accent);
            padding: 10px 20px;
            font-weight: 600
        }

        button.primary:hover {
            background: #1d4ed8
        }

        button:hover {
            border-color: #999
        }

        .modes {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 12px;
            margin-bottom: 20px
        }

        @media(max-width:760px) {
            .modes {
                grid-template-columns: 1fr
            }
        }

        .mode-card {
            background: var(--card);
            border: 2px solid var(--border);
            border-radius: 12px;
            padding: 16px;
            display: flex;
            flex-direction: column;
            gap: 8px;
            position: relative
        }

        .mode-card.active {
            border-color: var(--accent);
            background: #eff6ff
        }

        .mode-card.disabled {
            background: #f0f0f2;
            opacity: .7
        }

        .mode-card h3 {
            margin: 0;
            color: var(--text);
            text-transform: none;
            letter-spacing: 0;
            font-size: 16px
        }

        .mode-card .desc {
            color: var(--muted);
            font-size: 13px;
            flex: 1
        }

        .mode-card .status {
            font-size: 12px;
            font-weight: 600;
            padding: 2px 8px;
            border-radius: 6px;
            align-self: flex-start
        }

        .mode-card .status.ok {
            background: #dcfce7;
            color: var(--ok)
        }

        .mode-card .status.no {
            background: #fee2e2;
            color: var(--fail)
        }

        .mode-card .btn {
            display: inline-block;
            text-align: center;
            text-decoration: none;
            padding: 8px 14px;
            border-radius: 8px;
            background: var(--accent);
            color: #fff;
            font-weight: 600;
            font-size: 14px
        }

        .mode-card.disabled .btn {
            background: var(--dis);
            cursor: not-allowed;
            pointer-events: none
        }

        .repo-row {
            display: grid;
            grid-template-columns: 24px 90px 2fr 2fr 60px 46px 32px;
            gap: 8px;
            align-items: center;
            padding: 8px 0;
            border-bottom: 1px dashed var(--border)
        }

        .repo-row input {
            padding: 6px 8px;
            font-size: 13px
        }

        .repo-row .hdr {
            font-size: 11px;
            color: var(--muted);
            text-transform: uppercase
        }

        .repo-row2 {
            display: grid;
            grid-template-columns: 24px 100px 1fr;
            gap: 8px;
            align-items: center;
            padding: 4px 0 12px
        }

        .repo-row2 input {
            padding: 6px 8px;
            font-size: 12px;
            font-family: ui-monospace, monospace
        }

        .err {
            background: #fee2e2;
            border: 1px solid #fca5a5;
            color: #7f1d1d;
            padding: 12px 16px;
            border-radius: 8px;
            margin-bottom: 12px;
            font-size: 14px
        }

        .ok-box {
            background: #dcfce7;
            border: 1px solid #86efac;
            padding: 16px;
            border-radius: 8px;
            margin-bottom: 12px
        }

        code {
            background: #f3f4f6;
            padding: 2px 6px;
            border-radius: 4px;
            font-size: 13px;
            font-family: ui-monospace, Menlo, monospace
        }

        .url-box {
            display: flex;
            gap: 8px;
            align-items: center;
            margin: 8px 0
        }

        .url-box code {
            flex: 1;
            word-break: break-all;
            padding: 8px 10px
        }

        .muted {
            color: var(--muted);
            font-size: 13px
        }

        pre.deploy-out {
            white-space: pre-wrap;
            word-break: break-word;
            background: #fff5f5;
            border: 1px solid #fca5a5;
            border-radius: 6px;
            padding: 8px 10px;
            margin: 4px 0 12px;
            font-size: 12px;
            font-family: ui-monospace, Menlo, monospace;
            max-height: 320px;
            overflow: auto
        }

        .warn {
            background: #fef3c7;
            border: 1px solid #fcd34d;
            color: #78350f;
            padding: 12px 16px;
            border-radius: 8px;
            margin-bottom: 12px;
            font-size: 14px
        }

        .diag-title {
            font-size: 12px;
            font-weight: 600;
            color: var(--muted);
            text-transform: uppercase;
            letter-spacing: .5px;
            margin: 14px 0 4px
        }

        .diag-out {
            white-space: pre-wrap;
            word-break: break-word;
            background: #f9fafb;
            border: 1px solid var(--border);
            border-radius: 6px;
            padding: 10px 12px;
            margin: 0 0 12px;
            font-size: 12px;
            font-family: ui-monospace, Menlo, monospace;
            max-height: 320px;
            overflow: auto
        }

        ol,
        ul {
            padding-left: 22px
        }

        li {
            margin: 4px 0
        }
    </style>
</head>

<body>

    <h1>🚀 Deploy Installer</h1>
    <p class="lead">Рабочая директория: <code><?= h($BASE) ?></code></p>

    <?php if ($errors): ?>
        <div class="err"><?php foreach ($errors as $e): ?><div>❌ <?= h($e) ?></div><?php endforeach ?></div>
    <?php endif ?>

    <?php /* =================== РЕЗУЛЬТАТ ДИАГНОСТИКИ =================== */ ?>

    <?php if ($diag_done && $diag_result): ?>
        <div class="card">
            <h2 style="margin-top:0">🩺 Диагностика хоста</h2>
            <p class="muted" style="margin-top:0">Режим: <b><?= h($MODE_LABELS[$diag_result['mode']] ?? $diag_result['mode']) ?></b></p>

            <?php foreach ($diag_result['repos'] as $dkey => $d): ?>
                <h3>Репозиторий <b><?= h($dkey) ?></b></h3>

                <?php foreach ($d['warns'] as $w): ?>
                    <div class="warn">⚠️ <?= h($w) ?></div>
                <?php endforeach ?>

                <?php foreach ($d['blocks'] as $b): ?>
                    <?php if (!$b['lines']) continue; ?>
                    <div class="diag-title"><?= h($b['title']) ?></div>
                    <pre class="diag-out"><?= h(implode("\n", $b['lines'])) ?></pre>
                <?php endforeach ?>
            <?php endforeach ?>

            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="diagnose">
                <button type="submit">🔄 Обновить диагностику</button>
            </form>
        </div>
    <?php endif ?>

    <?php /* =================== РЕЗУЛЬТАТ УСТАНОВКИ =================== */ ?>

    <?php if ($deploy_done): ?>

        <div class="ok-box">
            <h2 style="margin:0 0 8px;border:none;padding:0;">🚀 Выгрузка выполнена</h2>
            <p style="margin:0;">Режим: <b><?= h($MODE_LABELS[$deploy_mode] ?? $deploy_mode) ?></b></p>
        </div>

        <div class="card">
            <h3>Результат</h3>
            <table class="checks">
                <?php foreach ($deploy_results as $key => $res): ?>
                    <tr>
                        <td style="width:70px"><span class="badge <?= $res['ok'] ? 'ok' : 'fail' ?>"><?= $res['ok'] ? 'OK' : 'FAIL' ?></span></td>
                        <td style="width:120px"><b><?= h($key) ?></b></td>
                        <td class="muted"><code><?= h($res['target']) ?></code></td>
                    </tr>
                    <tr>
                        <td></td>
                        <td colspan="2">
                            <pre class="deploy-out"><?= h($res['out'] !== '' ? $res['out'] : '(вывод пуст)') ?></pre>
                        </td>
                    </tr>
                <?php endforeach ?>
            </table>
        </div>

        <div class="card">
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="deploy">
                <button type="submit" class="primary">🚀 Выгрузить ещё раз</button>
            </form>
        </div>

        <div class="card" style="border-color:#fca5a5">
            <h3 style="color:var(--fail)">⚠️ Удалите установщик</h3>
            <p style="margin:0"><code>Удалите <?= h(__FILE__) ?> через файловый менеджер.</code></p>
        </div>

    <?php elseif ($success): ?>

        <div class="ok-box">
            <h2 style="margin:0 0 8px;border:none;padding:0;">✅ Установка завершена</h2>
            <p style="margin:0;">Режим: <b><?= h($MODE_LABELS[$inst_mode]) ?></b></p>
        </div>

        <?php if ($inst_mode === 'webhook-git' || $inst_mode === 'webhook-http' || $inst_mode === 'webhook-pitmaster'): ?>

            <div class="card">
                <h3>1. Секрет вебхука</h3>
                <div class="url-box">
                    <code><?= h($installed['secret']) ?></code>
                    <button type="button" onclick="copyPrev(this)">Копировать</button>
                </div>
            </div>

            <div class="card">
                <h3>2. URL вебхуков</h3>
                <?php foreach ($installed['repos'] as $key => $r): ?>
                    <label>Репозиторий <b><?= h($key) ?></b> → <code><?= h($r['target']) ?></code></label>
                    <div class="url-box">
                        <code><?= h($hook_base_url) ?>?repo=<?= h($key) ?></code>
                        <button type="button" onclick="copyPrev(this)">Копировать</button>
                    </div>
                <?php endforeach ?>
            </div>

            <div class="card">
                <h3>3. Настройка GitFlic</h3>
                <ol>
                    <li>Репозиторий → Настройки → <b>Вебхуки</b> → Создать.</li>
                    <li><b>URL:</b> из блока 2.</li>
                    <li><b>Секрет:</b> из блока 1.</li>
                    <li><b>Ветки:</b> ваша рабочая ветка.</li>
                    <li><b>События:</b> «Ветки → Обновление ветки».</li>
                    <li>Сохраните → нажмите «Проверка» (должно вернуть <code>ok</code>).</li>
                </ol>
                <p class="muted">Лог: <code><?= h($DEPLOY_DIR) ?>/webhook.log</code></p>
            </div>

            <?php if ($inst_mode === 'webhook-git'): ?>
                <div class="card">
                    <h3>Проверка по SSH (опционально)</h3>
                    <div class="url-box">
                        <code>bash <?= h($DEPLOY_DIR) ?>/pull-deploy.sh <?= h($DEPLOY_DIR) ?>/&lt;key&gt;.git</code>
                        <button type="button" onclick="copyPrev(this)">Копировать</button>
                    </div>
                </div>
            <?php endif ?>

        <?php else: /* cron-http */ ?>

            <div class="warn">
                Вебхук-режимы недоступны. Настроен <b>cron + HTTP</b>: файлы обновляются по расписанию.
            </div>

            <div class="card">
                <h3>1. Проверьте скрипт (по SSH, если есть)</h3>
                <div class="url-box">
                    <code>php <?= h($pull_all_php) ?></code>
                    <button type="button" onclick="copyPrev(this)">Копировать</button>
                </div>
                <p class="muted">Или запустите его через панель как «PHP-скрипт».</p>
            </div>

            <div class="card">
                <h3>2. Cron в панели хостинга</h3>
                <table class="checks">
                    <tr>
                        <td style="width:120px"><b>Команда</b></td>
                        <td>
                            <div class="url-box" style="margin:0"><code>php <?= h($pull_all_php) ?></code>
                                <button type="button" onclick="copyPrev(this)">Копировать</button>
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td><b>Расписание</b></td>
                        <td><code>*/5 * * * *</code> (каждые 5 минут) или <code>*/15 * * * *</code></td>
                    </tr>
                    <tr>
                        <td><b>Имя</b></td>
                        <td>deploy-git-sync</td>
                    </tr>
                </table>
            </div>

            <div class="card">
                <h3>3. Репозитории</h3>
                <table class="checks">
                    <?php foreach ($installed['repos'] as $key => $r): ?>
                        <tr>
                            <td style="width:110px"><b><?= h($key) ?></b></td>
                            <td>
                                <div><code><?= h($r['branch']) ?></code> → <code><?= h($r['target']) ?></code></div>
                                <div class="muted"><?= h(preg_replace('#//[^@]+@#', '//***@', $r['url'])) ?></div>
                            </td>
                        </tr>
                    <?php endforeach ?>
                </table>
            </div>

            <div class="card">
                <h3>4. Лог</h3>
                <p class="muted">Смотрите <code><?= h($DEPLOY_DIR) ?>/deploy.log</code>.</p>
            </div>

        <?php endif ?>

        <div class="card">
            <h3>Выгрузить сейчас</h3>
            <p class="muted" style="margin-top:0">Не дожидаясь вебхука или cron — выгрузит текущую ветку всех репозиториев.</p>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="deploy">
                <button type="submit" class="primary">🚀 Выгрузить сейчас</button>
            </form>
        </div>

        <?= diag_card() ?>

        <div class="card" style="border-color:#fca5a5">
            <h3 style="color:var(--fail)">⚠️ Удалите установщик</h3>
            <p style="margin:0"><code>Удалите <?= h(__FILE__) ?> через файловый менеджер.</code></p>
        </div>

        <?php /* =================== ФОРМА =================== */ ?>

    <?php else: ?>

        <div class="card">
            <h2 style="margin-top:0">1. Возможности сервера</h2>
            <table class="checks">
                <tr>
                    <td style="width:60px"><span class="badge <?= $caps['has_shell'] ? 'ok' : 'fail' ?>"><?= $caps['has_shell'] ? 'OK' : 'FAIL' ?></span></td>
                    <td>shell-функции (shell_exec, exec, ...)</td>
                    <td class="muted" style="text-align:right"><?= $caps['has_shell'] ? h(implode(', ', $caps['shell_funcs'])) : 'нет' ?></td>
                </tr>
                <tr>
                    <td><span class="badge <?= $caps['has_git'] ? 'ok' : 'fail' ?>"><?= $caps['has_git'] ? 'OK' : 'FAIL' ?></span></td>
                    <td>git</td>
                    <td class="muted" style="text-align:right"><?= h($caps['git_version']) ?></td>
                </tr>
                <tr>
                    <td><span class="badge <?= $caps['has_curl'] ? 'ok' : 'fail' ?>"><?= $caps['has_curl'] ? 'OK' : 'FAIL' ?></span></td>
                    <td>curl</td>
                    <td class="muted" style="text-align:right"><?= $caps['has_curl'] ? 'yes' : 'нет' ?></td>
                </tr>
                <tr>
                    <td><span class="badge <?= $caps['has_gz'] ? 'ok' : 'fail' ?>"><?= $caps['has_gz'] ? 'OK' : 'FAIL' ?></span></td>
                    <td>gzopen/gzread</td>
                    <td class="muted" style="text-align:right"><?= $caps['has_gz'] ? 'yes' : 'нет' ?></td>
                </tr>
                <tr>
                    <td><span class="badge <?= $caps['write_ok'] ? 'ok' : 'fail' ?>"><?= $caps['write_ok'] ? 'OK' : 'FAIL' ?></span></td>
                    <td>запись в папку сайта</td>
                    <td class="muted" style="text-align:right"><?= $caps['write_ok'] ? 'yes' : 'FAILED' ?></td>
                </tr>
            </table>
        </div>

        <?php if (!empty($existing_cfg['repos'])): ?>
            <?= diag_card() ?>
        <?php endif ?>

        <h2>2. Выберите режим</h2>
        <div class="modes">
            <?php foreach (['webhook-git', 'webhook-http', 'cron-http', 'webhook-pitmaster'] as $m):
                $ok = $MODE_OK[$m];
                $active = ($sel_mode === $m) ? ' active' : '';
                $disabled = $ok ? '' : ' disabled';
            ?>
                <div class="mode-card<?= $active ?><?= $disabled ?>">
                    <h3><?= h($MODE_LABELS[$m]) ?></h3>
                    <div class="desc"><?= h($MODE_DESC[$m]) ?></div>
                    <div class="status <?= $ok ? 'ok' : 'no' ?>">
                        <?= $ok ? '✓ Доступно' : '✗ Недоступно' ?>
                    </div>
                    <?php if ($ok): ?>
                        <a class="btn" href="?mode=<?= h($m) ?>">Настроить</a>
                    <?php else: ?>
                        <span class="btn">Недоступно</span>
                    <?php endif ?>
                </div>
            <?php endforeach ?>
        </div>

        <?php if ($sel_mode): ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                <input type="hidden" name="mode" value="<?= h($sel_mode) ?>">

                <div class="card">
                    <h2 style="margin-top:0">3. Конфигурация: <?= h($MODE_LABELS[$sel_mode]) ?></h2>
                    <p class="muted" style="margin-top:0"><?= h($MODE_DESC[$sel_mode]) ?></p>
                </div>

                <?php if (in_array($sel_mode, ['webhook-git', 'webhook-http', 'webhook-pitmaster'], true)): ?>
                    <div class="card">
                        <h3>Секрет вебхука</h3>
                        <label>Минимум 16 символов</label>
                        <div style="display:flex;gap:8px">
                            <input type="text" name="secret" value="<?= h($old_secret) ?>" required minlength="16"
                                style="font-family:ui-monospace,Menlo,monospace;font-size:13px">
                            <button type="button" onclick="genSecret(this)">Сгенерировать</button>
                        </div>
                    </div>
                <?php endif ?>

                <div class="card">
                    <h3>Репозитории</h3>
                    <p class="muted" style="margin-top:0">
                        <b>URL с токеном</b> — git-ссылка с read-only токеном
                        (<code>https://TOKEN@github.com/user/repo.git</code> или
                        <code>https://user:token@gitflic.ru/project/user/repo.git</code>).
                    </p>

                    <div class="repo-row" style="border-bottom:1px solid var(--border)">
                        <div></div>
                        <div class="hdr">Ключ</div>
                        <div class="hdr">URL git с токеном</div>
                        <div class="hdr">Целевая папка</div>
                        <div class="hdr">Ветка</div>
                        <div class="hdr">Папки</div>
                        <div></div>
                    </div>
                    <div id="repos">
                        <?php $repo_idx = 0;
                        foreach ($old_repos as $r): ?>
                            <div class="repo-row">
                                <input type="checkbox" name="repos[<?= $repo_idx ?>][enable]" value="1" <?= !empty($r['enable']) ? 'checked' : '' ?>>
                                <input type="text" name="repos[<?= $repo_idx ?>][key]" value="<?= h($r['key']    ?? '') ?>" placeholder="plugin-a">
                                <input type="text" name="repos[<?= $repo_idx ?>][url]" value="<?= h($r['url']    ?? '') ?>" placeholder="https://TOKEN@github.com/user/repo.git">
                                <input type="text" name="repos[<?= $repo_idx ?>][target]" value="<?= h($r['target'] ?? '') ?>" placeholder="wp-content/plugins/plugin-a">
                                <input type="text" name="repos[<?= $repo_idx ?>][branch]" value="<?= h($r['branch'] ?? 'main') ?>">
                                <input type="checkbox" name="repos[<?= $repo_idx ?>][dirs_only]" value="1" title="Не лить файлы и скрытые папки в корне репо" <?= !empty($r['dirs_only']) ? 'checked' : '' ?>>
                                <button type="button" onclick="removeRow(this)">×</button>
                            </div>
                            <?php if ($sel_mode === 'webhook-http' || $sel_mode === 'cron-http'): ?>
                                <div class="repo-row2">
                                    <div></div>
                                    <div class="hdr">tar URL:</div>
                                    <input type="text" name="repos[<?= $repo_idx ?>][tarurl]" value="<?= h($r['tarurl'] ?? '') ?>" placeholder="(опционально) прямой URL .tar.gz ветки">
                                </div>
                            <?php endif ?>
                        <?php $repo_idx++;
                        endforeach ?>
                    </div>

                    <button type="button" onclick="addRepo()" style="margin-top:12px">+ Добавить репозиторий</button>
                </div>

                <div class="card">
                    <h3>Установка</h3>
                    <p class="muted" style="margin-top:0">Будут созданы:
                        <code>.deploy/config.php</code><?php
                                                        if ($sel_mode === 'webhook-git') echo ', <code>.deploy/&lt;key&gt;.git</code>, <code>.deploy/pull-deploy.sh</code>, <code>deploy-hook.php</code>';
                                                        elseif ($sel_mode === 'webhook-http') echo ', <code>.deploy/tmp/</code>, <code>deploy-hook.php</code>';
                                                        elseif ($sel_mode === 'webhook-pitmaster') echo ', <code>deploy-hook.php</code> (использует <code>.deploy/vendor/</code>)';
                                                        else echo ', <code>.deploy/pull-all.php</code>';
                                                        ?>.
                    </p>
                    <button type="submit" class="primary">🚀 Установить</button>
                </div>
            </form>
        <?php endif ?>

    <?php endif ?>

    <template id="repo-template">
        <div class="repo-row">
            <input type="checkbox" name="repos[__IDX__][enable]" value="1" checked>
            <input type="text" name="repos[__IDX__][key]" placeholder="plugin-a">
            <input type="text" name="repos[__IDX__][url]" placeholder="https://TOKEN@github.com/user/repo.git">
            <input type="text" name="repos[__IDX__][target]" placeholder="wp-content/plugins/plugin-a">
            <input type="text" name="repos[__IDX__][branch]" value="main">
            <input type="checkbox" name="repos[__IDX__][dirs_only]" value="1" title="Не лить файлы и скрытые папки в корне репо">
            <button type="button" onclick="removeRow(this)">×</button>
        </div>
        <?php if (in_array($sel_mode, ['webhook-http', 'cron-http'], true)): ?>
            <div class="repo-row2">
                <div></div>
                <div class="hdr">tar URL:</div>
                <input type="text" name="repos[__IDX__][tarurl]" placeholder="(опционально) прямой URL .tar.gz ветки">
            </div>
        <?php endif ?>
    </template>

    <script>
        let repoIdx = <?= isset($repo_idx) ? (int)$repo_idx : 1 ?>;

        function addRepo() {
            const tpl = document.getElementById('repo-template');
            const frag = tpl.content.cloneNode(true);
            frag.querySelectorAll('[name]').forEach(el => {
                el.name = el.name.replace(/__IDX__/g, repoIdx);
            });
            repoIdx++;
            document.getElementById('repos').appendChild(frag);
        }

        function removeRow(btn) {
            const row = btn.closest('.repo-row');
            const sub = row.nextElementSibling;
            if (sub && sub.classList.contains('repo-row2')) sub.remove();
            row.remove();
        }

        function genSecret(btn) {
            const chars = 'abcdef0123456789';
            const buf = new Uint8Array(48);
            crypto.getRandomValues(buf);
            let s = '';
            for (let i = 0; i < buf.length; i++) s += chars[buf[i] % chars.length];
            btn.parentElement.querySelector('input[name=secret]').value = s;
        }

        function copyPrev(btn) {
            const text = btn.previousElementSibling.textContent;
            navigator.clipboard.writeText(text).then(() => {
                const orig = btn.textContent;
                btn.textContent = '✓';
                setTimeout(() => btn.textContent = orig, 1000);
            });
        }
    </script>

</body>

</html>
