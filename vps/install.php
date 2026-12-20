<?php
/**
 * vps/install.php — UI-установщик закрытого деплой-хука для VPS.
 *
 * Возможности:
 * - проверка окружения (git, flock, curl, права на каталог);
 * - настройка config.php, deploy.sh, hook.php вне webroot;
 * - автоопределение провайдера (GitFlic / GitHub / GitLab) по URL,
 *   автоподстановка ветки (GitFlic -> master, GitHub -> main);
 * - автоматизация GitFlic через REST API: выпуск read-only токена
 *   (REPOSITORY_READ) и создание вебхука с проверкой на дубликат;
 * - ручной запуск деплоя и просмотр deploy.log;
 * - генерация готового блока location для Nginx.
 *
 * УДАЛИТЕ ЭТОТ ФАЙЛ СРАЗУ ПОСЛЕ НАСТРОЙКИ!
 */

declare(strict_types=1);

session_start();
if (empty($_SESSION['vps_csrf'])) {
    $_SESSION['vps_csrf'] = bin2hex(random_bytes(24));
}
$csrf = (string)$_SESSION['vps_csrf'];

// ======================== HELPERS ========================

/**
 * Экранирует строку для безопасного вывода в HTML.
 * Принимает: строку.
 * Возвращает: экранированную HTML-строку.
 */
function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Экранирует аргумент для POSIX-оболочки.
 * Принимает: строку.
 * Возвращает: строку в одинарных кавычках.
 */
function arg(string $s): string
{
    return "'" . str_replace("'", "'\\''", $s) . "'";
}

/**
 * Выполняет команду через shell с безопасным окружением для git.
 * Принимает: команду shell.
 * Возвращает: массив [code, output].
 */
function sh_exec(string $cmd): array
{
    $prefix = 'HOME=/tmp GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_TERMINAL_PROMPT=0 ';
    $full   = $prefix . $cmd . ' 2>&1';
    $code   = 0;
    $out    = [];

    if (function_exists('exec')) {
        @exec($full, $out, $code);
        return [$code, trim(implode("\n", $out))];
    }
    if (function_exists('proc_open')) {
        $spec = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = @proc_open($full, $spec, $pipes);
        if (!is_resource($proc)) {
            return [1, 'proc_open failed'];
        }
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = (int)proc_close($proc);
        return [$code, trim($stdout . ($stderr !== '' ? "\n" . $stderr : ''))];
    }
    return [127, 'exec/proc_open unavailable'];
}

/**
 * Маскирует учётные данные в git-URL для безопасного отображения в UI и логах.
 * Принимает: URL репозитория.
 * Возвращает: URL с заменённым токеном/паролем на ***.
 */
function mask_url(string $url): string
{
    return (string)preg_replace('#(https?://)([^/@\s]+)@#i', '$1***@', $url);
}

/**
 * Проверяет валидность ключа репозитория.
 * Принимает: ключ репозитория.
 * Возвращает: true, если ключ соответствует шаблону.
 */
function valid_key(string $key): bool
{
    return (bool)preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/i', $key);
}

/**
 * Проверяет валидность имени ветки.
 * Принимает: имя ветки.
 * Возвращает: true, если имя безопасно.
 */
function valid_branch(string $branch): bool
{
    return $branch !== '' && (bool)preg_match('/^[A-Za-z0-9._\/-]+$/', $branch) && strpos($branch, '..') === false;
}

/**
 * Парсит ownerAlias и projectAlias из URL репозитория GitFlic.
 * Принимает: URL репозитория.
 * Возвращает: массив ['owner' => ..., 'project' => ...] или null.
 */
function parse_gitflic_url(string $url): ?array
{
    if (!preg_match('#gitflic\.ru/project/([^/\s]+)/([^/\s?#]+)#i', $url, $m)) {
        return null;
    }
    $project = (string)preg_replace('/\.git$/i', '', $m[2]);
    if ($m[1] === '' || $project === '') {
        return null;
    }
    return ['owner' => $m[1], 'project' => $project];
}

/**
 * Нормализует URL вебхука для сравнения на дубликаты.
 * Принимает: URL вебхука.
 * Возвращает: строку в нижнем регистре схемы/хоста без хвостового слэша перед query.
 */
function normalize_hook_url(string $url): string
{
    $url = trim($url);
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host'])) {
        return $url;
    }
    $scheme = strtolower($parts['scheme'] ?? 'https');
    $host   = strtolower($parts['host']);
    $port   = isset($parts['port']) ? ':' . $parts['port'] : '';
    $path   = rtrim($parts['path'] ?? '', '/');
    $query  = isset($parts['query']) ? '?' . $parts['query'] : '';
    return $scheme . '://' . $host . $port . $path . $query;
}

/**
 * Выполняет HTTP-запрос к GitFlic REST API через cURL.
 * Принимает: метод, URL, заголовки, тело (массив для JSON или null).
 * Возвращает: массив ['code' => int, 'body' => string, 'json' => ?array, 'error' => string].
 */
function gf_api_request(string $method, string $url, array $headers, ?array $payload = null): array
{
    if (!function_exists('curl_init')) {
        return ['code' => 0, 'body' => '', 'json' => null, 'error' => 'Расширение PHP cURL недоступно'];
    }
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_USERAGENT      => 'vps-deploy-installer/1.0',
    ];
    if ($payload !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    curl_setopt_array($ch, $opts);
    $body  = (string)curl_exec($ch);
    $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    $json = json_decode($body, true);
    return [
        'code'  => $code,
        'body'  => $body,
        'json'  => is_array($json) ? $json : null,
        'error' => $error,
    ];
}

/**
 * Отправляет JSON-ответ и завершает выполнение скрипта.
 * Принимает: данные и HTTP-код.
 * Возвращает: ничего.
 */
