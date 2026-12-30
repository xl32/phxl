/* phxl: runs a PHP application from one compressed .phxl archive.
 *
 * Files are served as phar:///path/app.phxl/file, because OPcache caches no
 * other scheme than file:// and phar://. All other phar:// paths go to ext/phar.
 * The archive format is described in README.md. */

#ifdef HAVE_CONFIG_H
# include "config.h"
#endif
#include "php.h"
#include "SAPI.h"
#include "php_glob.h"
#include "ext/standard/info.h"
#include "ext/standard/php_filestat.h"
#include "main/php_open_temporary_file.h"
#include "ext/spl/spl_directory.h"
#include "zend_smart_str.h"
#include <dirent.h>
#include <fcntl.h>
#include <zstd.h>

#define PHXL_VERSION "0.1.0"
#define PHXL_EXT ".phxl"
#define PHXL_SCHEME "phar://"
#define PHXL_BLOCK_SIZE (256 * 1024) /* used for building; the loader takes any size */
#define PHXL_CACHE 16                /* unpacked blocks kept during a request */
#define PHXL_MAX_INDEX (256 * 1024 * 1024)

typedef struct {
	char magic[4]; /* PHXL */
	uint32_t version;
	uint32_t compression; /* 0 = zstd */
	uint32_t index_packed;
	uint32_t index_size;
	uint32_t blocks;
	uint32_t files;
	uint32_t web; /* number of the entry file for web requests */
	uint32_t cli; /* and for the command line */
	uint32_t reserved;
} phxl_header;

typedef struct {
	uint64_t offset; /* from the end of the index */
	uint32_t packed;
	uint32_t size;
} phxl_block;

typedef struct {
	uint32_t name; /* offset in the name table */
	uint32_t block;
	uint32_t offset; /* in the unpacked block */
	uint32_t size;
} phxl_file;

typedef struct {
	int fd;
	uint64_t request; /* last request that checked the file on disk */
	zend_stat_t sb;
	phxl_header h;
	char *index;
	const phxl_block *blocks;
	const phxl_file *files; /* sorted by name */
	const char *names;
	size_t path_len;
	char path[MAXPATHLEN];
} phxl_archive;

typedef struct {
	phxl_archive *archive; /* NULL if it cannot be read */
	const char *error;
	size_t len;
	char name[MAXPATHLEN]; /* normalized, "" is the root */
} phxl_path;

ZEND_BEGIN_MODULE_GLOBALS(phxl)
	HashTable archives; /* real path => archive, kept between requests */
	HashTable seen;     /* path as given => archive, for this request */
	uint64_t request;
	ZSTD_DCtx *dctx;
	uint32_t tick;
	struct {
		const phxl_archive *archive;
		zend_string *data;
		uint32_t block;
		uint32_t used;
	} cache[PHXL_CACHE];
ZEND_END_MODULE_GLOBALS(phxl)

ZEND_DECLARE_MODULE_GLOBALS(phxl)
#define PHXL_G(v) ZEND_MODULE_GLOBALS_ACCESSOR(phxl, v)

#if defined(ZTS) && defined(COMPILE_DL_PHXL)
ZEND_TSRMLS_CACHE_DEFINE()
#endif

static const php_stream_wrapper *phar_wrapper; /* the one of ext/phar, or NULL */
static zend_string *(*orig_resolve_path)(zend_string *filename);
static zend_op_array *(*orig_compile_file)(zend_file_handle *file_handle, int type);
static zif_handler orig_realpath, orig_glob, orig_get_real_path;
static zend_function *get_pathname;

#if PHP_VERSION_ID >= 80600
# define phxl_log_error(wrapper, context, options, ...) \
	php_stream_wrapper_log_error(wrapper, context, options, E_WARNING, true, ZEND_ENUM_StreamErrorCode_OpenFailed, __VA_ARGS__)
#else
# define phxl_log_error(wrapper, context, options, ...) php_stream_wrapper_log_error(wrapper, options, __VA_ARGS__)
#endif

static bool phxl_has_ext(const zend_string *s, const char *ext, size_t len)
{
	return ZSTR_LEN(s) > len && memcmp(ZSTR_VAL(s) + ZSTR_LEN(s) - len, ext, len) == 0;
}

/* {{{ archives */

static bool phxl_pread(int fd, void *buf, size_t len, uint64_t offset)
{
	char *p = buf;
	while (len) {
		ssize_t n = pread(fd, p, len, (off_t) offset);
		if (n < 0 && errno == EINTR) {
			continue;
		}
		if (n <= 0) {
			return false;
		}
		p += n;
		len -= n;
		offset += n;
	}
	return true;
}

/* Archives are little-endian on every machine. These two convert from the file and to it. */
static void phxl_swap32(void *numbers, size_t count)
{
#ifdef WORDS_BIGENDIAN
	for (uint32_t *n = numbers; count--; n++) {
		*n = __builtin_bswap32(*n);
	}
#endif
}

static void phxl_swap_index(char *index, uint32_t blocks, uint32_t files)
{
#ifdef WORDS_BIGENDIAN
	phxl_block *b = (phxl_block *) index;
	for (; blocks--; b++) {
		b->offset = __builtin_bswap64(b->offset);
		phxl_swap32(&b->packed, 1);
		phxl_swap32(&b->size, 1);
	}
	phxl_swap32(b, (size_t) files * (sizeof(phxl_file) / sizeof(uint32_t)));
#endif
}

static void phxl_swap_header(phxl_header *h)
{
	phxl_swap32((char *) h + sizeof(h->magic), (sizeof(*h) - sizeof(h->magic)) / sizeof(uint32_t));
}

static bool phxl_unpack(void *dst, size_t size, const void *src, size_t packed)
{
	if (!PHXL_G(dctx) && !(PHXL_G(dctx) = ZSTD_createDCtx())) {
		return false;
	}
	/* also verifies the checksum of the frame */
	return ZSTD_decompressDCtx(PHXL_G(dctx), dst, size, src, packed) == size;
}

