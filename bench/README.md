# Benchmark

Compares the same Laravel application as a directory, a PHAR, a PHAR with gzip and a `.phxl` archive, each with and without an OPcache file cache filled in advance.

```bash
docker build -t phxl-bench -f bench/Dockerfile https://github.com/xl32/phxl.git
docker run --rm --cpuset-cpus 0-3 phxl-bench
```

The build compiles PHP and takes several minutes. The benchmark takes about five. To run only some parts, name them:

```bash
docker run --rm --cpuset-cpus 0-3 phxl-bench php /phxl/bench/bench.php cron burst
```

| Part | What it measures |
|---|---|
| `size` | the size on disk |
| `pages` | PHP-FPM with OPcache in shared memory and no timestamp checks: start and first page, then a later page |
| `start` | PHP-FPM from a directory with a warming script, preloading and the file cache |
| `cron` | `artisan schedule:run` with nothing due |
| `due` | `artisan schedule:run` with one command due, which is a second PHP process |
| `burst` | 100 `schedule:run` processes started at the same moment, as cron does for 100 sites |
| `calls` | file system calls, counted with `strace` |

PHP is built from the [php-src branch](https://github.com/xl32/php-src/pull/2) that adds `realpath()` and `glob()` for `phar://` paths. Without it, Laravel does not run from a PHAR.

## Results

PHP 8.7.0-dev, Laravel 13.50.0, 4 CPU cores, Docker on a local disk. Medians of 9 runs for `pages`, 15 for `start`, 21 for `cron` and `due`, 3 for `burst`.

| | Directory | PHAR | PHAR with gzip | `.phxl` |
|---|---|---|---|---|
| Size | 16.7 MB | 17.2 MB | 5.1 MB | 2.8 MB |
| **With the file cache** | | | | |
| Start and first page | 50 ms | 64 ms | 70 ms | 45 ms |
| Later page | 2.8 ms | 19.0 ms | 8.8 ms | 2.8 ms |
| `schedule:run`, nothing due | 39 ms | 52 ms | 65 ms | 32 ms |
| The same, CPU time | 34 ms | 47 ms | 60 ms | 28 ms |
| `schedule:run`, one command due, CPU time | 73 ms | | | 60 ms |
| 100 x `schedule:run` | 1.22 s | 1.51 s | 1.87 s | 1.05 s |
| File system calls of `schedule:run` | 4,011 | 5,939 | 8,264 | 1,954 |
| **Without the file cache** | | | | |
| Start and first page | 181 ms | 196 ms | 201 ms | 191 ms |
| Later page | 2.5 ms | 19.0 ms | 8.5 ms | 2.5 ms |
| `schedule:run`, nothing due | 104 ms | 119 ms | 133 ms | 117 ms |
| The same, CPU time | 99 ms | 113 ms | 127 ms | 111 ms |
| `schedule:run`, one command due, CPU time | 201 ms | | | 230 ms |
| 100 x `schedule:run` | 3.03 s | 3.45 s | 3.92 s | 3.43 s |
| File system calls of `schedule:run` | 2,798 | 5,524 | 7,849 | 220 |

With `phar.cache_list` the later page from a PHAR takes 19.0 ms. After metadata is added to the archive it takes 2.6 ms. The page fails for a PHAR with gzip.

PHP-FPM from a directory:

| | Ready for requests | First page | Later page |
|---|---|---|---|
| Nothing else | 12 ms | 167 ms | 2.5 ms |
| Warming script | 165 ms | 24 ms | 2.6 ms |
| Preloading | 166 ms | 16 ms | 2.2 ms |
| File cache | 12 ms | 38 ms | 2.7 ms |
| File cache and warming script | 37 ms | 20 ms | 2.8 ms |

## Notes

- All four variants contain the same files, without comments and indentation.
- One PHP-FPM worker answers one request at a time, so these are response times and not a load test.
- The 100 processes of `burst` use the same application. With 100 separate applications the directory would need more memory for the disk cache.
- `due` leaves out the PHAR, because the scheduler starts commands in the directory of the application, which cannot be a `phar://` path. phxl uses the directory of the archive.