function send_json(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Проверяет доступность утилит и прав на VPS.
 * Принимает: каталог деплоя.
 * Возвращает: массив строк диагностики.
 */
function check_environment(string $deployDir): array
{
    [, $gitVer]   = sh_exec('command -v git && git --version');
    [, $flockBin] = sh_exec('command -v flock');
    $hasExec      = function_exists('exec') || function_exists('proc_open');
    $hasCurl      = function_exists('curl_init');
    $dirExists    = is_dir($deployDir);
    $dirWritable  = $dirExists ? is_writable($deployDir) : is_writable(dirname($deployDir));

    return [
        ['label' => 'PHP', 'ok' => PHP_VERSION_ID >= 70400, 'info' => PHP_VERSION],
        ['label' => 'exec / proc_open', 'ok' => $hasExec, 'info' => $hasExec ? 'доступно' : 'отключено в disable_functions'],
        ['label' => 'git', 'ok' => $gitVer !== '', 'info' => $gitVer !== '' ? $gitVer : 'не найден'],
        ['label' => 'flock', 'ok' => $flockBin !== '', 'info' => $flockBin !== '' ? $flockBin : 'не найден (установите util-linux)'],
        ['label' => 'PHP cURL (для GitFlic API)', 'ok' => $hasCurl, 'info' => $hasCurl ? 'доступно' : 'не установлено'],
        ['label' => 'Каталог деплоя', 'ok' => $dirWritable, 'info' => $deployDir . ($dirExists ? ($dirWritable ? ' (доступен на запись)' : ' (нет прав на запись!)') : ($dirWritable ? ' (будет создан)' : ' (родительская папка недоступна на запись)'))],
    ];
}

/**
 * Читает текущую конфигурацию и список bare-репозиториев из каталога деплоя.
 * Принимает: каталог деплоя.
 * Возвращает: массив ['secret' => ..., 'repos' => [...]].
 */
function load_existing_state(string $deployDir): array
{
    $secret = '';
    $repos  = [];
    $cfgFile = rtrim($deployDir, '/') . '/config.php';
    if (is_file($cfgFile)) {
        if (!defined('VPS_DEPLOY_HOOK')) {
            define('VPS_DEPLOY_HOOK', 1);
        }
        $cfg = @include $cfgFile;
        if (is_array($cfg) && !empty($cfg['secret'])) {
            $secret = (string)$cfg['secret'];
        }
    }

    if (is_dir($deployDir)) {
        $items = glob(rtrim($deployDir, '/') . '/*.git') ?: [];
        foreach ($items as $gitDir) {
            if (!is_dir($gitDir)) {
                continue;
            }
            $key = basename($gitDir, '.git');
            if (!valid_key($key)) {
                continue;
            }
            [, $url]    = sh_exec('git --git-dir=' . arg($gitDir) . ' config --get remote.origin.url');
            [, $target] = sh_exec('git --git-dir=' . arg($gitDir) . ' config --get deploy.target');
            [, $branch] = sh_exec('git --git-dir=' . arg($gitDir) . ' config --get deploy.branch');
            $repos[] = [
                'enable' => true,
                'key'    => $key,
                'url'    => $url,
                'target' => $target,
                'branch' => $branch !== '' ? $branch : 'main',
            ];
        }
    }

    if ($secret === '') {
        $secret = bin2hex(random_bytes(24));
    }

    return ['secret' => $secret, 'repos' => $repos];
}

/**
 * Возвращает содержимое скрипта deploy.sh для VPS.
 * Принимает: ничего.
 * Возвращает: shell-скрипт с LF-переводами строк.
 */
function build_vps_deploy_sh(): string
{
    return <<<'SH'
#!/bin/sh
set -e

BASE_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
NAME="$1"
REPO="${BASE_DIR}/${NAME}.git"

if [ -z "$NAME" ] || [ ! -d "$REPO" ]; then
    echo "ERR: unknown repo '$NAME'"
    exit 1
fi

TARGET=$(git --git-dir="$REPO" config --get deploy.target || true)
BRANCH=$(git --git-dir="$REPO" config --get deploy.branch || echo "main")

if [ -z "$TARGET" ]; then
    echo "ERR: no deploy.target"
    exit 1
fi

echo "[$(date -Iseconds)] Fetch $NAME ($BRANCH)"
git --git-dir="$REPO" fetch --no-tags origin "+refs/heads/$BRANCH:refs/heads/$BRANCH"

echo "[$(date -Iseconds)] Deploy $NAME -> $TARGET"
mkdir -p "$TARGET"
git --git-dir="$REPO" --work-tree="$TARGET" reset --hard "refs/heads/$BRANCH"
echo "[$(date -Iseconds)] OK $NAME"

SH;
}

/**
 * Возвращает содержимое hook.php для VPS.
 * Принимает: ничего.
 * Возвращает: PHP-код файла hook.php.
 */
function build_vps_hook_php(): string
{
    return <<<'PHP'
<?php
/**
 * Приёмник вебхуков для VPS (размещается вне webroot, например /srv/deploy/hook.php).
 * Проверяет подпись GitHub (HMAC X-Hub-Signature-256), секрет GitFlic
 * (Gitflic-Webhook-Secret) или токен GitLab (X-Gitlab-Token), отвечает 202
 * и запускает deploy.sh в фоне под блокировкой flock.
 */

define('VPS_DEPLOY_HOOK', 1);
define('DEPLOY_DIR', __DIR__);

$configFile = DEPLOY_DIR . '/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    exit('deploy not configured');
}

$cfg     = require $configFile;
$secret  = (string)($cfg['secret'] ?? '');
$allowed = is_array($cfg['allowed'] ?? null) ? $cfg['allowed'] : [];
$logFile = (string)($cfg['log'] ?? (DEPLOY_DIR . '/deploy.log'));
$lockDir = rtrim((string)($cfg['lock_dir'] ?? '/tmp'), '/');

if ($secret === '' || $allowed === []) {
    http_response_code(500);
    exit('deploy not configured');
}

$repo = (string)($_GET['repo'] ?? '');
if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/i', $repo) || !in_array($repo, $allowed, true)) {
    http_response_code(400);
    exit('bad repo');
}

$body = (string)file_get_contents('php://input');
$gh   = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
$gf   = (string)($_SERVER['HTTP_GITFLIC_WEBHOOK_SECRET'] ?? '');
$gl   = (string)($_SERVER['HTTP_X_GITLAB_TOKEN'] ?? '');

$ok = ($gh !== '' && hash_equals('sha256=' . hash_hmac('sha256', $body, $secret), $gh))
   || ($gf !== '' && hash_equals($secret, $gf))
   || ($gl !== '' && hash_equals($secret, $gl));

if (!$ok) {
    http_response_code(403);
    exit('forbidden');
}

http_response_code(202);
echo "queued: $repo\n";
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}

$lock   = $lockDir . '/deploy-' . $repo . '.lock';
$script = DEPLOY_DIR . '/deploy.sh';
$cmd    = 'nohup flock -n ' . escapeshellarg($lock)
        . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($repo)
        . ' >> ' . escapeshellarg($logFile) . ' 2>&1 &';
exec($cmd);

PHP;
}

/**
 * Генерирует содержимое config.php для hook.php.
 * Принимает: секрет и список разрешённых ключей репозиториев.
 * Возвращает: PHP-код файла config.php.
 */
