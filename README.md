# phxl

phxl packs a PHP application into one compressed, read-only file and runs it from there. Nothing is unpacked to disk.

A new Laravel 13 application without development packages becomes one file of 2.8 MB. The same file runs on PHP 8.5 and 8.6, because it contains source code and no opcodes.

```bash
php phxl-pack.php /path/to/app app.phxl
php app.phxl migrate              # the command line entry point: artisan, bin/console
php -S localhost:8000 app.phxl    # the web entry point: public/index.php
```

The repository has three parts:

- `phxl.c`: the extension that runs `.phxl` files.
- `phxl-pack.php`: builds a `.phxl` file from a Composer application.
- `opcache-build.php`: compiles an application in advance into an OPcache file cache. It works for `.phxl` files and for ordinary directories.

This is a prototype. It has tests and has run two complete applications, but it has not been used in production, and the file format can still change.

## What it changes

Laravel 13 with PHP 8.5.14 in Docker on a local disk, medians of 9 to 33 runs:

| | Directory | `.phxl` | Directory + opcode files | `.phxl` + opcode files |
|---|---|---|---|---|
| Start PHP-FPM and send the first page | 205 ms | 207 ms | 63 ms | 58 ms |
| Every later page | 7.4 ms | 7.0 ms | 7.3 ms | 7.6 ms |
| `artisan list` | 124 ms | 131 ms | 55 ms | 45 ms |
| `artisan schedule:run`, one command due | 240 ms | 260 ms | 110 ms | 79 ms |

The archive alone does not make PHP faster on a local disk. The time is saved by the opcode files, mostly for processes that have just started: cron jobs, command line tools and new containers.

What the archive reduces is the number of file operations, counted with `strace`:

| | Directory | `.phxl` |
|---|---|---|
| First page | 1,125 | 26 |
| `artisan schedule:run`, nothing due | 1,566 | 88 |

On a local disk with a warm cache these operations are cheap. On network storage each one can be a request to the server. The same application on an SMB share, with a delay of 0.5 ms added to each packet from the client and with the opcode files on the local disk (medians of 3 runs):

| | Directory | `.phxl` | Directory + opcode files | `.phxl` + opcode files |
|---|---|---|---|---|
| First page | 3,431 ms | 258 ms | 1,416 ms | 67 ms |
| `artisan schedule:run`, nothing due | 4,961 ms | 252 ms | 2,753 ms | 49 ms |
| Requests to the share for `schedule:run` | 4,571 | 27 | 3,735 | 5 |

[bench](bench) compares a directory, a PHAR and a `.phxl` archive. It runs in Docker, so you can repeat the measurements.

## Install

PHP 8.5 or newer, Linux, libzstd 1.4 or newer.

```bash
apt install libzstd-dev
phpize && ./configure --enable-phxl && make && make test && make install
```

Then add `extension=phxl` to `php.ini`.

## Pack an application

```bash
composer install --no-dev --classmap-authoritative
php phxl-pack.php /path/to/app app.phxl
```

Packed:

- all classes of the Composer class map, and helper files
- the application's own files, such as configuration, routes and views
- every file or directory that packed code refers to with `__DIR__`, such as views and language files in `vendor/`

Not packed: `.env`, cached configuration, routes and events (they hold secrets and absolute paths), `storage/`, `var/`, tests, and the assets in `public/`.

Comments and indentation are removed. Line numbers stay the same, so stack traces still match your source.

| Option | |
|---|---|
| `--include=GLOB` | also pack these files, for a package that finds its files in another way |
| `--exclude=GLOB` | never pack these files |
| `--keep-docs` | keep doc comments, for code that reads them at run time |
| `--list` | print what was packed (`+`) and what was left out of `vendor/` (`-`) |
| `--web=FILE`, `--cli=FILE` | set the entry points |

## Run it

### PHP-FPM

Pass `SCRIPT_FILENAME=/srv/app.phxl` and set `security.limit_extensions = .php .phxl` in the pool. The web server still needs the assets of `public/` on disk. See [nginx.conf](examples/laravel/nginx.conf) and [fpm.conf](examples/laravel/fpm.conf).

### Laravel

Laravel writes to `storage/` and caches its configuration, so it needs a real directory for both. Set these variables for PHP-FPM and for the command line:

```
LARAVEL_STORAGE_PATH=/srv/data/storage
APP_CONFIG_CACHE=/srv/data/config.php
APP_ROUTES_CACHE=/srv/data/routes.php
APP_EVENTS_CACHE=/srv/data/events.php
```

Run `php app.phxl optimize` once per release.

### Cron

Laravel's scheduler starts each command as `php artisan ...` in the application directory. An archive cannot be a working directory, so phxl uses the directory that contains it. Put a file named `artisan` there:

```php
<?php require __DIR__ . '/app.phxl';
```

```
* * * * * cd /srv && php artisan schedule:run
```

