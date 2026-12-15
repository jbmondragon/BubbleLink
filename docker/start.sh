#!/bin/sh
set -e

if [ -z "$APP_KEY" ] && [ "$DB_CONNECTION" = "sqlite" ]; then
    # The demo resets on every start, so a temporary key is enough.
    APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
    export APP_KEY
fi

# Stop early with a clear message. Laravel would start, then fail on every page.
if ! php -r '$k = (string) getenv("APP_KEY"); $k = str_starts_with($k, "base64:") ? base64_decode(substr($k, 7), true) : $k; exit(is_string($k) && strlen($k) === 32 ? 0 : 1);'; then
    echo "APP_KEY is missing or invalid. Generate one in Git Bash, macOS or Linux with: echo \"base64:\$(openssl rand -base64 32)\"" >&2
    exit 1
fi

# Render provides the public URL at runtime.
export APP_URL="${APP_URL:-${RENDER_EXTERNAL_URL:-http://localhost:$PORT}}"

# Hosts choose the port, so Apache is configured when the container starts.
echo "Listen $PORT" > /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:$PORT>/" /etc/apache2/sites-available/000-default.conf

as_app() {
    su -s /bin/sh -p www-data -c "$1"
}

if [ "$DB_CONNECTION" = "sqlite" ] && [ ! -f database/database.sqlite ]; then
    # A new container has no database: create the demo data.
    as_app "touch database/database.sqlite"
    as_app "php artisan migrate --seed --force"
else
    as_app "php artisan migrate --force"
fi

as_app "php artisan config:cache && php artisan route:cache && php artisan view:cache"

exec apache2-foreground