function build_vps_config_php(string $secret, array $allowed): string
{
    $secretExport  = var_export($secret, true);
    $allowedExport = var_export(array_values($allowed), true);
    return "<?php\n"
         . "defined('VPS_DEPLOY_HOOK') || exit(403);\n\n"
         . "return [\n"
         . "    'secret'   => {$secretExport},\n"
         . "    'allowed'  => {$allowedExport},\n"
         . "    'log'      => __DIR__ . '/deploy.log',\n"
         . "    'lock_dir' => '/tmp',\n"
         . "];\n";
}

/**
 * Читает последние N строк файла лога.
 * Принимает: путь к файлу и количество строк.
 * Возвращает: текст последних строк.
 */
function tail_file(string $path, int $lines = 80): string
{
    if (!is_file($path)) {
        return '';
    }
    $content = @file($path, FILE_IGNORE_NEW_LINES);
    if (!is_array($content)) {
        return '';
    }
    return implode("\n", array_slice($content, -$lines));
}

// ======================== DEFAULTS ========================

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host   = (string)($_SERVER['HTTP_HOST'] ?? 'example.com');
$defaultDeployDir = is_dir('/srv/deploy') ? '/srv/deploy' : __DIR__;
$defaultTargetDir = __DIR__;
$defaultHookPath  = '/_deploy_' . substr(hash('sha256', __DIR__ . $csrf), 0, 10);
$defaultHookUrl   = $scheme . '://' . $host . $defaultHookPath;
$defaultPhpSock   = '/run/php/php-fpm.sock';

// ======================== AJAX API (GitFlic) ========================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['gf_create_token', 'gf_create_webhook', 'read_log'], true)) {
    $postedCsrf = (string)($_POST['csrf'] ?? '');
    if (!hash_equals($csrf, $postedCsrf)) {
        send_json(['ok' => false, 'message' => 'Неверный CSRF-токен. Обновите страницу.'], 403);
    }

    $action = (string)$_POST['action'];

    if ($action === 'read_log') {
        $dir = rtrim((string)($_POST['deploy_dir'] ?? $defaultDeployDir), '/');
        send_json(['ok' => true, 'log' => tail_file($dir . '/deploy.log', 100)]);
    }

    if ($action === 'gf_create_token') {
        $login     = trim((string)($_POST['gf_login'] ?? ''));
        $password  = (string)($_POST['gf_password'] ?? '');
        $tokenName = trim((string)($_POST['gf_token_name'] ?? 'vps-deploy'));
        $expiresAt = trim((string)($_POST['gf_expires_at'] ?? ''));
        $repoUrl   = trim((string)($_POST['repo_url'] ?? ''));

        if ($login === '' || $password === '') {
            send_json(['ok' => false, 'message' => 'Укажите логин/email и пароль от GitFlic.'], 400);
        }
        if ($tokenName === '') {
            $tokenName = 'vps-deploy';
        }
        if ($expiresAt === '') {
            $expiresAt = gmdate('Y-m-d\TH:i:s\Z', strtotime('+1 year'));
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiresAt)) {
            $expiresAt .= 'T23:59:59Z';
        }

        $res = gf_api_request(
            'POST',
            'https://api.gitflic.ru/user/settings/access-token/create',
            [
                'Authorization: Basic ' . base64_encode($login . ':' . $password),
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            [
                'name'      => $tokenName,
                'expiresAt' => $expiresAt,
                'scopes'    => ['REPOSITORY_READ'],
            ]
        );

        if ($res['error'] !== '') {
            send_json(['ok' => false, 'message' => 'Ошибка сети: ' . $res['error']], 502);
        }
        if ($res['code'] < 200 || $res['code'] >= 300) {
            $msg = 'GitFlic вернул HTTP ' . $res['code'];
            if (is_array($res['json']) && !empty($res['json']['message'])) {
                $msg .= ': ' . (string)$res['json']['message'];
            }
            send_json([
                'ok'      => false,
                'message' => $msg,
                'debug'   => "POST https://api.gitflic.ru/user/settings/access-token/create\n"
                           . "HTTP {$res['code']}\n"
                           . substr(trim($res['body']) !== '' ? $res['body'] : '(пустой ответ)', 0, 1000),
            ], 400);
        }

        $token = '';
        if (is_array($res['json'])) {
            $token = (string)($res['json']['accessToken'] ?? $res['json']['token'] ?? '');
        }
        if ($token === '') {
            send_json([
                'ok'      => false,
                'message' => 'Токен создан (HTTP ' . $res['code'] . '), но поле токена в ответе не распознано. Проверьте раздел API Tokens в профиле GitFlic.',
            ], 500);
        }

        $newUrl = $repoUrl;
        $parsed = parse_gitflic_url($repoUrl);
        if ($parsed !== null) {
            $newUrl = 'https://' . rawurlencode($login) . ':' . rawurlencode($token)
                    . '@gitflic.ru/project/' . $parsed['owner'] . '/' . $parsed['project'] . '.git';
        }

        send_json([
            'ok'      => true,
            'message' => 'Read-only токен (REPOSITORY_READ) создан и подставлен в URL.',
            'url'     => $newUrl,
            'masked'  => mask_url($newUrl),
        ]);
    }

    if ($action === 'gf_create_webhook') {
        $adminToken = trim((string)($_POST['gf_admin_token'] ?? ''));
        $repoUrl    = trim((string)($_POST['repo_url'] ?? ''));
        $repoKey    = trim((string)($_POST['repo_key'] ?? ''));
        $hookBase   = trim((string)($_POST['hook_url'] ?? ''));
        $secret     = (string)($_POST['secret'] ?? '');

        if ($adminToken === '') {
            send_json(['ok' => false, 'message' => 'Укажите API-токен администратора проекта GitFlic.'], 400);
        }
        if (!valid_key($repoKey)) {
            send_json(['ok' => false, 'message' => 'Сначала укажите корректный ключ репозитория (a-z, 0-9, _ или -).'], 400);
        }
        $parsed = parse_gitflic_url($repoUrl);
        if ($parsed === null) {
            send_json(['ok' => false, 'message' => 'URL не похож на репозиторий GitFlic (ожидается gitflic.ru/project/<owner>/<repo>.git).'], 400);
        }
        if ($hookBase === '' || !preg_match('#^https?://#i', $hookBase)) {
            send_json(['ok' => false, 'message' => 'Укажите корректный публичный URL хука (https://...).'], 400);
        }
        if (strlen($secret) < 16) {
            send_json(['ok' => false, 'message' => 'Секрет вебхука должен быть минимум 16 символов.'], 400);
        }

        $targetHookUrl = rtrim($hookBase, '/') . (strpos($hookBase, '?') === false ? '?' : '&') . 'repo=' . rawurlencode($repoKey);
        $targetNorm    = normalize_hook_url($targetHookUrl);
        $apiEndpoint   = 'https://api.gitflic.ru/project/' . rawurlencode($parsed['owner']) . '/' . rawurlencode($parsed['project']) . '/setting/webhook';
        $authHeaders   = [
            'Authorization: token ' . $adminToken,
            'Content-Type: application/json',
            'Accept: application/json',
        ];

        // 1. Проверка на существующий вебхук, чтобы не создать дубликат
        $listRes = gf_api_request('GET', $apiEndpoint, $authHeaders);
        if ($listRes['error'] !== '') {
            send_json(['ok' => false, 'message' => 'Ошибка сети при проверке вебхуков: ' . $listRes['error']], 502);
        }
        if ($listRes['code'] < 200 || $listRes['code'] >= 300) {
            $hint = $listRes['code'] === 403 ? ' (недостаточно прав или неверный API-токен)' : ($listRes['code'] === 404 ? ' (проект не найден)' : '');
            send_json([
                'ok'      => false,
                'message' => 'Не удалось получить список вебхуков: HTTP ' . $listRes['code'] . $hint,
                'debug'   => "GET {$apiEndpoint}\nHTTP {$listRes['code']}\n"
                           . substr(trim($listRes['body']) !== '' ? $listRes['body'] : '(пустой ответ)', 0, 1000),
            ], 400);
        }

        $existingList = $listRes['json']['_embedded']['webhookList'] ?? $listRes['json']['content'] ?? [];
        if (is_array($existingList)) {
            foreach ($existingList as $wh) {
                if (!is_array($wh) || empty($wh['url'])) {
                    continue;
                }
                if (normalize_hook_url((string)$wh['url']) === $targetNorm) {
                    send_json([
                        'ok'      => true,
                        'exists'  => true,
                        'message' => 'Вебхук с таким URL уже существует (ID: ' . (string)($wh['id'] ?? 'n/a') . '). Дубликат не создан.',
                    ]);
                }
            }
        }

        // 2. Создание вебхука (только событие BRANCH_UPDATE)
        $createRes = gf_api_request(
            'POST',
            $apiEndpoint,
            $authHeaders,
            [
                'url'    => $targetHookUrl,
                'secret' => $secret,
                'events' => ['BRANCH_UPDATE' => true],
            ]
        );
        if ($createRes['error'] !== '') {
            send_json(['ok' => false, 'message' => 'Ошибка сети при создании вебхука: ' . $createRes['error']], 502);
        }
        if ($createRes['code'] < 200 || $createRes['code'] >= 300) {
            $msg = 'Не удалось создать вебхук: HTTP ' . $createRes['code'];
            if (is_array($createRes['json']) && !empty($createRes['json']['message'])) {
                $msg .= ': ' . (string)$createRes['json']['message'];
            }
            send_json([
                'ok'      => false,
                'message' => $msg,
                'debug'   => "POST {$apiEndpoint}\nHTTP {$createRes['code']}\n"
                           . substr(trim($createRes['body']) !== '' ? $createRes['body'] : '(пустой ответ)', 0, 1000),
            ], 400);
        }

        $whId = is_array($createRes['json']) ? (string)($createRes['json']['id'] ?? '') : '';
        send_json([
            'ok'      => true,
            'exists'  => false,
            'message' => 'Вебхук создан' . ($whId !== '' ? ' (ID: ' . $whId . ')' : '') . ': ' . $targetHookUrl,
        ]);
    }
}

