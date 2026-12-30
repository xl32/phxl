# The configuration is cached when the container starts, because it holds the secrets of this environment.
set -e
mkdir -p /data/storage/logs /data/storage/framework/views /data/storage/framework/cache/data /data/storage/framework/sessions
php artisan optimize
exec "$@"
