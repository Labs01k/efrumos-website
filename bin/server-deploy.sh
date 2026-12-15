#!/usr/bin/env bash
# Manual deploy to dev or prod, run over the existing SSH tunnel — explicit
# env+branch arguments, so a copy-pasted command can't silently target the
# wrong server or deploy the wrong branch. See
# efrumos-docs/manual-deploy-runbook.md for the reasoning/background.
#
# The server never talks to GitHub itself — no deploy key, no server-side
# git clone (tried a GitHub deploy key first: `gh repo deploy-key add`
# 404'd, this account isn't a repo admin). Code goes over the same SSH
# tunnel this script already uses for everything else: rsync of whatever
# branch is checked out HERE, in this local working tree.
#
# Usage: bin/server-deploy.sh <dev|prod> <branch> [--build-assets]
#
#   dev|prod        required, no default — picks SSH user/host/container.
#   branch          required, no default — must match the branch actually
#                    checked out locally (checked below); this is a
#                    safety label, not something that triggers a checkout.
#   --build-assets  also runs `npm run build` locally and uploads public/build
#                    (the server has no node/npm — see manual-deploy-runbook.md).
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

ENVIRONMENT="${1:-}"
BRANCH="${2:-}"
BUILD_ASSETS=0
shift 2 2>/dev/null || true
for arg in "$@"; do
  [ "$arg" = "--build-assets" ] && BUILD_ASSETS=1
done

if [ "$ENVIRONMENT" != "dev" ] && [ "$ENVIRONMENT" != "prod" ]; then
  echo "Usage: $0 <dev|prod> <branch> [--build-assets]" >&2
  echo "  (no default on purpose — this must be explicit)" >&2
  exit 1
fi

if [ -z "$BRANCH" ]; then
  echo "Usage: $0 <dev|prod> <branch> [--build-assets]" >&2
  echo "  branch is required — no default (used to silently deploy main)." >&2
  exit 1
fi

CURRENT_BRANCH="$(git rev-parse --abbrev-ref HEAD)"
if [ "$CURRENT_BRANCH" != "$BRANCH" ]; then
  echo "!! Requested branch '$BRANCH' but the local checkout is on '$CURRENT_BRANCH'." >&2
  echo "!! This script deploys whatever is checked out here — git checkout '$BRANCH' first." >&2
  exit 1
fi

# dev is meant to always track stage, not a random feature branch someone
# happened to have checked out — a plain typo/mistake here would silently
# ship the wrong thing to what people expect to be "the stage environment".
if [ "$ENVIRONMENT" = "dev" ] && [ "$BRANCH" != "stage" ]; then
  echo "!! dev is meant to track 'stage', not '$BRANCH'."
  read -r -p "Type '$BRANCH' again to confirm you really want dev on a non-stage branch: " BRANCH_CONFIRM
  if [ "$BRANCH_CONFIRM" != "$BRANCH" ]; then
    echo "Aborted — confirmation didn't match." >&2
    exit 1
  fi
fi

# Override with DEPLOY_SSH_KEY=/path/to/key if your key isn't at the
# default location (e.g. a different machine/account than the original
# deploy setup).
SSH_KEY="${DEPLOY_SSH_KEY:-$HOME/.ssh/external}"

if [ ! -f "$SSH_KEY" ]; then
  echo "!! SSH key not found at $SSH_KEY" >&2
  echo "!! Set DEPLOY_SSH_KEY=/path/to/your/key if it's somewhere else." >&2
  exit 1
fi

if [ "$ENVIRONMENT" = "dev" ]; then
  SSH_TARGET="dev_efrumos_md@efrumos.md"
  CONTAINER="php8.2-dev_efrumos_md"
  DOMAIN="dev.efrumos.md"
else
  SSH_TARGET="hosting_efrumos_md@efrumos.md"
  CONTAINER="php8.2-hosting_efrumos_md"
  DOMAIN="www.efrumos.md"
fi

echo "==> Target: $ENVIRONMENT ($SSH_TARGET, container $CONTAINER, $DOMAIN), branch $BRANCH"
read -r -p "Type '$ENVIRONMENT' again to confirm: " CONFIRM
if [ "$CONFIRM" != "$ENVIRONMENT" ]; then
  echo "Aborted — confirmation didn't match." >&2
  exit 1
fi