static void phxl_free(phxl_archive *a)
{
	for (int i = 0; i < PHXL_CACHE; i++) {
		if (PHXL_G(cache)[i].data && PHXL_G(cache)[i].archive == a) {
			zend_string_release(PHXL_G(cache)[i].data);
			PHXL_G(cache)[i].data = NULL;
			PHXL_G(cache)[i].used = 0;
		}
	}
	if (a->fd >= 0) {
		close(a->fd);
	}
	free(a->index);
	free(a);
}

static void phxl_free_zv(zval *zv)
{
	phxl_free(Z_PTR_P(zv));
}

/* The archive can come from anywhere: after this check, all numbers in the index can be trusted.
 * Call it once, it also converts them. */
static const char *phxl_check_index(const phxl_archive *a)
{
	const phxl_header *h = &a->h;
	uint64_t tables = (uint64_t) h->blocks * sizeof(phxl_block) + (uint64_t) h->files * sizeof(phxl_file);

	if (tables >= h->index_size || a->index[h->index_size - 1] != '\0' || h->web >= h->files || h->cli >= h->files) {
		return "damaged index";
	}
	phxl_swap_index(a->index, h->blocks, h->files);
	size_t names = h->index_size - tables;
	uint64_t data = (uint64_t) a->sb.st_size - sizeof(*h) - h->index_packed;

	for (uint32_t i = 0; i < h->blocks; i++) {
		if (a->blocks[i].offset > data || a->blocks[i].packed > data - a->blocks[i].offset || a->blocks[i].size > INT32_MAX) {
			return "truncated archive";
		}
	}
	for (uint32_t i = 0; i < h->files; i++) {
		const phxl_file *f = &a->files[i];
		if (f->name >= names || f->block >= h->blocks
		 || (uint64_t) f->offset + f->size > a->blocks[f->block].size
		 || strlen(a->names + f->name) - 1 >= MAXPATHLEN / 2 /* also refuses empty names */
		 || (i && strcmp(a->names + f[-1].name, a->names + f->name) >= 0)) {
			return "damaged index";
		}
	}
	return NULL;
}

static phxl_archive *phxl_load(const char *path, const char **error)
{
	phxl_archive *a = calloc(1, sizeof(*a));
	char *packed = NULL;

	if (!a) {
		*error = "out of memory";
		return NULL;
	}
	a->path_len = strlen(path);
	memcpy(a->path, path, a->path_len + 1);
	a->fd = VCWD_OPEN(path, O_RDONLY | O_CLOEXEC);

	if (a->fd < 0 || zend_fstat(a->fd, &a->sb) != 0) {
		*error = "cannot open the file";
	} else if (!phxl_pread(a->fd, &a->h, sizeof(a->h), 0) || memcmp(a->h.magic, "PHXL", 4) != 0) {
		*error = "not a phxl archive";
	} else if (phxl_swap_header(&a->h), a->h.version != 0) {
		*error = "unknown format version, a newer phxl extension is needed";
	} else if (a->h.compression != 0) {
		*error = "unknown compression, a newer phxl extension is needed";
	} else if (a->h.index_size == 0 || a->h.index_size > PHXL_MAX_INDEX
			|| a->h.index_packed > (uint64_t) a->sb.st_size - sizeof(a->h)) {
		*error = "truncated archive";
	} else if (!(packed = malloc(a->h.index_packed + 1)) || !(a->index = malloc(a->h.index_size))) {
		*error = "out of memory";
	} else if (!phxl_pread(a->fd, packed, a->h.index_packed, sizeof(a->h))
			|| !phxl_unpack(a->index, a->h.index_size, packed, a->h.index_packed)) {
		*error = "damaged index";
	} else {
		a->blocks = (const phxl_block *) a->index;
		a->files = (const phxl_file *) (a->blocks + a->h.blocks);
		a->names = (const char *) (a->files + a->h.files);
		*error = phxl_check_index(a);
	}
	free(packed);
	if (*error) {
		phxl_free(a);
		return NULL;
	}
	return a;
}

static phxl_archive *phxl_open(const char *path, size_t len, const char **error)
{
	char given[MAXPATHLEN], real[MAXPATHLEN];
	zend_stat_t sb;

	*error = NULL;
	if (len >= MAXPATHLEN) {
		*error = "path is too long";
		return NULL;
	}
	memcpy(given, path, len);
	given[len] = '\0';
	if (PG(open_basedir) && *PG(open_basedir) && php_check_open_basedir_ex(given, 0)) {
		*error = "not allowed by open_basedir";
		return NULL;
	}

	phxl_archive *a = zend_hash_str_find_ptr(&PHXL_G(seen), path, len);
	if (a) {
		return a;
	}
	if (!VCWD_REALPATH(given, real) || VCWD_STAT(real, &sb) != 0 || !S_ISREG(sb.st_mode)) {
		*error = "no such file";
		return NULL;
	}
	a = zend_hash_str_find_ptr(&PHXL_G(archives), real, strlen(real));
	/* a request keeps the version it started with, also when the file is replaced */
	if (!a || (a->request != PHXL_G(request)
			&& (a->sb.st_ino != sb.st_ino || a->sb.st_dev != sb.st_dev || a->sb.st_size != sb.st_size || a->sb.st_mtime != sb.st_mtime))) {
		a = phxl_load(real, error);
		if (!a) {
			return NULL;
		}
		zend_hash_str_update_ptr(&PHXL_G(archives), real, strlen(real), a);
	}
	a->request = PHXL_G(request);
	zend_hash_str_add_ptr(&PHXL_G(seen), path, len, a);
	return a;
}

static zend_string *phxl_block_get(const phxl_archive *a, uint32_t block)
{
	int slot = 0;

	for (int i = 0; i < PHXL_CACHE; i++) {
		if (PHXL_G(cache)[i].data && PHXL_G(cache)[i].archive == a && PHXL_G(cache)[i].block == block) {
			PHXL_G(cache)[i].used = ++PHXL_G(tick);
			return zend_string_copy(PHXL_G(cache)[i].data);
		}
		if (PHXL_G(cache)[i].used < PHXL_G(cache)[slot].used) {
			slot = i;
		}
	}

	const phxl_block *b = &a->blocks[block];
	char *packed = emalloc(b->packed + 1);
	zend_string *data = zend_string_alloc(b->size, 0);
	bool ok = phxl_pread(a->fd, packed, b->packed, sizeof(a->h) + a->h.index_packed + b->offset)
		&& phxl_unpack(ZSTR_VAL(data), b->size, packed, b->packed);
	efree(packed);
	if (!ok) {
		zend_string_efree(data);
		return NULL;
	}
	ZSTR_VAL(data)[b->size] = '\0';
	if (PHXL_G(cache)[slot].data) {
		zend_string_release(PHXL_G(cache)[slot].data);
	}
	PHXL_G(cache)[slot].archive = a;
	PHXL_G(cache)[slot].block = block;
	PHXL_G(cache)[slot].used = ++PHXL_G(tick);
	PHXL_G(cache)[slot].data = data;
	return zend_string_copy(data);
}
/* }}} */

