<?php
// Скопируйте этот файл в config.php и задайте свои значения.
// config.php не должен попадать в Git (добавлен в .gitignore).
defined('VPS_DEPLOY_HOOK') || exit(403);

return [
    // Минимум 32 символа (например: openssl rand -hex 24)
    'secret'  => '',
    // Список разрешённых ключей репозиториев (должны совпадать с <key>.git)
    'allowed' => ['app'],
    // Абсолютный путь к файлу лога (по умолчанию deploy.log рядом с hook.php)
    'log'     => __DIR__ . '/deploy.log',
    // Каталог для lock-файлов flock
    'lock_dir' => '/tmp',
];