### Deployment

Move the new file into place with `mv`, not with `cp` over the old one, and reload PHP-FPM. Running requests keep the version they started with. Without a reload, OPcache notices the new file only if `opcache.validate_timestamps` is on and the modification time differs by at least a second.

## Opcode files

OPcache can keep compiled files in a directory (`opcache.file_cache`), and a new process then loads them instead of compiling the source. Normally the directory fills up as files are used. `opcache-build.php` fills it in advance:

```bash
php opcache-build.php /srv/opcache /srv/app.phxl                  # for the command line
php opcache-build.php --fpm=php-fpm /srv/opcache /srv/app.phxl    # for PHP-FPM
```

It took 2.4 seconds per run for the 6,170 files of the Laravel application. A directory works in the same way: `php opcache-build.php /srv/opcache /srv/app`.

PHP-FPM and the command line need separate runs. PHP accepts an opcode file only if it was made by the same PHP build with the same functions and extensions, and the two do not have the same functions. With `--fpm`, the script starts a temporary PHP-FPM and compiles the files there.

Settings for both:

```ini
opcache.file_cache = /srv/opcache
opcache.file_cache_read_only = 1
opcache.validate_timestamps = 0
```

Additional settings for the command line. PHP reads `php-cli.ini` instead of `php.ini` there, so they can go into that file:

```ini
opcache.enable_cli = 1
opcache.file_cache_only = 1
```

Things to know:

- Run the script on the machine or in the image where the application will run, after every change of PHP, its extensions, the application or its path. PHP silently ignores opcode files that do not fit and compiles the source again.
- Keep the source. PHP still needs it.
- Use a new cache directory for each release if `opcache.validate_timestamps` is off.
- Opcode files are larger than the source, so they save CPU time but increase the amount of data read from disk. Do not put them on network storage: in the SMB test, a first page from a directory then took 8.6 seconds instead of 3.4.
- Use one run per application. OPcache cannot compile two files that declare the same function in one process.
- Files that fail are listed and the exit code is 1. `--exclude=GLOB` leaves files out, and `--only=GLOB` compiles nothing but the files you name.
- Each opcode file gets the owner and the permissions of its source file.

## Examples

- [examples/hello](examples/hello): the smallest application that can be packed.
- [examples/laravel](examples/laravel): Docker images for PHP-FPM, nginx and the scheduler, with opcode files for both kinds of processes.

## Limits

- Archives are read-only. Everything the application writes needs a path outside.
- `GlobIterator` and `glob://` do not work inside an archive.
- An application that calls `stream_wrapper_unregister('phar')` cannot run from an archive.
- Fonts for GD and catalogues for gettext are opened by C libraries, which cannot read archives. phxl copies these files to the temporary directory when they are first used. Other extensions that open files themselves, such as SQLite, need a real file.
- An archive is not protection for source code. Anyone who has the file can read it.

## How it works

Files are served as `phar:///srv/app.phxl/...`, because OPcache caches only `file://` and `phar://` paths and this is hard-coded. Other `phar://` paths go to the phar extension unchanged.

The phar extension supports neither `realpath()` nor `glob()`, and frameworks depend on both. phxl adds `realpath()`, `SplFileInfo::getRealPath()` and `glob()` for its own archives. There is a [prototype for php-src](https://github.com/xl32/php-src/pull/2) that does this for all PHAR files. An [earlier proposal](https://wiki.php.net/rfc/glob_streamwrapper_support) was withdrawn in 2022, because PHP used the `glob()` of the C library and the one in Alpine Linux cannot be extended. Since 8.5 PHP uses its own `glob()` code on all platforms, so this is no longer a problem.

## Format, version 0

All numbers are little-endian on every machine, so an archive built on x86-64 also runs on s390x, and the other way round.

| Offset | Size | Content |
|---|---|---|
| 0 | 4 | `PHXL` |
| 4 | 4 | version: 0 |
| 8 | 4 | compression: 0 = zstd |
| 12 | 4 | packed size of the index |
| 16 | 4 | size of the index |
| 20 | 4 | number of blocks |
| 24 | 4 | number of files |
| 28 | 4 | number of the web entry file |
| 32 | 4 | number of the CLI entry file |
| 36 | 4 | reserved, 0 |
| 40 | | index, then the blocks; each is one zstd frame with a checksum |

The index consists of three parts:

1. Blocks: `u64` offset from the end of the packed index, `u32` packed size, `u32` size.
2. Files, sorted by name: `u32` offset in the name table, `u32` block, `u32` offset in the unpacked block, `u32` size.
3. Name table: names ending with a NUL byte, relative, with `/`.

PHP files share blocks of about 256 KB: this compresses better, and OPcache reads each file only once.
Every other file has its own block, because it can be read in each request.
The same input always gives the same archive.

## Licence

[MIT](LICENSE)