/* {{{ paths */

/* Removes "", "." and ".." parts. Returns the length, or SIZE_MAX if the name is too long. */
static size_t phxl_normalize(char *out, const char *in)
{
	size_t len = 0;

	while (*in) {
		size_t n = strcspn(in, "/");
		if (n == 2 && in[0] == '.' && in[1] == '.') {
			while (len && out[--len] != '/');
		} else if (n && !(n == 1 && in[0] == '.')) {
			if (len + n + 2 > MAXPATHLEN / 2) {
				return SIZE_MAX;
			}
			if (len) {
				out[len++] = '/';
			}
			memcpy(out + len, in, n);
			len += n;
		}
		in += n;
		in += *in == '/';
	}
	out[len] = '\0';
	return len;
}

/* Whether url is a path in a .phxl archive. */
static bool phxl_locate(const char *url, phxl_path *p)
{
	if (strncasecmp(url, PHXL_SCHEME, sizeof(PHXL_SCHEME) - 1) != 0) {
		return false;
	}
	url += sizeof(PHXL_SCHEME) - 1;

	const char *end = url;
	do {
		end = strstr(end, PHXL_EXT);
		if (!end) {
			return false;
		}
		end += sizeof(PHXL_EXT) - 1;
	} while (*end != '/' && *end != '\0');

	p->archive = phxl_open(url, end - url, &p->error);
	p->len = phxl_normalize(p->name, end);
	if (p->len == SIZE_MAX) {
		p->archive = NULL;
		p->error = "path is too long";
	}
	return true;
}

static zend_string *phxl_url(const phxl_archive *a, const char *name, size_t len)
{
	return len
		? zend_strpprintf(0, PHXL_SCHEME "%s/%s", a->path, name)
		: zend_string_concat2(PHXL_SCHEME, sizeof(PHXL_SCHEME) - 1, a->path, a->path_len);
}

/* The first file whose name is not smaller. */
static uint32_t phxl_lower_bound(const phxl_archive *a, const char *name)
{
	uint32_t lo = 0, hi = a->h.files;

	while (lo < hi) {
		uint32_t mid = lo + (hi - lo) / 2;
		if (strcmp(a->names + a->files[mid].name, name) < 0) {
			lo = mid + 1;
		} else {
			hi = mid;
		}
	}
	return lo;
}

static const phxl_file *phxl_find(const phxl_path *p)
{
	uint32_t i = phxl_lower_bound(p->archive, p->name);
	return i < p->archive->h.files && strcmp(p->archive->names + p->archive->files[i].name, p->name) == 0
		? &p->archive->files[i] : NULL;
}

/* Appends a slash to the name of a directory and returns its first file, or UINT32_MAX. */
static uint32_t phxl_find_dir(phxl_path *p)
{
	if (p->len) {
		p->name[p->len++] = '/';
		p->name[p->len] = '\0';
	}
	uint32_t i = phxl_lower_bound(p->archive, p->name);
	return i < p->archive->h.files && strncmp(p->archive->names + p->archive->files[i].name, p->name, p->len) == 0
		? i : UINT32_MAX;
}

static void phxl_fill_stat(const phxl_archive *a, const phxl_file *f, zend_stat_t *sb)
{
	*sb = a->sb; /* owner and times are those of the archive */
	sb->st_mode = f ? S_IFREG | 0444 : S_IFDIR | 0555;
	sb->st_size = f ? f->size : 0;
	sb->st_blocks = 0;
	sb->st_nlink = 1;
}

static bool phxl_stat(phxl_path *p, zend_stat_t *sb)
{
	if (!p->archive) {
		return false;
	}
	const phxl_file *f = p->len ? phxl_find(p) : NULL;
	if (!f && phxl_find_dir(p) == UINT32_MAX) {
		return false;
	}
	phxl_fill_stat(p->archive, f, sb);
	return true;
}
/* }}} */

/* {{{ file streams */
typedef struct {
	const phxl_archive *archive;
	const phxl_file *file;
	zend_string *block; /* unpacked at the first read: OPcache often opens a file only to stat it */
	size_t pos;
} phxl_stream;

static ssize_t phxl_stream_read(php_stream *stream, char *buf, size_t count)
{
	phxl_stream *s = stream->abstract;

	if (!s->block && !(s->block = phxl_block_get(s->archive, s->file->block))) {
		php_error_docref(NULL, E_WARNING, "Cannot read %s from %s: damaged data", s->archive->names + s->file->name, s->archive->path);
		stream->eof = 1;
		return -1;
	}
	count = MIN(count, s->file->size - s->pos);
	memcpy(buf, ZSTR_VAL(s->block) + s->file->offset + s->pos, count);
	s->pos += count;
	stream->eof = s->pos == s->file->size;
	return count;
}

static int phxl_stream_close(php_stream *stream, int close_handle)
{
	phxl_stream *s = stream->abstract;

	if (s->block) {
		zend_string_release(s->block);
	}
	efree(s);
	return 0;
}

static int phxl_stream_seek(php_stream *stream, zend_off_t offset, int whence, zend_off_t *new_offset)
{
	phxl_stream *s = stream->abstract;
	zend_off_t pos = offset + (whence == SEEK_CUR ? (zend_off_t) s->pos : whence == SEEK_END ? (zend_off_t) s->file->size : 0);

	if (pos < 0 || pos > (zend_off_t) s->file->size) {
		*new_offset = -1;
		return -1;
	}
	*new_offset = s->pos = pos;
	stream->eof = 0;
	return 0;
}