# BatchMode=yes: never fall back to an interactive password prompt (there's
# no one to type it in a script) — fail fast and loud instead if the key
# doesn't work, rather than hanging.
#
# ControlMaster=no / ControlPath=none: this host resets multiplexed master
# connections ("mux_client_request_session: read from master failed:
# Connection reset by peer" / "Failed to connect to new control master"),
# and a stale ~/.ssh/sockets/* then breaks every deploy. Force plain,
# independent connections. Combined with the single-session deploy below,
# the whole run is exactly ONE ssh connection — this host's connection-rate
# limiting denies a second key auth made seconds after a successful one.
SSH_OPTS=(-i "$SSH_KEY" -o BatchMode=yes -o ControlMaster=no -o ControlPath=none)
ssh_do() { ssh "${SSH_OPTS[@]}" "$SSH_TARGET" "$@"; }

if [ "$BUILD_ASSETS" = "1" ]; then
  echo "==> Building frontend assets locally (server has no node/npm)"
  npm ci
  npm run build
fi

# public/upfiles — real uploaded files (products/shops/shade photos), NOT
# the static git snapshot of the same path (38303 files, committed for
# local dev). A plain rsync (no --delete, but no exclude either) would
# silently overwrite any real file whose name collides with the older
# git snapshot. vendor/node_modules/storage — regenerated or already
# server-local, never overwrite from the local machine's copy.
# Only prod skips dev dependencies. dev is meant for actually poking at
# things (debugbar, ide-helper, faker) — --no-dev there just means anyone
# who flips DEBUGBAR_ENABLED=true (as happened the first time we deployed
# here) gets "Class ... not found" instead of a working toolbar.
if [ "$ENVIRONMENT" = "prod" ]; then
  COMPOSER_FLAGS="--no-dev --optimize-autoloader"
else
  COMPOSER_FLAGS="--optimize-autoloader"
fi

# public/build — normally regenerated server-side... except the server has
# no node/npm, so with --build-assets we ship the local build in the same
# tarball (drop it from the exclude list below).
BUILD_EXCLUDE=(--exclude='public/build')
[ "$BUILD_ASSETS" = "1" ] && BUILD_EXCLUDE=()

# ONE ssh connection for the whole deploy: the code tarball is streamed on
# stdin and the remote script starts by extracting it (`tar xzf -`), then
# runs composer/migrate/patches/caches/fpm-reload in the same session.
#
# Why one connection and not one-per-step (or even two): this host has
# aggressive connection-rate limiting — a second key auth seconds after a
# successful one gets "Permission denied (publickey,password)" even though
# the key is fine (seen repeatedly). ControlMaster multiplexing isn't a way
# around it either: this host resets the mux master and a stale
# ~/.ssh/sockets/* then wedges every later deploy.
#
# tar over ssh, not rsync — rsync isn't on every machine this runs from
# (plain Git-Bash/Windows has ssh/tar but no rsync). One-directional, not
# incremental, so tar is enough. Exclusions mirror the old rsync ones.
#
# 2026-09-10 incident: docker-compose.yml was NOT excluded on an earlier
# version — it overwrote the server's real one (managing
# php8.2-{dev,hosting}_efrumos_md) with this repo's local dev compose file;
# something reconciled against it and deleted the dev container. Never sync
# compose files or the Dockerfile — server-side container lifecycle is by
# hand, same as .env.
#
# T-001 / 2026-09-23: php-conf.d as a whole is still excluded on purpose —
# don't overwrite whatever else lives there (extensions, timezone; that file
# turned out to be Puppet-managed and reverted a manual edit within two days,
# found while chasing this same upload-limit issue). Our own override ships
# as a SEPARATE file Puppet doesn't know about, base64'd through so it can
# ride inside the single ssh session below instead of a second connection
# (this host rate-limits a second key auth right after a successful one).
PHP_UPLOAD_INI_B64="$(base64 -w0 php-conf.d/site-php-settings.ini 2>/dev/null || base64 php-conf.d/site-php-settings.ini | tr -d '\n')"