// ======================== POST ACTIONS (Install / Deploy) ========================

$messages  = [];
$errors    = [];
$deployOut = '';
$deployDir = rtrim((string)($_POST['deploy_dir'] ?? $defaultDeployDir), '/');
$hookUrl   = trim((string)($_POST['hook_url'] ?? $defaultHookUrl));
$phpSock   = trim((string)($_POST['php_sock'] ?? $defaultPhpSock));

$state  = load_existing_state($deployDir);
$secret = (string)($_POST['secret'] ?? $state['secret']);
$repos  = $state['repos'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['install', 'deploy_now'], true)) {
    $postedCsrf = (string)($_POST['csrf'] ?? '');
    if (!hash_equals($csrf, $postedCsrf)) {
        $errors[] = 'Неверный CSRF-токен. Обновите страницу.';
    } else {
        $action = (string)$_POST['action'];

        if ($action === 'deploy_now') {
            $key = trim((string)($_POST['repo_key'] ?? ''));
            if (!valid_key($key)) {
                $errors[] = 'Некорректный ключ репозитория.';
            } else {
                $script = $deployDir . '/deploy.sh';
                if (!is_file($script)) {
                    $errors[] = 'Файл deploy.sh не найден. Сначала выполните установку.';
                } else {
                    $lock = '/tmp/deploy-' . $key . '.lock';
                    [$code, $out] = sh_exec('flock -n ' . arg($lock) . ' sh ' . arg($script) . ' ' . arg($key));
                    $deployOut = $out !== '' ? $out : '(пустой вывод)';
                    if ($code === 0) {
                        $messages[] = "Деплой '$key' выполнен успешно.";
                    } else {
                        $errors[] = "Деплой '$key' завершился с кодом $code.";
                    }
                }
            }
        }

        if ($action === 'install') {
            $rawRepos = is_array($_POST['repos'] ?? null) ? $_POST['repos'] : [];
            $repos = [];
            $allowed = [];

            if ($deployDir === '' || $deployDir[0] !== '/') {
                $errors[] = 'Каталог деплоя должен быть абсолютным путём (например, /srv/deploy).';
            }
            if (strlen($secret) < 16) {
                $errors[] = 'Секрет вебхука должен быть минимум 16 символов.';
            }

            foreach ($rawRepos as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $row = [
                    'enable' => !empty($r['enable']),
                    'key'    => trim((string)($r['key'] ?? '')),
                    'url'    => trim((string)($r['url'] ?? '')),
                    'target' => rtrim(trim((string)($r['target'] ?? '')), '/'),
                    'branch' => trim((string)($r['branch'] ?? 'main')),
                ];
                if ($row['key'] === '' && $row['url'] === '' && $row['target'] === '') {
                    continue;
                }
                $repos[] = $row;
                if (!$row['enable']) {
                    continue;
                }
                if (!valid_key($row['key'])) {
                    $errors[] = "Некорректный ключ репозитория: '{$row['key']}' (разрешены a-z, 0-9, _, -).";
                }
                if (in_array($row['key'], $allowed, true)) {
                    $errors[] = "Дубликат ключа репозитория: '{$row['key']}'.";
                }
                if ($row['url'] === '' || !preg_match('#^(https?://|git@|ssh://)#i', $row['url'])) {
                    $errors[] = "Некорректный URL для '{$row['key']}'.";
                }
                if ($row['target'] === '' || $row['target'][0] !== '/') {
                    $errors[] = "Целевая папка для '{$row['key']}' должна быть абсолютным путём.";
                }
                if (!valid_branch($row['branch'])) {
                    $errors[] = "Некорректное имя ветки для '{$row['key']}'.";
                }
                $allowed[] = $row['key'];
            }

            if ($allowed === [] && $errors === []) {
                $errors[] = 'Включите хотя бы один репозиторий.';
            }

            if ($errors === []) {
                if (!is_dir($deployDir) && !@mkdir($deployDir, 0750, true)) {
                    $errors[] = "Не удалось создать каталог '$deployDir'.";
                } else {
                    $shPath   = $deployDir . '/deploy.sh';
                    $hookPath = $deployDir . '/hook.php';
                    $cfgPath  = $deployDir . '/config.php';

                    if (@file_put_contents($shPath, build_vps_deploy_sh()) === false) {
                        $errors[] = "Не удалось записать $shPath";
                    } else {
                        @chmod($shPath, 0755);
                    }
                    if (@file_put_contents($hookPath, build_vps_hook_php()) === false) {
                        $errors[] = "Не удалось записать $hookPath";
                    } else {
                        @chmod($hookPath, 0644);
                    }
                    if (@file_put_contents($cfgPath, build_vps_config_php($secret, $allowed)) === false) {
                        $errors[] = "Не удалось записать $cfgPath";
                    } else {
                        @chmod($cfgPath, 0640);
                    }

                    $logLines = [];
                    if ($errors === []) {
                        foreach ($repos as $row) {
                            if (!$row['enable']) {
                                continue;
                            }
                            $gitDir = $deployDir . '/' . $row['key'] . '.git';
                            if (!is_dir($gitDir)) {
                                [$code, $out] = sh_exec('git clone --bare ' . arg($row['url']) . ' ' . arg($gitDir));
                                $safeOut = mask_url($out);
                                if ($code !== 0) {
                                    $errors[] = "git clone --bare для '{$row['key']}' не удался (код $code): $safeOut";
                                    continue;
                                }
                                $logLines[] = "Клонирован bare-репозиторий: {$row['key']}.git";
                            } else {
                                [$code, $out] = sh_exec('git --git-dir=' . arg($gitDir) . ' remote set-url origin ' . arg($row['url']));
                                if ($code !== 0) {
                                    $errors[] = "Не удалось обновить origin для '{$row['key']}': " . mask_url($out);
                                    continue;
                                }
                                $logLines[] = "Обновлён origin: {$row['key']}.git";
                            }

                            sh_exec('git --git-dir=' . arg($gitDir) . ' config deploy.target ' . arg($row['target']));
                            sh_exec('git --git-dir=' . arg($gitDir) . ' config deploy.branch ' . arg($row['branch']));
                            $logLines[] = "Настроен {$row['key']}: {$row['branch']} -> {$row['target']}";
                        }
                    }

                    if ($errors === []) {
                        $messages[] = 'Установка завершена. Файлы записаны в ' . $deployDir;
                        $deployOut  = implode("\n", $logLines);
                    }
                }
            }
        }
    }
}