static int phxl_stream_stat(php_stream *stream, php_stream_statbuf *ssb)
{
	phxl_stream *s = stream->abstract;

	phxl_fill_stat(s->archive, s->file, &ssb->sb);
	return 0;
}

static const php_stream_ops phxl_stream_ops = {
	NULL, phxl_stream_read, phxl_stream_close, NULL, "phxl", phxl_stream_seek, NULL, phxl_stream_stat, NULL
};
/* }}} */

/* {{{ directory streams */
typedef struct {
	phxl_path path; /* ends with a slash, except for the root */
	uint32_t first;
	uint32_t next;
} phxl_dir;

static ssize_t phxl_dir_read(php_stream *stream, char *buf, size_t count)
{
	phxl_dir *d = stream->abstract;
	const phxl_archive *a = d->path.archive;
	php_stream_dirent *ent = (php_stream_dirent *) buf;

	if (count != sizeof(*ent) || d->next >= a->h.files) {
		return -1;
	}
	const char *name = a->names + a->files[d->next].name;
	if (strncmp(name, d->path.name, d->path.len) != 0) {
		return -1;
	}
	size_t len = strcspn(name + d->path.len, "/");
	bool is_dir = name[d->path.len + len] == '/';
	memcpy(ent->d_name, name + d->path.len, len);
	ent->d_name[len] = '\0';
	ent->d_type = is_dir ? DT_DIR : DT_REG;

	/* files of the same subdirectory follow each other */
	size_t skip = d->path.len + len + 1;
	do {
		d->next++;
	} while (is_dir && d->next < a->h.files && strncmp(a->names + a->files[d->next].name, name, skip) == 0);
	return sizeof(*ent);
}

static int phxl_dir_close(php_stream *stream, int close_handle)
{
	efree(stream->abstract);
	return 0;
}

static int phxl_dir_rewind(php_stream *stream, zend_off_t offset, int whence, zend_off_t *new_offset)
{
	phxl_dir *d = stream->abstract;

	d->next = d->first;
	*new_offset = 0;
	return 0;
}

static const php_stream_ops phxl_dir_ops = {
	NULL, phxl_dir_read, phxl_dir_close, NULL, "phxl dir", phxl_dir_rewind, NULL, NULL, NULL
};
/* }}} */

/* {{{ stream wrapper */
static php_stream *phxl_wrapper_open(php_stream_wrapper *wrapper, const char *url, const char *mode,
		int options, zend_string **opened_path, php_stream_context *context STREAMS_DC)
{
	phxl_path p;

	if (!phxl_locate(url, &p)) {
		if (phar_wrapper) {
			return phar_wrapper->wops->stream_opener((php_stream_wrapper *) phar_wrapper, url, mode, options, opened_path, context STREAMS_REL_CC);
		}
		phxl_log_error(wrapper, context, options, "not a " PHXL_EXT " archive, and the phar extension is not loaded");
		return NULL;
	}
	if (!p.archive) {
		phxl_log_error(wrapper, context, options, "%s", p.error);
		return NULL;
	}
	if (mode[0] != 'r' || strchr(mode, '+')) {
		phxl_log_error(wrapper, context, options, PHXL_EXT " archives are read-only");
		return NULL;
	}
	const phxl_file *f = phxl_find(&p);
	if (!f) {
		phxl_log_error(wrapper, context, options, "no such file in the archive");
		return NULL;
	}
	phxl_stream *s = ecalloc(1, sizeof(*s));
	s->archive = p.archive;
	s->file = f;
	if (opened_path) {
		*opened_path = phxl_url(p.archive, p.name, p.len);
	}
	return php_stream_alloc_rel(&phxl_stream_ops, s, NULL, "rb");
}

static php_stream *phxl_wrapper_opendir(php_stream_wrapper *wrapper, const char *url, const char *mode,
		int options, zend_string **opened_path, php_stream_context *context STREAMS_DC)
{
	phxl_path p;

	if (!phxl_locate(url, &p)) {
		return phar_wrapper
			? phar_wrapper->wops->dir_opener((php_stream_wrapper *) phar_wrapper, url, mode, options, opened_path, context STREAMS_REL_CC)
			: NULL;
	}
	uint32_t first = p.archive ? phxl_find_dir(&p) : UINT32_MAX;
	if (first == UINT32_MAX) {
		phxl_log_error(wrapper, context, options, "%s", p.archive ? "no such directory in the archive" : p.error);
		return NULL;
	}
	phxl_dir *d = emalloc(sizeof(*d));
	d->path = p;
	d->first = d->next = first;
	return php_stream_alloc_rel(&phxl_dir_ops, d, NULL, "rb");
}

static int phxl_wrapper_stat(php_stream_wrapper *wrapper, const char *url, int flags, php_stream_statbuf *ssb, php_stream_context *context)
{
	phxl_path p;

	if (!phxl_locate(url, &p)) {
		return phar_wrapper ? phar_wrapper->wops->url_stat((php_stream_wrapper *) phar_wrapper, url, flags, ssb, context) : -1;
	}
	return phxl_stat(&p, &ssb->sb) ? 0 : -1;
}

static php_stream_wrapper_ops phxl_wrapper_ops = { .label = "phxl" }; /* completed in MINIT */

static const php_stream_wrapper phxl_wrapper = { &phxl_wrapper_ops, NULL, 0 };
/* }}} */

/* {{{ realpath() and glob(), which PHP does not support for stream wrappers */
static zend_string *phxl_realpath_url(const char *url)
{
	phxl_path p;
	zend_stat_t sb;

	if (!phxl_locate(url, &p)) {
		return NULL;
	}
	size_t len = p.len;
	if (!phxl_stat(&p, &sb)) {
		return NULL;
	}
	p.name[len] = '\0'; /* phxl_stat() adds a slash to directories */
	return phxl_url(p.archive, p.name, len);
}

static ZEND_NAMED_FUNCTION(phxl_realpath)
{
	if (ZEND_NUM_ARGS() == 1 && Z_TYPE_P(ZEND_CALL_ARG(execute_data, 1)) == IS_STRING) {
		zend_string *path = Z_STR_P(ZEND_CALL_ARG(execute_data, 1));
		zend_string *real = zend_str_has_nul_byte(path) ? NULL : phxl_realpath_url(ZSTR_VAL(path));
		if (real) {
			RETURN_STR(real);
		}
	}
	orig_realpath(INTERNAL_FUNCTION_PARAM_PASSTHRU);
}

