# Laravel in Docker

Copy this directory into your application as `docker/` and start it:

```bash
cp -r examples/laravel /path/to/app/docker
cd /path/to/app
docker compose -f docker/compose.yaml up --build
```

The application is then at http://localhost:8080. It takes its settings from `.env` when a container starts. `.env` is not copied into the images.

| Container | |
|---|---|
| `app` | PHP-FPM with `app.phxl` |
| `scheduler` | the same image, runs `php artisan schedule:work` |
| `web` | nginx with the assets of `public/` |

| File | |
|---|---|
| `Dockerfile` | builds the extension, the archive and the opcode files |
| `php.ini` | OPcache settings for all PHP processes |
| `php-cli.ini` | OPcache settings for the command line only |
| `fpm.conf` | lets PHP-FPM run `.phxl` files |
| `start.sh` | creates the storage directories and caches the configuration when a container starts |

## Before you use it for a real application

- Add the PHP extensions you need to the first stage of the `Dockerfile`. All later stages use it, so the opcode files fit the final image.
- Build your assets before the images, for example with `npm run build`, so that `public/build` exists.
- `/data` is not a volume and is lost with its container. Keep uploads, logs, the database and sessions elsewhere, or mount a volume at `/data/storage`.
- The `Dockerfile` takes the current version of phxl. Pin it to a commit: `ADD https://github.com/xl32/phxl.git#<commit> /usr/src/phxl`.

## Without Docker

`nginx.conf`, `fpm.conf` and the two `.ini` files work on an ordinary server too. Replace `app:9000` with the address of your PHP-FPM, set the four Laravel variables from the [main README](../../README.md#run-it) in the pool, and use a crontab line instead of the `scheduler` container:

```
* * * * * cd /srv && php artisan schedule:run
```
