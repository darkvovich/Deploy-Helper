# VPS Deploy (Nginx + PHP-FPM, вне webroot)

Минимальный закрытый деплой-хук для VPS: конфиг, bare-репозитории, скрипт выгрузки и логи лежат вне корня сайта (например, в `/srv/deploy/`), а наружу через Nginx выставлен только один секретный URL, который сразу отдаёт `202 Accepted` и запускает `deploy.sh` в фоне через `flock`.

## Файлы

| Файл | Куда класть на VPS | Назначение |
|---|---|---|
| `install.php` | временно открыть через Nginx, **удалить после настройки** | UI-установщик: проверка окружения, генерация `config.php`/`deploy.sh`/`hook.php`, автоопределение GitFlic/GitHub, выпуск read-only токена и вебхука GitFlic (с защитой от дубликатов), ручной деплой и просмотр лога |
| `deploy.sh` | `<DEPLOY_DIR>/deploy.sh` (`chmod +x`) | Универсальный скрипт: сам определяет свою папку, делает `git fetch` и `reset --hard "refs/heads/$BRANCH"` в `deploy.target` |
| `hook.php` | `<DEPLOY_DIR>/hook.php` | Приёмник вебхуков (GitHub HMAC, GitFlic secret, GitLab token), асинхронный запуск через `flock` |
| `config.example.php` | скопировать в `<DEPLOY_DIR>/config.php` | Секрет, список разрешённых репозиториев и путь к логу (сам `config.php` в `.gitignore`) |
| `nginx-hook.conf` | фрагмент в конфиг сайта Nginx | `location` на секретный URL с `fastcgi_pass unix:<PHP_SOCK>;` |

## Почему не shared-хук как есть

- **Nginx игнорирует `.htaccess`** — на VPS папку `.deploy` нельзя закрыть через `.htaccess`, поэтому вся механика вынесена вне webroot.
- **Поддержка GitHub / GitLab / GitFlic** в одном `hook.php` (в shared-режиме Webhook + Git работает только GitFlic).
- **Нет таймаутов и гонок**: ответ `202` уходит сразу через `fastcgi_finish_request()`, параллельные пуши защищены `flock -n`.
- **Нет конфликта с одноимёнными тегами**: используется `reset --hard "refs/heads/$BRANCH"` вместо короткого имени ветки.

## Важно для WordPress и частичного деплоя

Если в репозитории лежат **только** плагин или тема (без ядра CMS и конфига), **нельзя** ставить `deploy.target` на корень сайта — `git reset --hard` удалит всё, чего нет в репозитории. Указывайте конкретные каталоги:
- `/var/www/<site>/wp-content/plugins/<plugin>`
- `/var/www/<site>/wp-content/themes/<theme>`

## Быстрая настройка через UI (`install.php`)

1. Подготовьте каталог на сервере один раз:
   ```bash
   sudo mkdir -p /srv/deploy && sudo chown www-data:www-data /srv/deploy
   ```
2. Залейте `vps/install.php` во временный URL на VPS (или в корень сайта под случайным именем) и откройте в браузере.
3. Проверьте блок «Проверка окружения», заполните каталог деплоя (`/srv/deploy`), базовый URL хука и список репозиториев:
   - при вставке URL провайдер определяется автоматически: **GitFlic** → ветка `master` и активные кнопки **«🔑 Токен»** / **«🪝 Хук»**; **GitHub** → ветка `main` (кнопки GitFlic API выключены);
   - **«🔑 Токен»** выпускает `REPOSITORY_READ`-токен через GitFlic API (пароль не сохраняется) и сразу подставляет его в URL;
   - **«🪝 Хук»** сначала запрашивает список вебхуков проекта (защита от дубликатов) и создаёт хук на событие `BRANCH_UPDATE`.
4. Нажмите **«🚀 Установить / обновить»**, скопируйте сгенерированный блок `location` в конфиг Nginx (`sudo nginx -t && sudo systemctl reload nginx`).
5. **Сразу удалите `install.php` с сервера.**

---

## Настройка на VPS вручную (SSH)

### 1. Создать каталог деплоя и склонировать bare-репозитории

```bash
DEPLOY_DIR=/srv/deploy
sudo mkdir -p "$DEPLOY_DIR"
sudo chown -R www-data:www-data "$DEPLOY_DIR"

sudo -u www-data bash <<'EOF'
git clone --bare "https://TOKEN@github.com/user/repo.git" /srv/deploy/app.git
git --git-dir=/srv/deploy/app.git config deploy.target "/var/www/<site>"
git --git-dir=/srv/deploy/app.git config deploy.branch "main"
EOF
```

*(Если деплоятся несколько репозиториев — например, отдельно плагин и тема — повторите `git clone --bare` и `git config` для каждого ключа.)*

### 2. Разместить `deploy.sh` и проверить вручную

Скопируйте `vps/deploy.sh` в `$DEPLOY_DIR/deploy.sh`, затем:

```bash
sudo chown www-data:www-data /srv/deploy/deploy.sh
sudo chmod +x /srv/deploy/deploy.sh

sudo -u www-data /srv/deploy/deploy.sh app
```

При необходимости добавьте в конец `deploy.sh` post-deploy шаги (`composer install --no-dev`, сброс OPcache, `systemctl reload php-fpm` и т. п.).

### 3. Сгенерировать секрет и настроить `config.php`

```bash
openssl rand -hex 24
```

Скопируйте `vps/hook.php` в `$DEPLOY_DIR/hook.php` и `vps/config.example.php` в `$DEPLOY_DIR/config.php`. Впишите сгенерированный секрет в `secret` и ключи ваших репозиториев в `allowed`:

```bash
sudo chown www-data:www-data /srv/deploy/hook.php /srv/deploy/config.php
sudo chmod 640 /srv/deploy/config.php
```

### 4. Подключить в Nginx

Вставьте содержимое `vps/nginx-hook.conf` в блок `server { ... }` на `443 ssl` вашего сайта **перед** `location / {` (во второй `server` на порт 80 добавлять не нужно — он только редиректит на HTTPS).

```nginx
    location = /_deploy_<RANDOM_HEX> {
        include fastcgi_params;
        fastcgi_pass unix:<PHP_SOCK>;
        fastcgi_param SCRIPT_FILENAME /srv/deploy/hook.php;
    }

    location / {
        try_files $uri $uri/ /index.php?$args;
    }
```

> Используется `include fastcgi_params;` вместо `snippets/fastcgi-php.conf`: стандартный сниппет Ubuntu/Debian содержит `try_files $fastcgi_script_name =404;`, из-за чего Nginx искал бы файл внутри корня сайта вместо `/srv/deploy/hook.php` и возвращал `404`.

Случайный путь можно сгенерировать командой `openssl rand -hex 8`. Проверка и перезагрузка:

```bash
sudo nginx -t && sudo systemctl reload nginx
```

### 5. Права на целевые папки и URL вебхуков

```bash
sudo chown -R www-data:www-data /var/www/<site>
```

В настройках вебхуков в гите укажите URL вида:
- `https://example.com/_deploy_<RANDOM_HEX>?repo=<key>`

Лог деплоя:

```bash
tail -f /srv/deploy/deploy.log
```

## Альтернатива без PHP (`webhook` + `systemd`)

Если PHP на сервере не нужен, можно поставить `sudo apt install webhook`, описать хук в `/etc/webhook.conf` (для GitHub — `payload-hmac-sha256` по заголовку `X-Hub-Signature-256`, для GitFlic — `value` по `Gitflic-Webhook-Secret`) и проксировать закрытый `location` в Nginx на `http://127.0.0.1:9000/hooks/<id>`.