static ZEND_NAMED_FUNCTION(phxl_get_real_path)
{
	zval path;

	zend_call_known_instance_method_with_0_params(get_pathname, Z_OBJ_P(ZEND_THIS), &path);
	zend_string *real = Z_TYPE(path) == IS_STRING ? phxl_realpath_url(Z_STRVAL(path)) : NULL;
	zval_ptr_dtor(&path);
	if (real) {
		RETURN_STR(real);
	}
	if (!EG(exception)) {
		orig_get_real_path(INTERNAL_FUNCTION_PARAM_PASSTHRU);
	}
}

#ifdef PHP_GLOB_ALTDIRFUNC
typedef struct {
	php_stream *stream;
	union {
		struct dirent entry;
		char buf[offsetof(struct dirent, d_name) + MAXPATHLEN]; /* names can be longer than d_name */
	} u;
} phxl_glob_dir;

static void *phxl_glob_opendir(const char *path)
{
	php_stream *stream = php_stream_opendir(path, 0, NULL);
	if (!stream) {
		return NULL;
	}
	phxl_glob_dir *dir = emalloc(sizeof(*dir));
	dir->stream = stream;
	return dir;
}

static struct dirent *phxl_glob_readdir(void *ptr)
{
	phxl_glob_dir *dir = ptr;
	php_stream_dirent ent;

	if (!php_stream_readdir(dir->stream, &ent)) {
		return NULL;
	}
	memcpy(dir->u.buf + offsetof(struct dirent, d_name), ent.d_name, strlen(ent.d_name) + 1);
	return &dir->u.entry;
}

static void phxl_glob_closedir(void *ptr)
{
	phxl_glob_dir *dir = ptr;

	php_stream_closedir(dir->stream);
	efree(dir);
}

static int phxl_glob_stat(const char *path, zend_stat_t *sb)
{
	phxl_path p;
	return phxl_locate(path, &p) && phxl_stat(&p, sb) ? 0 : -1;
}

static ZEND_NAMED_FUNCTION(phxl_glob)
{
	uint32_t argc = ZEND_NUM_ARGS();
	zval *pattern = ZEND_CALL_ARG(execute_data, 1), *flags = ZEND_CALL_ARG(execute_data, 2);
	zend_long f = 0;
	phxl_path p;

	if (argc < 1 || argc > 2 || Z_TYPE_P(pattern) != IS_STRING || (argc == 2 && Z_TYPE_P(flags) != IS_LONG)
	 || (argc == 2 && ((f = Z_LVAL_P(flags)) & ~(zend_long) PHP_GLOB_AVAILABLE_FLAGS))
	 || zend_str_has_nul_byte(Z_STR_P(pattern)) || !phxl_locate(Z_STRVAL_P(pattern), &p) || !p.archive) {
		orig_glob(INTERNAL_FUNCTION_PARAM_PASSTHRU);
		return;
	}

	php_glob_t g = {0};
	g.gl_opendir = phxl_glob_opendir;
	g.gl_readdir = phxl_glob_readdir;
	g.gl_closedir = phxl_glob_closedir;
	g.gl_lstat = phxl_glob_stat;
	g.gl_stat = phxl_glob_stat;
	array_init(return_value);
	if (php_glob(Z_STRVAL_P(pattern), ((int) f & PHP_GLOB_FLAGMASK) | PHP_GLOB_ALTDIRFUNC, NULL, &g) == 0) {
		for (size_t i = 0; i < (size_t) g.gl_pathc; i++) {
			zend_stat_t sb;
			if (!(f & PHP_GLOB_ONLYDIR) || (phxl_glob_stat(g.gl_pathv[i], &sb) == 0 && S_ISDIR(sb.st_mode))) {
				add_next_index_string(return_value, g.gl_pathv[i]);
			}
		}
	}
	php_globfree(&g);
}
#endif
/* }}} */

/* {{{ functions that need a real path: working directories, and C libraries that open files themselves */

/* An archive cannot be a working directory, but front controllers change to the application
 * root and frameworks start processes there. The directory of the archive is used instead. */
static zend_string *phxl_working_dir(phxl_path *p)
{
	char dir[MAXPATHLEN];
	zend_stat_t sb;

	if (!phxl_stat(p, &sb) || !S_ISDIR(sb.st_mode)) {
		return NULL;
	}
	memcpy(dir, p->archive->path, p->archive->path_len + 1);
	return zend_string_init(dir, zend_dirname(dir, p->archive->path_len), 0);
}

static bool phxl_extract_file(const phxl_archive *a, const phxl_file *f, const char *target)
{
	char dir[MAXPATHLEN];
	size_t len = strlen(target);
	zend_stat_t sb;

	if (VCWD_STAT(target, &sb) == 0 && sb.st_size == (zend_off_t) f->size) {
		return true;
	}
	if (len >= sizeof(dir)) {
		return false;
	}
	memcpy(dir, target, len + 1);
	zend_dirname(dir, len);
	if (VCWD_STAT(dir, &sb) != 0) {
		php_stream_mkdir(dir, 0700, PHP_STREAM_MKDIR_RECURSIVE, NULL);
	}
	zend_string *block = phxl_block_get(a, f->block);
	if (!block) {
		return false;
	}
	/* other processes may be doing the same */
	zend_string *tmp = zend_strpprintf(0, "%s.%d", target, (int) getpid());
	php_stream *stream = php_stream_open_wrapper(ZSTR_VAL(tmp), "wb", 0, NULL);
	bool ok = false;
	if (stream) {
		ok = php_stream_write(stream, ZSTR_VAL(block) + f->offset, f->size) == (ssize_t) f->size;
		ok = php_stream_close(stream) == 0 && ok && VCWD_RENAME(ZSTR_VAL(tmp), target) == 0;
		if (!ok) {
			VCWD_UNLINK(ZSTR_VAL(tmp));
		}
	}
	zend_string_release(tmp);
	zend_string_release(block);
	return ok;
}

