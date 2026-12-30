# Hello

One class, one template, a web page and a command.

Install the extension first (see the [main README](../../README.md#install)), then:

```bash
cd examples/hello
composer install --no-dev --classmap-authoritative
php ../../phxl-pack.php . /tmp/hello.phxl --list

php /tmp/hello.phxl Ada
# Hello, Ada!
# Served by phar:///tmp/hello.phxl/src/Page.php

php -S localhost:8000 /tmp/hello.phxl
# http://localhost:8000/?name=Ada
```

`--list` shows that `templates/page.html` was packed.

Opcode files for the command:

```bash
php ../../opcache-build.php /tmp/hello-opcache /tmp/hello.phxl
php -d opcache.enable_cli=1 -d opcache.file_cache_only=1 -d opcache.file_cache=/tmp/hello-opcache /tmp/hello.phxl Ada
```
