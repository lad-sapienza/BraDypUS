#!/bin/bash
# Same preparation as bdus-api/docker-entrypoint.sh, then PHP-FPM and Nginx.
set -e

mkdir -p /var/www/html/cache /var/www/html/logs

if ! chown -R www-data:www-data \
    /var/www/html/cache \
    /var/www/html/logs \
    /var/www/html/projects 2>&1; then
    echo "WARNING: chown on cache/logs/projects failed — some app directories may not be writable" >&2
fi

if [ ! -f /var/www/html/vendor/autoload.php ]; then
    echo "vendor/ not found, running composer install..."
    composer install --working-dir=/var/www/html --no-interaction --no-progress
fi

case "${BRADYPUS_SERVE_APP:-1}" in
    1) ln -sf mode-app.conf /etc/nginx/bdus/mode.conf ;;
    0) ln -sf mode-api.conf /etc/nginx/bdus/mode.conf ;;
    *) echo "BRADYPUS_SERVE_APP must be 0 or 1" >&2; exit 1 ;;
esac

# Two servers in one container: if either one ends, stop the other and exit, so that the
# restart policy starts both again.
php-fpm --nodaemonize &
FPM=$!
nginx -c /etc/nginx/bdus/nginx.conf -g 'daemon off;' &
NGINX=$!

stop() { kill -QUIT "$FPM" "$NGINX" 2>/dev/null || true; }
trap 'stop; wait; exit 0' TERM INT

set +e
wait -n "$FPM" "$NGINX"
echo "a server process ended; stopping the container" >&2
stop
wait
exit 1
