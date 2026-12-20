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