# 2026-12-15 incident: storage/app/victoriabank-keys was NOT excluded on an
# earlier version — tar tried to overwrite the server's real bank keys
# (owned by www-data, different keys per environment by design), failed on
# permissions mid-extraction, and aborted the whole remote script (set -e)
# before composer/migrate/fpm-reload ran. Never sync these — real keys are
# installed by hand per environment, same as .env.
echo "==> Deploying $BRANCH to $ENVIRONMENT in one SSH session (sync + composer + migrations + patches + caches + fpm reload)"
tar czf - \
  --exclude='.git' --exclude='.env' --exclude='mariadb.info' --exclude='php-conf.d' \
  --exclude='public/upfiles' "${BUILD_EXCLUDE[@]}" --exclude='vendor' \
  --exclude='node_modules' --exclude='storage/logs' --exclude='storage/framework' \
  --exclude='docker-compose*.yml' --exclude='Dockerfile' --exclude='docker' \
  --exclude='bootstrap/cache' --exclude='storage/app/victoriabank-keys' \
  . | ssh "${SSH_OPTS[@]}" "$SSH_TARGET" "$(cat <<REMOTE_SCRIPT
set -euo pipefail
cd ~

echo "-- Extracting synced code"
tar xzf -

# Laravel needs these to exist even though git doesn't track them (runtime
# artifacts) — on a server that never had them (fresh dev, this session)
# they're just missing entirely, not "old and excluded from overwrite".
mkdir -p storage/logs storage/framework/cache/data storage/framework/sessions storage/framework/views storage/framework/testing bootstrap/cache

# .env at 640 (owner+group read), not 600: php-fpm's pool runs workers as
# www-data (group), not the deploying user — 600 makes dotenv's safeLoad()
# silently fail to read it (no exception, just no config at all) for every
# real web request while \`docker exec ... php artisan\` (running as root)
# keeps working fine and hides the problem. Found the hard way on dev.
chmod 640 .env 2>/dev/null || true

if [ ! -f .env ]; then
  echo "!! No .env on $ENVIRONMENT yet — deploy stopped here on purpose." >&2
  echo "!! Create it by hand first (see manual-deploy-runbook.md step 3), then re-run this script." >&2
  exit 1
fi

# 2026-09-28/29: тот же switch на системный php 8.5 (см. комментарий ниже
# про \`\$ARTISAN\`) ломает и composer — не только "нет модуля", а жёстче:
# nette/schema, htmlpurifier и др. в composer.lock требуют php <8.3, на 8.5
# \`composer install\` падает на platform-check ещё до наших расширений.
# \`php8.2 \$(command -v composer)\` — тот же composer, явно под старым PHP,
# независимо от того, куда сегодня указывает /etc/alternatives/php.
echo "-- composer install (явно под php8.2, не системным php — см. комментарий выше)"
php8.2 \$(command -v composer) install $COMPOSER_FLAGS

# Всё, что трогает БД, идёт через контейнер ($CONTAINER, свой PHP 8.2 +
# pdo_mysql), не через хостовый \`php\`. 2026-09-28: хостовый \`php\`
# (/etc/alternatives/php) кто-то переключил на 8.5 без pdo_mysql —
# \`php artisan migrate\` на хосте в тот же день упал бы с "could not find
# driver". Контейнер этой подменой не затронут — свой PHP, не системный.
# -w — рабочая директория внутри контейнера (там смонтирован код), по
# умолчанию /var/www/html, где artisan нет.
ARTISAN="docker exec -w /usr/src/myapp $CONTAINER php artisan"

echo "-- Running migrations"
\$ARTISAN migrate --force

# database/sql/*.sql — идемпотентные патчи схемы и данных, которые не входят
# в artisan migrate (структура сайта живёт в дампе). Локально их накатывает
# bin/local-up.sh; на сервере нет ни compose, ни mysql-клиента, поэтому здесь
# та же работа делается artisan-командой через подключение приложения.
# Без этого шага на сервере не появятся goods_shop_rests, shade_img,
# store_guid, orders.pickup_shop_id, координаты магазинов и раздел CMS
# «Палитра оттенков» — карточка товара и самовывоз упадут.
echo "-- Applying database/sql patches"
\$ARTISAN db:apply-sql-patches

# Кеши, которые строятся командами по расписанию: на свежем сервере они пусты
# до первого запуска scheduler'а, и до тех пор блок «С этим товаром покупают»
# теряет источник «часто покупают вместе», а витрина вариантов оттенков пуста.
# Прогреваем сразу, чтобы деплой не оставлял сайт в частично рабочем виде.
# Регулярность обеспечивает cron (см. напоминание в конце скрипта).
echo "-- Warming recommendation/variant caches"
\$ARTISAN recommendations:recalc-bought-together
\$ARTISAN shades:rebuild-variants

