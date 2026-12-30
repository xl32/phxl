# Puts the same files into a directory, a PHAR, a PHAR with gzip and a .phxl archive. Runs in the directory of the application.
set -e
echo "if (getenv('BENCH_DUE')) \\Illuminate\\Support\\Facades\\Schedule::command('inspire')->everyMinute();" >> routes/console.php
php /phxl/phxl-pack.php . /srv/app.phxl
echo "<?php require __DIR__ . '/app.phxl';" > /srv/artisan # for the commands that the scheduler starts
php -d phar.readonly=0 -r '
$root = "phar:///srv/app.phxl";
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file => $_) {
    $to = "/srv/dir" . substr($file, strlen($root));
    is_dir(dirname($to)) || mkdir(dirname($to), 0755, true);
    copy($file, $to);
}
foreach (["app", "app-gzip", "app-meta", "app-gzip-meta"] as $name) {
    $phar = new Phar("/srv/$name.phar");
    $phar->startBuffering();
    $phar->buildFromDirectory("/srv/dir");
    if (str_contains($name, "gzip")) $phar->compressFiles(Phar::GZ);
    if (str_contains($name, "meta")) $phar->setMetadata(["name" => "bench"]); // for phar.cache_list
    $phar->stopBuffering();
}'
key=$(php -r 'echo base64_encode(random_bytes(32));')
for id in dir app.phar app-gzip.phar app-meta.phar app-gzip-meta.phar app.phxl; do
    root=/srv/$id; [ $id = dir ] || root=phar://$root
    data=/data/$id
    mkdir -p /srv/web /srv/cli /srv/ini/$id /srv/opcache/$id $data/storage/logs $data/storage/framework/views $data/storage/framework/sessions $data/storage/framework/cache/data
    echo "<?php require '$root/public/index.php';" > /srv/web/$id.php
    echo "<?php require '$root/artisan';" > /srv/cli/$id.php
    cat > $data/env.ini <<X
APP_ENV=production
APP_KEY="base64:$key"
SESSION_DRIVER=file
CACHE_STORE=file
LOG_CHANNEL=stderr
LARAVEL_STORAGE_PATH=$data/storage
APP_CONFIG_CACHE=$data/config.php
APP_ROUTES_CACHE=$data/routes.php
APP_EVENTS_CACHE=$data/events.php
X
    cat > /srv/ini/$id/cli.ini <<X
opcache.enable_cli=1
opcache.file_cache_only=1
opcache.validate_timestamps=0
opcache.file_cache=/srv/opcache/$id
opcache.file_cache_read_only=1
X
    php /phxl/bench/bench.php run $id optimize > /dev/null || true # phar.cache_list is not set here, so this works for all
    [ $id = app.phxl ] && root=/srv/$id
    # OPcache writes the files of a PHAR too, but opcache_is_script_cached_in_file_cache() returns false for them,
    # so the script reports them as failed. bench.php checks that they are used.
    php /phxl/opcache-build.php /srv/opcache/$id $root > /tmp/log 2>&1 || [ $id != dir ]
    php /phxl/opcache-build.php --fpm=php-fpm /srv/opcache/$id $root > /tmp/log 2>&1 || [ $id != dir ]
done
chmod -R a+rX /srv
chown -R www-data: /data