/* Copies a file or a directory to the temporary directory, once per archive, and returns its path. */
static zend_string *phxl_extract(phxl_path *p)
{
	const phxl_archive *a = p->archive;
	const phxl_file *f = phxl_find(p);
	size_t len = p->len;
	uint32_t i = f ? (uint32_t) (f - a->files) : p->len ? phxl_find_dir(p) : UINT32_MAX;
	zend_string *result = NULL;
	zend_stat_t sb;

	if (i == UINT32_MAX) {
		return NULL;
	}
	zend_string *dir = zend_strpprintf(0, "%s/phxl-%d-%llx-%llx-%llx", php_get_temporary_directory(), (int) geteuid(),
		(unsigned long long) a->sb.st_ino, (unsigned long long) a->sb.st_mtime, (unsigned long long) a->sb.st_size);
	/* the name can be guessed: do not use a directory that somebody else has prepared */
	if ((VCWD_MKDIR(ZSTR_VAL(dir), 0700) == 0 || errno == EEXIST)
	 && VCWD_LSTAT(ZSTR_VAL(dir), &sb) == 0 && S_ISDIR(sb.st_mode) && sb.st_uid == geteuid() && !(sb.st_mode & 077)) {
		bool ok;
		do {
			zend_string *target = zend_strpprintf(0, "%s/%s", ZSTR_VAL(dir), a->names + a->files[i].name);
			ok = phxl_extract_file(a, &a->files[i], ZSTR_VAL(target));
			zend_string_release(target);
		} while (ok && !f && ++i < a->h.files && strncmp(a->names + a->files[i].name, p->name, p->len) == 0);
		if (ok) {
			result = zend_strpprintf(0, "%s/%.*s", ZSTR_VAL(dir), (int) len, p->name);
		}
	}
	zend_string_release(dir);
	return result;
}

static struct {
	const char *name;
	uint32_t arg;
	zend_string *(*real_path)(phxl_path *);
	zif_handler orig;
} phxl_native[] = {
	{"chdir", 1, phxl_working_dir, NULL},
	{"proc_open", 4, phxl_working_dir, NULL},
	{"bindtextdomain", 2, phxl_extract, NULL},
	{"imagettftext", 7, phxl_extract, NULL},
	{"imagefttext", 7, phxl_extract, NULL},
	{"imagettfbbox", 3, phxl_extract, NULL},
	{"imageftbbox", 3, phxl_extract, NULL},
};

static ZEND_NAMED_FUNCTION(phxl_native_call)
{
	size_t i = 0;
	while (strcmp(phxl_native[i].name, ZSTR_VAL(EX(func)->common.function_name)) != 0) {
		i++;
	}
	if (ZEND_NUM_ARGS() >= phxl_native[i].arg) {
		zval *path = ZEND_CALL_ARG(execute_data, phxl_native[i].arg);
		phxl_path p;
		if (Z_TYPE_P(path) == IS_STRING && !zend_str_has_nul_byte(Z_STR_P(path)) && phxl_locate(Z_STRVAL_P(path), &p) && p.archive) {
			zend_string *real = phxl_native[i].real_path(&p);
			if (real) {
				zval_ptr_dtor(path);
				ZVAL_STR(path, real);
			}
		}
	}
	phxl_native[i].orig(INTERNAL_FUNCTION_PARAM_PASSTHRU);
}
/* }}} */

/* {{{ include */

/* Lets OPcache find vendor/composer/../x/y.php under its real name without opening it. */
static zend_string *phxl_resolve_path(zend_string *filename)
{
	phxl_path p;

	if (phxl_locate(ZSTR_VAL(filename), &p)) {
		return p.archive && phxl_find(&p) ? phxl_url(p.archive, p.name, p.len) : NULL;
	}
	return orig_resolve_path(filename);
}

/* "php app.phxl", SCRIPT_FILENAME=/srv/app.phxl and include '/srv/app.phxl' run the entry file. */
static zend_op_array *phxl_compile_file(zend_file_handle *file_handle, int type)
{
	zend_string *path = file_handle->filename;

	if (!path || !phxl_has_ext(path, ZEND_STRL(PHXL_EXT)) || strstr(ZSTR_VAL(path), "://")) {
		return orig_compile_file(file_handle, type);
	}

	const char *error;
	phxl_archive *a = phxl_open(ZSTR_VAL(path), ZSTR_LEN(path), &error);
	if (!a) {
		zend_error_noreturn(E_COMPILE_ERROR, "Cannot run %s: %s", ZSTR_VAL(path), error);
	}
	const char *name = a->names + a->files[strcmp(sapi_module.name, "cli") == 0 ? a->h.cli : a->h.web].name;
	zend_string *url = phxl_url(a, name, strlen(name));
	zend_file_handle entry;
	zend_stream_init_filename_ex(&entry, url);
	zend_op_array *op_array = orig_compile_file(&entry, type);
	zend_destroy_file_handle(&entry);
	zend_string_release(url);
	return op_array;
}
/* }}} */

/* {{{ phxl_build() */
typedef struct {
	zend_string *name;
	zend_string *data;
	phxl_file file;
} phxl_input;

static int phxl_input_cmp(const void *a, const void *b)
{
	return strcmp(ZSTR_VAL(((const phxl_input *) a)->name), ZSTR_VAL(((const phxl_input *) b)->name));
}

static bool phxl_pack(ZSTD_CCtx *cctx, smart_str *out, const char *data, size_t size)
{
	size_t bound = ZSTD_compressBound(size);

	smart_str_alloc(out, bound, 0);
	size_t n = ZSTD_compress2(cctx, ZSTR_VAL(out->s) + ZSTR_LEN(out->s), bound, data, size);
	if (ZSTD_isError(n)) {
		zend_throw_error(NULL, "zstd: %s", ZSTD_getErrorName(n));
		return false;
	}
	ZSTR_LEN(out->s) += n;
	return true;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_phxl_build, 0, 4, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, archive, IS_STRING, 0)
	ZEND_ARG_TYPE_INFO(0, files, IS_ARRAY, 0)
	ZEND_ARG_TYPE_INFO(0, web, IS_STRING, 0)
	ZEND_ARG_TYPE_INFO(0, cli, IS_STRING, 0)
ZEND_END_ARG_INFO()

