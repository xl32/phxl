PHP_ARG_ENABLE([phxl], [whether to enable phxl], [AS_HELP_STRING([--enable-phxl], [Enable the .phxl archive loader])])

if test "$PHP_PHXL" != "no"; then
  PKG_CHECK_MODULES([ZSTD], [libzstd >= 1.4.0])
  PHP_EVAL_INCLINE([$ZSTD_CFLAGS])
  PHP_EVAL_LIBLINE([$ZSTD_LIBS], [PHXL_SHARED_LIBADD])
  PHP_SUBST([PHXL_SHARED_LIBADD])
  PHP_NEW_EXTENSION([phxl], [phxl.c], [$ext_shared],, [-Wall -Wextra -Wno-unused-parameter])
  PHP_ADD_EXTENSION_DEP([phxl], [spl])
  PHP_ADD_EXTENSION_DEP([phxl], [phar], [true])
fi