echo "-- Fixing storage/bootstrap permissions"
# 2026-10-16 incident: artisan above runs INSIDE the container (\$ARTISAN =
# docker exec ...), where the default user is root — migrations/cache-warm
# commands can create storage/framework/{views,cache,sessions} files owned
# by root. The host-side deploying user is NOT root and can't chown those
# (silently failed before, hidden by \`|| true\`), so php-fpm (www-data)
# then can't write newly compiled blade templates there -> 500 on the next
# page whose view cache needs rebuilding. Fix it from INSIDE the container,
# as root, not from the host.
docker exec -u root -w /usr/src/myapp $CONTAINER chown -R www-data:www-data storage/framework bootstrap/cache 2>/dev/null || true
# Still best-effort for whatever the host-side deploying user already owns
# (logs etc.) — never let this abort the deploy before the restart below.
chown -R \$(whoami):www-data storage bootstrap/cache 2>/dev/null || true

# T-001: upload-limit override (php-conf.d/site-php-settings.ini in the
# repo), rewritten on every deploy so it survives whatever reverted the
# manual edit on dev between 2026-09-21 and 2026-09-23 (see comment above the
# tar command). mkdir -p in case this account never had php-conf.d/ at all.
echo "-- Writing PHP upload-limit override (php-conf.d/site-php-settings.ini, T-001)"
mkdir -p php-conf.d
echo '$PHP_UPLOAD_INI_B64' | base64 -d > php-conf.d/site-php-settings.ini

# NEVER \`docker restart $CONTAINER\` here. The container is run by a
# Puppet-managed systemd unit (docker-$CONTAINER.service) whose ExecStart is
# \`docker start -a <name>\` in the foreground. \`docker restart\` makes that
# attached client exit 0 -> systemd (Restart=on-failure) treats it as a
# clean stop -> runs ExecStop -> \`docker stop && docker rm\` -> the container
# is DESTROYED and the site 502s until Puppet or an admin recreates it
# (incident 2026-09-10, twice). To pick up new autoloader/opcache we only
# need php-fpm (PID 1 in the container) to reload — SIGUSR2 does a graceful
# reload without touching the container lifecycle.
echo "-- Reloading php-fpm in $CONTAINER (graceful, no container restart — see comment)"
# \`docker kill --signal\`, not \`docker exec ... kill\`: the php:8.2 image is
# minimal and ships no kill binary. This delivers USR2 straight to PID 1
# (php-fpm master -> graceful worker reload, picks up new opcache) without
# touching the container lifecycle.
docker kill --signal=USR2 $CONTAINER 2>/dev/null || echo "   (couldn't signal php-fpm; opcache will revalidate on its own)"

echo "-- Post-deploy checks"
\$ARTISAN migrate:status 2>&1 | tail -n 5 || true
curl -sS -o /dev/null -w '   HTTP %{http_code} https://$DOMAIN/\n' "https://$DOMAIN/" || true
REMOTE_SCRIPT
)"

echo
echo "Done. Deployed to $ENVIRONMENT ($DOMAIN)."
[ "$BUILD_ASSETS" = "0" ] && echo "Note: ran without --build-assets — frontend assets were NOT rebuilt/uploaded."

# Разовые серверные настройки, которые этот скрипт не делает и делать не должен
# (они переживают деплой). Без первого пункта кеши протухнут через сутки,
# без второго очередь не разбирается и заказы не уходят в 1С/Bitrix24.
#
# 2026-10-19 инцидент: прежняя версия этой подсказки советовала голый
# хостовый `php` — тот же баг, что уже один раз ломал 1С-синк (хостовый php
# внезапно меняется/теряет модули независимо от нас, Puppet этим не
# управляет). cron ОБЯЗАН идти через docker exec в $CONTAINER, как и всё
# остальное в этом скрипте — никогда не вызывать artisan хостовым php.
cat <<REMINDER

Проверьте один раз на сервере (deploy этого не настраивает):
  1) cron:   * * * * * docker exec -w /usr/src/myapp $CONTAINER php artisan schedule:run >> /dev/null 2>&1
     (НЕ хостовым php — он independent от контейнера и может быть без нужных модулей, см. комментарий выше)
  2) очередь: QUEUE_CONNECTION в .env + запущенный воркер (php artisan queue:work),
     иначе SubmitOrderToIntegrationLayerJob выполняется внутри запроса оформления.
REMINDER