/* phxl_build(string $archive, array $files, string $web, string $cli): int
 * $files is name => contents. Returns the size of the archive. */
static PHP_FUNCTION(phxl_build)
{
	zend_string *path, *web, *cli, *key;
	HashTable *files;
	zval *zv;

	ZEND_PARSE_PARAMETERS_START(4, 4)
		Z_PARAM_PATH_STR(path)
		Z_PARAM_ARRAY_HT(files)
		Z_PARAM_STR(web)
		Z_PARAM_STR(cli)
	ZEND_PARSE_PARAMETERS_END();

	phxl_header h = { .magic = {'P', 'H', 'X', 'L'}, .web = UINT32_MAX, .cli = UINT32_MAX };
	phxl_input *in = safe_emalloc(zend_hash_num_elements(files), sizeof(*in), 1);
	smart_str blocks = {0}, data = {0}, index = {0}, names = {0}, raw = {0};
	char buf[MAXPATHLEN];
	ZSTD_CCtx *cctx = NULL;

	ZEND_HASH_FOREACH_STR_KEY_VAL(files, key, zv) {
		ZVAL_DEREF(zv);
		if (!key || Z_TYPE_P(zv) != IS_STRING || zend_str_has_nul_byte(key) || ZSTR_LEN(key) == 0
		 || phxl_normalize(buf, ZSTR_VAL(key)) != ZSTR_LEN(key) || strcmp(buf, ZSTR_VAL(key)) != 0) {
			zend_argument_value_error(2, "must map relative, normalized file names to contents");
			goto cleanup;
		}
		if (Z_STRLEN_P(zv) > INT32_MAX) {
			zend_argument_value_error(2, "must not contain files over 2 GB");
			goto cleanup;
		}
		in[h.files++] = (phxl_input) { .name = key, .data = Z_STR_P(zv) };
	} ZEND_HASH_FOREACH_END();
	qsort(in, h.files, sizeof(*in), phxl_input_cmp);

	cctx = ZSTD_createCCtx();
	ZSTD_CCtx_setParameter(cctx, ZSTD_c_compressionLevel, ZSTD_maxCLevel());
	ZSTD_CCtx_setParameter(cctx, ZSTD_c_checksumFlag, 1);

	/* PHP files share blocks, which compresses better. OPcache reads them only once.
	 * Other files can be read in every request, so each gets a block of its own. */
	for (int php = 1; php >= 0; php--) {
		bool pending = false;
		for (uint32_t i = 0; i < h.files; i++) {
			bool is_php = phxl_has_ext(in[i].name, ZEND_STRL(".php"));
			if (is_php == php) {
				in[i].file.block = h.blocks;
				in[i].file.offset = raw.s ? ZSTR_LEN(raw.s) : 0;
				in[i].file.size = ZSTR_LEN(in[i].data);
				smart_str_append(&raw, in[i].data);
				pending = true;
			}
			size_t size = raw.s ? ZSTR_LEN(raw.s) : 0;
			if (pending && (!php || size >= PHXL_BLOCK_SIZE || i + 1 == h.files)) {
				pending = false;
				phxl_block b = { .offset = data.s ? ZSTR_LEN(data.s) : 0, .size = size };
				if (!phxl_pack(cctx, &data, size ? ZSTR_VAL(raw.s) : "", size)) {
					goto cleanup;
				}
				b.packed = ZSTR_LEN(data.s) - b.offset;
				smart_str_appendl(&blocks, (char *) &b, sizeof(b));
				h.blocks++;
				if (raw.s) {
					ZSTR_LEN(raw.s) = 0;
				}
			}
		}
	}

	if (blocks.s) {
		smart_str_append(&index, blocks.s);
	}
	for (uint32_t i = 0; i < h.files; i++) {
		in[i].file.name = names.s ? ZSTR_LEN(names.s) : 0;
		smart_str_append(&names, in[i].name);
		smart_str_appendc(&names, '\0');
		smart_str_appendl(&index, (char *) &in[i].file, sizeof(in[i].file));
		if (zend_string_equals(in[i].name, web)) {
			h.web = i;
		}
		if (zend_string_equals(in[i].name, cli)) {
			h.cli = i;
		}
	}
	if (h.web == UINT32_MAX || h.cli == UINT32_MAX) {
		zend_argument_value_error(h.web == UINT32_MAX ? 3 : 4, "must be one of the files");
		goto cleanup;
	}
	smart_str_append(&index, names.s);
	phxl_swap_index(ZSTR_VAL(index.s), h.blocks, h.files);
	h.index_size = ZSTR_LEN(index.s);
	ZSTR_LEN(raw.s ? raw.s : (smart_str_alloc(&raw, 1, 0), raw.s)) = 0;
	if (h.index_size > PHXL_MAX_INDEX || !phxl_pack(cctx, &raw, ZSTR_VAL(index.s), h.index_size)) {
		goto cleanup;
	}
	h.index_packed = ZSTR_LEN(raw.s);
	phxl_header out = h;
	phxl_swap_header(&out);

	/* a new file and a rename, so that running processes never see half an archive */
	zend_string *tmp = zend_strpprintf(0, "%s.%d.tmp", ZSTR_VAL(path), (int) getpid());
	php_stream *stream = php_stream_open_wrapper(ZSTR_VAL(tmp), "wb", REPORT_ERRORS, NULL);
	if (stream) {
		bool ok = php_stream_write(stream, (char *) &out, sizeof(out)) == sizeof(out)
			&& php_stream_write(stream, ZSTR_VAL(raw.s), h.index_packed) == (ssize_t) h.index_packed
			&& php_stream_write(stream, ZSTR_VAL(data.s), ZSTR_LEN(data.s)) == (ssize_t) ZSTR_LEN(data.s);
		ok = php_stream_close(stream) == 0 && ok;
		if (ok && VCWD_RENAME(ZSTR_VAL(tmp), ZSTR_VAL(path)) == 0) {
			RETVAL_LONG(sizeof(h) + h.index_packed + ZSTR_LEN(data.s));
		} else {
			VCWD_UNLINK(ZSTR_VAL(tmp));
			stream = NULL;
		}
	}
	if (!stream && !EG(exception)) {
		zend_throw_error(NULL, "Cannot write %s", ZSTR_VAL(path));
	}
	zend_string_release(tmp);

cleanup:
	ZSTD_freeCCtx(cctx);
	smart_str_free(&blocks);
	smart_str_free(&data);
	smart_str_free(&index);
	smart_str_free(&names);
	smart_str_free(&raw);
	efree(in);
}
/* }}} */

