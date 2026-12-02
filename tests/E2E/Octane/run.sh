#!/bin/sh
# End-to-end checks of Kura under Laravel Octane, run inside an image built from this directory
# with the Kura checkout mounted at /kura. From the repository root:
#
#   docker build -t kura-octane -f tests/E2E/Octane/Dockerfile tests/E2E/Octane
#   docker run --rm -v "$PWD":/kura kura-octane sh /kura/tests/E2E/Octane/run.sh swoole       # or roadrunner
#
#   docker build -t kura-octane-frankenphp -f tests/E2E/Octane/Dockerfile.frankenphp tests/E2E/Octane
#   docker run --rm -v "$PWD":/kura kura-octane-frankenphp sh /kura/tests/E2E/Octane/run.sh frankenphp
set -eu

SERVER="$1"
E2E=/kura/tests/E2E/Octane

# RoadRunner starts every worker as its own process, so each worker has its own APCu.
case "$SERVER" in
    roadrunner) SUFFIX=-per-worker ;;
    *) SUFFIX= ;;
esac
cd "$APP_DIR"

# Install the mounted Kura checkout into the application, with the end-to-end configuration and data.
composer config repositories.kura '{"type": "path", "url": "/kura", "options": {"symlink": true, "versions": {"niktomo/kura": "dev-main"}}}'
composer require 'niktomo/kura:dev-main' --no-interaction --no-progress --quiet
cp -R "$E2E/app/." .
cat >> .env <<'ENV'
SESSION_DRIVER=array
CACHE_STORE=array
KURA_WARM_TOKEN=e2e-token
KURA_WARM_URL=http://127.0.0.1:8000
ENV

answering() {
    php -r 'exit(@file_get_contents("http://127.0.0.1:8000/up") === false ? 1 : 0);'
}

start() {
    sed -i '/^KURA_REBUILD_STRATEGY=/d' .env
    echo "KURA_REBUILD_STRATEGY=$1" >> .env
    php artisan octane:start --server="$SERVER" --host=127.0.0.1 --port=8000 --workers=4 > /tmp/octane.log 2>&1 &
    OCTANE_PID=$!
    for _ in $(seq 1 60); do
        if answering; then
            return 0
        fi
        if ! kill -0 "$OCTANE_PID" 2> /dev/null; then
            break
        fi
        sleep 1
    done
    echo "Octane ($SERVER) did not start:"
    cat /tmp/octane.log
    exit 1
}

stop() {
    php artisan octane:stop --server="$SERVER" > /dev/null 2>&1 || true
    wait "$OCTANE_PID" 2> /dev/null || true
    for _ in $(seq 1 30); do
        if ! answering; then
            return 0
        fi
        sleep 1
    done
    echo "Octane ($SERVER) did not stop"
    exit 1
}

status=0
echo "== $SERVER, rebuild.strategy = sync"
start sync
KURA_REBUILD_STRATEGY=sync php "$E2E/scenarios.php" "rebuild-command$SUFFIX" || status=1
stop
for strategy in sync after_response; do
    echo "== $SERVER, rebuild.strategy = $strategy"
    start "$strategy"
    KURA_REBUILD_STRATEGY=$strategy php "$E2E/scenarios.php" "self-healing$SUFFIX" || status=1
    stop
done

if [ "$status" -ne 0 ]; then
    echo "--- Octane log"
    cat /tmp/octane.log
fi
exit "$status"