if ($repos === []) {
    $repos[] = [
        'enable' => true,
        'key'    => 'app',
        'url'    => '',
        'target' => $defaultTargetDir,
        'branch' => 'main',
    ];
}

$envChecks = check_environment($deployDir);
$hookPathForNginx = (string)(parse_url($hookUrl, PHP_URL_PATH) ?: $defaultHookPath);
$nginxSnippet = "location = {$hookPathForNginx} {\n"
              . "    include fastcgi_params;\n"
              . "    fastcgi_pass unix:{$phpSock};\n"
              . "    fastcgi_param SCRIPT_FILENAME {$deployDir}/hook.php;\n"
              . "}\n";
$logTail = tail_file($deployDir . '/deploy.log', 80);
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>VPS Deploy Installer</title>
<style>
  :root {
    --bg: #0f172a;
    --card: #1e293b;
    --border: #334155;
    --text: #e2e8f0;
    --muted: #94a3b8;
    --accent: #38bdf8;
    --ok: #22c55e;
    --err: #ef4444;
    --warn: #f59e0b;
  }
  * { box-sizing: border-box; }
  body {
    margin: 0; padding: 24px;
    background: var(--bg); color: var(--text);
    font: 14px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
  }
  .wrap { max-width: 1180px; margin: 0 auto; }
  h1 { margin: 0 0 6px; font-size: 22px; }
  h2 { margin: 0 0 12px; font-size: 16px; }
  .sub { color: var(--muted); margin: 0 0 18px; }
  .warn-banner {
    background: rgba(245, 158, 11, 0.14);
    border: 1px solid var(--warn);
    color: #fde68a;
    padding: 10px 14px;
    border-radius: 8px;
    margin-bottom: 18px;
  }
  .card {
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 16px 18px;
    margin-bottom: 16px;
  }
  .grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
  .field { display: flex; flex-direction: column; gap: 4px; margin-bottom: 10px; }
  label { color: var(--muted); font-size: 12px; }
  input[type="text"], input[type="password"], input[type="date"] {
    width: 100%; padding: 8px 10px;
    background: #0b1220; color: var(--text);
    border: 1px solid var(--border); border-radius: 6px;
    font: 13px/1.4 ui-monospace, SFMono-Regular, Menlo, monospace;
  }
  input:focus { outline: none; border-color: var(--accent); }
  .row-inline { display: flex; gap: 8px; align-items: center; }
  button {
    cursor: pointer;
    background: #334155; color: var(--text);
    border: 1px solid #475569; border-radius: 6px;
    padding: 7px 12px; font-size: 13px; white-space: nowrap;
  }
  button:hover:not(:disabled) { background: #475569; }
  button:disabled { opacity: 0.4; cursor: not-allowed; }
  button.primary { background: #0284c7; border-color: #0ea5e9; color: #fff; font-weight: 600; }
  button.primary:hover:not(:disabled) { background: #0369a1; }
  button.sm { padding: 5px 8px; font-size: 12px; }
  .checks { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 8px; }
  .check-item {
    background: #0b1220; border: 1px solid var(--border); border-radius: 6px;
    padding: 8px 10px; font-size: 12px;
  }
  .ok { color: var(--ok); font-weight: 600; }
  .err { color: var(--err); font-weight: 600; }
  .alert {
    border-radius: 8px; padding: 10px 14px; margin-bottom: 14px;
    border: 1px solid var(--border);
  }
  .alert.ok-box { background: rgba(34, 197, 94, 0.12); border-color: var(--ok); }
  .alert.err-box { background: rgba(239, 68, 68, 0.12); border-color: var(--err); }
  .repo-head, .repo-row {
    display: grid;
    grid-template-columns: 28px 110px 1fr 1fr 100px 90px auto;
    gap: 8px; align-items: center; margin-bottom: 8px;
  }
  .repo-head { color: var(--muted); font-size: 12px; margin-bottom: 6px; border-bottom: 1px solid var(--border); padding-bottom: 6px; }
  .badge {
    display: inline-block; padding: 3px 8px; border-radius: 999px;
    font-size: 11px; text-align: center;
    background: #334155; color: var(--muted);
  }
  .badge.gitflic { background: rgba(56, 189, 248, 0.2); color: #7dd3fc; }
  .badge.github  { background: rgba(168, 85, 247, 0.2); color: #d8b4fe; }
  .badge.gitlab  { background: rgba(249, 115, 22, 0.2); color: #fdba74; }
  .actions { display: flex; gap: 4px; align-items: center; }
  pre {
    background: #0b1220; border: 1px solid var(--border); border-radius: 6px;
    padding: 12px; overflow: auto; margin: 8px 0 0;
    font: 12px/1.5 ui-monospace, SFMono-Regular, Menlo, monospace;
    white-space: pre-wrap; word-break: break-word;
  }
  .muted { color: var(--muted); font-size: 12px; }
  .modal-backdrop {
    display: none; position: fixed; inset: 0;
    background: rgba(0, 0, 0, 0.65);
    align-items: center; justify-content: center; z-index: 50; padding: 16px;
  }
  .modal-backdrop.open { display: flex; }
  .modal {
    background: var(--card); border: 1px solid var(--border); border-radius: 10px;
    width: 100%; max-width: 480px; padding: 18px;
  }
  .modal h3 { margin: 0 0 8px; font-size: 16px; }
  .modal-status { margin-top: 10px; font-size: 13px; min-height: 18px; }
  @media (max-width: 900px) {
    .grid2 { grid-template-columns: 1fr; }
    .repo-head { display: none; }
    .repo-row { grid-template-columns: 1fr; border-bottom: 1px solid var(--border); padding-bottom: 10px; }
  }
</style>
</head>
<body>
<div class="wrap">
  <h1>VPS Deploy Installer</h1>
  <p class="sub">Настройка закрытого деплой-хука (Nginx + PHP-FPM, вне webroot) с автоматизацией GitFlic API.</p>

  <div class="warn-banner">
    <strong>Важно:</strong> после настройки и проверки сразу удалите <code>install.php</code> с сервера! Пароль и admin API-токен GitFlic никуда не сохраняются.
  </div>

  <?php foreach ($messages as $m): ?>
    <div class="alert ok-box"><span class="ok">OK:</span> <?= h($m) ?></div>
  <?php endforeach ?>
  <?php foreach ($errors as $e): ?>
    <div class="alert err-box"><span class="err">Ошибка:</span> <?= h($e) ?></div>
  <?php endforeach ?>
  <?php if ($deployOut !== ''): ?>
    <div class="card">
      <h2>Вывод операции</h2>
      <pre><?= h($deployOut) ?></pre>
    </div>
  <?php endif ?>

  <div class="card">
    <h2>Проверка окружения</h2>
    <div class="checks">
      <?php foreach ($envChecks as $c): ?>
        <div class="check-item">
          <span class="<?= $c['ok'] ? 'ok' : 'err' ?>"><?= $c['ok'] ? '✓' : '✗' ?></span>
          <strong><?= h($c['label']) ?>:</strong> <?= h($c['info']) ?>
        </div>
      <?php endforeach ?>
    </div>
  </div>

  <form method="post" id="installForm">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="install">

    <div class="card">
      <h2>Основные настройки</h2>
      <div class="grid2">
        <div class="field">
          <label for="deploy_dir">Каталог деплоя (вне webroot)</label>
          <input type="text" id="deploy_dir" name="deploy_dir" value="<?= h($deployDir) ?>" placeholder="/srv/deploy">
        </div>
        <div class="field">
          <label for="php_sock">Сокет PHP-FPM (для сниппета Nginx)</label>
          <input type="text" id="php_sock" name="php_sock" value="<?= h($phpSock) ?>" placeholder="/run/php/php-fpm.sock">
        </div>
        <div class="field">
          <label for="hook_url">Публичный базовый URL хука (без ?repo=...)</label>
          <input type="text" id="hook_url" name="hook_url" value="<?= h($hookUrl) ?>" placeholder="https://example.com/_deploy_random">
        </div>
        <div class="field">
          <label for="secret">Секрет вебхука (мин. 16 символов)</label>
          <div class="row-inline">
            <input type="text" id="secret" name="secret" value="<?= h($secret) ?>">
            <button type="button" onclick="generateSecret()">Сгенерировать</button>
          </div>
        </div>
      </div>
    </div>

    <div class="card">
      <h2>Репозитории</h2>
      <p class="muted" style="margin-top:0">
        При вставке URL провайдер определяется автоматически: для <b>GitFlic</b> подставляется ветка <code>master</code> и активируются кнопки API; для <b>GitHub</b> подставляется <code>main</code> (кнопки GitFlic API отключаются).
      </p>

      <div class="repo-head">
        <div></div>
        <div>Ключ</div>
        <div>URL git (с токеном для приватных)</div>
        <div>Целевая папка</div>
        <div>Ветка</div>
        <div>Провайдер</div>
        <div>GitFlic API / действия</div>
      </div>

      <div id="repos">
        <?php foreach ($repos as $idx => $r): ?>
          <div class="repo-row" data-idx="<?= (int)$idx ?>">
            <input type="checkbox" name="repos[<?= (int)$idx ?>][enable]" value="1" <?= !empty($r['enable']) ? 'checked' : '' ?>>
            <input type="text" class="js-key" name="repos[<?= (int)$idx ?>][key]" value="<?= h($r['key']) ?>" placeholder="app">
            <input type="text" class="js-url" name="repos[<?= (int)$idx ?>][url]" value="<?= h($r['url']) ?>" placeholder="https://gitflic.ru/project/user/repo.git">
            <input type="text" class="js-target" name="repos[<?= (int)$idx ?>][target]" value="<?= h($r['target']) ?>" placeholder="/var/www/site">
            <input type="text" class="js-branch" name="repos[<?= (int)$idx ?>][branch]" value="<?= h($r['branch']) ?>" placeholder="main">
            <span class="badge js-provider">—</span>
            <div class="actions">
              <button type="button" class="sm js-gf-token" title="Выпустить read-only токен в GitFlic" onclick="openTokenModal(this)" disabled>🔑 Токен</button>
              <button type="button" class="sm js-gf-hook" title="Проверить и создать вебхук в GitFlic" onclick="openHookModal(this)" disabled>🪝 Хук</button>
              <button type="button" class="sm" title="Удалить строку" onclick="removeRow(this)">×</button>
            </div>
          </div>
        <?php endforeach ?>
      </div>

      <div class="row-inline" style="margin-top:12px">
        <button type="button" onclick="addRepo()">+ Добавить репозиторий</button>
        <button type="submit" class="primary">🚀 Установить / обновить</button>
      </div>
    </div>
  </form>

  <div class="card">
    <div class="row-inline" style="justify-content:space-between">
      <h2 style="margin:0">Блок для Nginx (вставить в <code>server { ... }</code> 443 ssl перед <code>location /</code>)</h2>
      <button type="button" class="sm" onclick="copyText('nginxSnippet')">Копировать</button>
    </div>
    <pre id="nginxSnippet"><?= h($nginxSnippet) ?></pre>
  </div>

  <div class="card">
    <h2>Быстрый деплой и лог</h2>
    <div class="row-inline" style="flex-wrap:wrap; margin-bottom:10px">
      <?php foreach ($repos as $r): if (!valid_key($r['key'])) continue; ?>
        <form method="post" style="display:inline">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="deploy_now">
          <input type="hidden" name="deploy_dir" value="<?= h($deployDir) ?>">
          <input type="hidden" name="repo_key" value="<?= h($r['key']) ?>">
          <button type="submit" class="sm">▶ Выгрузить «<?= h($r['key']) ?>»</button>
        </form>
      <?php endforeach ?>
      <button type="button" class="sm" onclick="refreshLog()">↻ Обновить лог</button>
    </div>
    <pre id="deployLog"><?= h($logTail !== '' ? $logTail : '(лог пока пуст)') ?></pre>
  </div>
</div>

<!-- Модальное окно: выпуск read-only токена GitFlic -->
<div class="modal-backdrop" id="tokenModal">
  <div class="modal">
    <h3>GitFlic: выпуск read-only токена</h3>
    <p class="muted" style="margin-top:0">Создаёт токен с правом <code>REPOSITORY_READ</code> через Basic Auth. Логин и пароль используются для одного запроса и нигде не сохраняются.</p>
    <div class="field">
      <label for="gf_login">Логин или email GitFlic</label>
      <input type="text" id="gf_login" autocomplete="off">
    </div>
    <div class="field">
      <label for="gf_password">Пароль GitFlic</label>
      <input type="password" id="gf_password" autocomplete="new-password">
    </div>
    <div class="grid2">
      <div class="field">
        <label for="gf_token_name">Имя токена</label>
        <input type="text" id="gf_token_name" value="vps-deploy">
      </div>
      <div class="field">
        <label for="gf_expires_at">Срок действия</label>
        <input type="date" id="gf_expires_at" value="<?= h(gmdate('Y-m-d', strtotime('+1 year'))) ?>">
      </div>
    </div>
    <div class="row-inline" style="justify-content:flex-end; margin-top:8px">
      <button type="button" onclick="closeModal('tokenModal')">Закрыть</button>
      <button type="button" class="primary" id="btnCreateToken" onclick="submitCreateToken()">Выпустить и вставить</button>
    </div>
    <div class="modal-status" id="tokenStatus"></div>
    <pre id="tokenDebug" style="display:none"></pre>
  </div>
</div>

<!-- Модальное окно: создание вебхука GitFlic -->
<div class="modal-backdrop" id="hookModal">
  <div class="modal">
    <h3>GitFlic: проверка и создание вебхука</h3>
    <p class="muted" style="margin-top:0">Сначала запрашивает список вебхуков проекта (защита от дубликатов). Admin API-токен нигде не сохраняется.</p>
    <div class="field">
      <label for="gf_admin_token">API-токен администратора проекта GitFlic</label>
      <input type="password" id="gf_admin_token" autocomplete="new-password" placeholder="токен из Настройки -> API Tokens">
    </div>
    <p class="muted" id="hookPreviewUrl"></p>
    <div class="row-inline" style="justify-content:flex-end; margin-top:8px">
      <button type="button" onclick="closeModal('hookModal')">Закрыть</button>
      <button type="button" class="primary" id="btnCreateHook" onclick="submitCreateHook()">Проверить и создать</button>
    </div>
    <div class="modal-status" id="hookStatus"></div>
    <pre id="hookDebug" style="display:none"></pre>
  </div>
</div>

<template id="repoTemplate">
  <div class="repo-row" data-idx="__IDX__">
    <input type="checkbox" name="repos[__IDX__][enable]" value="1" checked>
    <input type="text" class="js-key" name="repos[__IDX__][key]" value="" placeholder="app">
    <input type="text" class="js-url" name="repos[__IDX__][url]" value="" placeholder="https://gitflic.ru/project/user/repo.git">
    <input type="text" class="js-target" name="repos[__IDX__][target]" value="" placeholder="/var/www/site">
    <input type="text" class="js-branch" name="repos[__IDX__][branch]" value="main" placeholder="main">
    <span class="badge js-provider">—</span>
    <div class="actions">
      <button type="button" class="sm js-gf-token" title="Выпустить read-only токен в GitFlic" onclick="openTokenModal(this)" disabled>🔑 Токен</button>
      <button type="button" class="sm js-gf-hook" title="Проверить и создать вебхук в GitFlic" onclick="openHookModal(this)" disabled>🪝 Хук</button>
      <button type="button" class="sm" title="Удалить строку" onclick="removeRow(this)">×</button>
    </div>
  </div>
</template>

<script>
const CSRF = <?= json_encode($csrf) ?>;
let nextIdx = <?= count($repos) ?>;
let activeRow = null;

function detectProvider(url) {
  const s = (url || '').toLowerCase();
  if (s.includes('gitflic.ru')) return 'gitflic';
  if (s.includes('github.com')) return 'github';
  if (s.includes('gitlab.com')) return 'gitlab';
  return s.trim() === '' ? '' : 'other';
}

function updateRowProvider(row, autoBranch) {
  const urlInput = row.querySelector('.js-url');
  const branchInput = row.querySelector('.js-branch');
  const badge = row.querySelector('.js-provider');
  const tokenBtn = row.querySelector('.js-gf-token');
  const hookBtn = row.querySelector('.js-gf-hook');

  const provider = detectProvider(urlInput.value);
  const prevProvider = row.dataset.provider || '';
  row.dataset.provider = provider;

  badge.className = 'badge js-provider' + (provider && provider !== 'other' ? ' ' + provider : '');
  badge.textContent = provider === 'gitflic' ? 'GitFlic'
    : provider === 'github' ? 'GitHub'
    : provider === 'gitlab' ? 'GitLab'
    : provider === 'other' ? 'Другой'
    : '—';

  const isGitFlic = provider === 'gitflic';
  tokenBtn.disabled = !isGitFlic;
  hookBtn.disabled = !isGitFlic;

  if (autoBranch && provider && provider !== prevProvider) {
    if (provider === 'gitflic') {
      branchInput.value = 'master';
    } else if (provider === 'github') {
      branchInput.value = 'main';
    }
  }
}

function bindRow(row) {
  const urlInput = row.querySelector('.js-url');
  urlInput.addEventListener('input', () => updateRowProvider(row, true));
  urlInput.addEventListener('paste', () => setTimeout(() => updateRowProvider(row, true), 0));
  updateRowProvider(row, false);
}

function addRepo() {
  const tpl = document.getElementById('repoTemplate').innerHTML.replace(/__IDX__/g, String(nextIdx++));
  const holder = document.createElement('div');
  holder.innerHTML = tpl.trim();
  const row = holder.firstElementChild;
  document.getElementById('repos').appendChild(row);
  bindRow(row);
}

function removeRow(btn) {
  const rows = document.querySelectorAll('#repos .repo-row');
  if (rows.length <= 1) return;
  btn.closest('.repo-row').remove();
}

function generateSecret() {
  const arr = new Uint8Array(24);
  crypto.getRandomValues(arr);
  document.getElementById('secret').value = Array.from(arr, b => b.toString(16).padStart(2, '0')).join('');
}

function updateNginxPreview() {
  const dir = document.getElementById('deploy_dir').value.replace(/\/+$/, '');
  const sock = document.getElementById('php_sock').value.trim();
  const hookRaw = document.getElementById('hook_url').value.trim();
  let hookPath = '/_deploy_hook';
  try {
    hookPath = new URL(hookRaw).pathname || hookPath;
  } catch (e) {}
  document.getElementById('nginxSnippet').textContent =
    `location = ${hookPath} {\n` +
    `    include fastcgi_params;\n` +
    `    fastcgi_pass unix:${sock};\n` +
    `    fastcgi_param SCRIPT_FILENAME ${dir}/hook.php;\n` +
    `}\n`;
}

function copyText(id) {
  const txt = document.getElementById(id).textContent;
  navigator.clipboard.writeText(txt).catch(() => {});
}

function openTokenModal(btn) {
  activeRow = btn.closest('.repo-row');
  const key = activeRow.querySelector('.js-key').value.trim() || 'repo';
  document.getElementById('gf_token_name').value = 'vps-deploy-' + key;
  document.getElementById('tokenStatus').textContent = '';
  setDebug('tokenDebug', '');
  document.getElementById('tokenModal').classList.add('open');
}

function openHookModal(btn) {
  activeRow = btn.closest('.repo-row');
  const key = activeRow.querySelector('.js-key').value.trim();
  const base = document.getElementById('hook_url').value.trim();
  const sep = base.includes('?') ? '&' : '?';
  document.getElementById('hookPreviewUrl').textContent = 'URL вебхука: ' + base + sep + 'repo=' + key;
  document.getElementById('hookStatus').textContent = '';
  setDebug('hookDebug', '');
  document.getElementById('hookModal').classList.add('open');
}

function closeModal(id) {
  document.getElementById(id).classList.remove('open');
}

function setStatus(elId, text, isOk) {
  const el = document.getElementById(elId);
  el.textContent = text;
  el.className = 'modal-status ' + (isOk ? 'ok' : 'err');
}

function setDebug(elId, text) {
  const el = document.getElementById(elId);
  el.textContent = text || '';
  el.style.display = text ? 'block' : 'none';
}

async function postAction(data) {
  const fd = new FormData();
  fd.append('csrf', CSRF);
  for (const [k, v] of Object.entries(data)) fd.append(k, v);
  const res = await fetch(location.href, { method: 'POST', body: fd });
  return await res.json();
}

async function submitCreateToken() {
  if (!activeRow) return;
  const btn = document.getElementById('btnCreateToken');
  btn.disabled = true;
  setStatus('tokenStatus', 'Запрос к GitFlic API…', true);
  try {
    const json = await postAction({
      action: 'gf_create_token',
      gf_login: document.getElementById('gf_login').value,
      gf_password: document.getElementById('gf_password').value,
      gf_token_name: document.getElementById('gf_token_name').value,
      gf_expires_at: document.getElementById('gf_expires_at').value,
      repo_url: activeRow.querySelector('.js-url').value,
    });
    if (json.ok) {
      if (json.url) {
        activeRow.querySelector('.js-url').value = json.url;
        updateRowProvider(activeRow, false);
      }
      document.getElementById('gf_password').value = '';
      setDebug('tokenDebug', '');
      setStatus('tokenStatus', json.message, true);
    } else {
      setStatus('tokenStatus', json.message || 'Ошибка создания токена', false);
      setDebug('tokenDebug', json.debug || '');
    }
  } catch (e) {
    setStatus('tokenStatus', 'Сбой запроса к установщику', false);
  } finally {
    btn.disabled = false;
  }
}

async function submitCreateHook() {
  if (!activeRow) return;
  const btn = document.getElementById('btnCreateHook');
  btn.disabled = true;
  setStatus('hookStatus', 'Проверка существующих вебхуков…', true);
  try {
    const json = await postAction({
      action: 'gf_create_webhook',
      gf_admin_token: document.getElementById('gf_admin_token').value,
      repo_url: activeRow.querySelector('.js-url').value,
      repo_key: activeRow.querySelector('.js-key').value,
      hook_url: document.getElementById('hook_url').value,
      secret: document.getElementById('secret').value,
    });
    setStatus('hookStatus', json.message || (json.ok ? 'OK' : 'Ошибка'), !!json.ok);
    setDebug('hookDebug', json.debug || '');
  } catch (e) {
    setStatus('hookStatus', 'Сбой запроса к установщику', false);
  } finally {
    btn.disabled = false;
  }
}

async function refreshLog() {
  try {
    const json = await postAction({
      action: 'read_log',
      deploy_dir: document.getElementById('deploy_dir').value,
    });
    if (json.ok) {
      document.getElementById('deployLog').textContent = json.log || '(лог пока пуст)';
    }
  } catch (e) {}
}

document.querySelectorAll('#repos .repo-row').forEach(bindRow);
['deploy_dir', 'php_sock', 'hook_url'].forEach(id => {
  document.getElementById(id).addEventListener('input', updateNginxPreview);
});
</script>
</body>
</html>