/* {{{ module */
static zif_handler phxl_replace(HashTable *functions, const char *name, zif_handler handler)
{
	zend_function *f = zend_hash_str_find_ptr(functions, name, strlen(name));
	if (!f || f->type != ZEND_INTERNAL_FUNCTION) {
		return NULL;
	}
	zif_handler orig = f->internal_function.handler;
	f->internal_function.handler = handler;
	return orig;
}

static PHP_MINIT_FUNCTION(phxl)
{
	zend_class_entry *ce;

	phar_wrapper = zend_hash_str_find_ptr(php_stream_get_url_stream_wrappers_hash_global(), ZEND_STRL("phar"));
	if (phar_wrapper) {
		phxl_wrapper_ops = *phar_wrapper->wops; /* unlink() and the like stay with ext/phar */
		php_unregister_url_stream_wrapper("phar");
	}
	phxl_wrapper_ops.stream_opener = phxl_wrapper_open;
	phxl_wrapper_ops.url_stat = phxl_wrapper_stat;
	phxl_wrapper_ops.dir_opener = phxl_wrapper_opendir;
	if (php_register_url_stream_wrapper("phar", &phxl_wrapper) != SUCCESS) {
		return FAILURE;
	}

	orig_realpath = phxl_replace(CG(function_table), "realpath", phxl_realpath);
#ifdef PHP_GLOB_ALTDIRFUNC
	orig_glob = phxl_replace(CG(function_table), "glob", phxl_glob);
#endif
	for (size_t i = 0; i < sizeof(phxl_native) / sizeof(phxl_native[0]); i++) {
		phxl_native[i].orig = phxl_replace(CG(function_table), phxl_native[i].name, phxl_native_call);
	}
	get_pathname = zend_hash_str_find_ptr(&spl_ce_SplFileInfo->function_table, ZEND_STRL("getpathname"));
	/* internal subclasses have copies of the method */
	ZEND_HASH_MAP_FOREACH_PTR(CG(class_table), ce) {
		if (instanceof_function(ce, spl_ce_SplFileInfo)) {
			zif_handler orig = phxl_replace(&ce->function_table, "getrealpath", phxl_get_real_path);
			if (orig != phxl_get_real_path) {
				orig_get_real_path = orig;
			}
		}
	} ZEND_HASH_FOREACH_END();

	orig_resolve_path = zend_resolve_path;
	zend_resolve_path = phxl_resolve_path;
	orig_compile_file = zend_compile_file;
	zend_compile_file = phxl_compile_file;
	return SUCCESS;
}

static PHP_MSHUTDOWN_FUNCTION(phxl)
{
	php_unregister_url_stream_wrapper("phar");
	if (zend_resolve_path == phxl_resolve_path) {
		zend_resolve_path = orig_resolve_path;
	}
	if (zend_compile_file == phxl_compile_file) {
		zend_compile_file = orig_compile_file;
	}
	return SUCCESS;
}

static PHP_RINIT_FUNCTION(phxl)
{
#if defined(ZTS) && defined(COMPILE_DL_PHXL)
	ZEND_TSRMLS_CACHE_UPDATE();
#endif
	PHXL_G(request)++;
	zend_hash_clean(&PHXL_G(seen));
	/* anything left here was freed with the memory of the last request */
	memset(PHXL_G(cache), 0, sizeof(PHXL_G(cache)));
	PHXL_G(tick) = 0;
	return SUCCESS;
}

static PHP_RSHUTDOWN_FUNCTION(phxl)
{
	for (int i = 0; i < PHXL_CACHE; i++) {
		if (PHXL_G(cache)[i].data) {
			zend_string_release(PHXL_G(cache)[i].data);
		}
	}
	memset(PHXL_G(cache), 0, sizeof(PHXL_G(cache)));
	return SUCCESS;
}

static PHP_MINFO_FUNCTION(phxl)
{
	php_info_print_table_start();
	php_info_print_table_row(2, "phxl support", "enabled");
	php_info_print_table_row(2, "Archive format versions", "0");
	php_info_print_table_row(2, "zstd version", ZSTD_versionString());
	php_info_print_table_end();
}

static PHP_GINIT_FUNCTION(phxl)
{
#if defined(ZTS) && defined(COMPILE_DL_PHXL)
	ZEND_TSRMLS_CACHE_UPDATE();
#endif
	memset(phxl_globals, 0, sizeof(*phxl_globals));
	zend_hash_init(&phxl_globals->archives, 0, NULL, phxl_free_zv, true);
	zend_hash_init(&phxl_globals->seen, 0, NULL, NULL, true);
}

static PHP_GSHUTDOWN_FUNCTION(phxl)
{
	zend_hash_destroy(&phxl_globals->archives);
	zend_hash_destroy(&phxl_globals->seen);
	ZSTD_freeDCtx(phxl_globals->dctx);
}

static const zend_function_entry phxl_functions[] = {
	PHP_FE(phxl_build, arginfo_phxl_build)
	PHP_FE_END
};

static const zend_module_dep phxl_deps[] = {
	ZEND_MOD_REQUIRED("spl")
	ZEND_MOD_OPTIONAL("phar")
	ZEND_MOD_END
};

zend_module_entry phxl_module_entry = {
	STANDARD_MODULE_HEADER_EX,
	NULL,
	phxl_deps,
	"phxl",
	phxl_functions,
	PHP_MINIT(phxl),
	PHP_MSHUTDOWN(phxl),
	PHP_RINIT(phxl),
	PHP_RSHUTDOWN(phxl),
	PHP_MINFO(phxl),
	PHXL_VERSION,
	PHP_MODULE_GLOBALS(phxl),
	PHP_GINIT(phxl),
	PHP_GSHUTDOWN(phxl),
	NULL,
	STANDARD_MODULE_PROPERTIES_EX
};

#ifdef COMPILE_DL_PHXL
ZEND_GET_MODULE(phxl)
#endif
/* }}} */
