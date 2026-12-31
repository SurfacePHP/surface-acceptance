// Local contract fixture only. Implements a transfer of inert test bytes; no
// device I/O, key material, credential creation or server authentication.
#define _GNU_SOURCE
#include <fido.h>
#include <stdatomic.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>

static char mode[40];
static int ready, allowed, options;
static _Atomic int stopped;
static unsigned char registration[60], assertion[37];
static const unsigned char id[] = "test", other[] = "else", user[] = "user", sig[] = "fixture";

static void mark(const char *file, const char *word) {
    char path[4096];
    snprintf(path, sizeof(path), "%s/%s", getenv("HOME"), file);
    FILE *log = fopen(path, "a");
    if (!log) abort();
    fprintf(log, "%s\n", word);
    fclose(log);
}

#define IS(value) (strcmp(mode, value) == 0)
#define VALID(test) do { if (!(test)) abort(); } while (0)
#define NEW(kind) fido_ ## kind ## _t *fido_ ## kind ## _new(void) { return calloc(1, 1); }
#define RELEASE(kind) void fido_ ## kind ## _free(fido_ ## kind ## _t **v) { free(*v); *v = NULL; }
NEW(cred)
NEW(assert)
RELEASE(cred)
RELEASE(assert)
RELEASE(dev)

void fido_init(int flags) {
    VALID(flags == FIDO_DISABLE_U2F_FALLBACK && !ready);
    char path[4096];
    snprintf(path, sizeof(path), "%s/key-mode", getenv("HOME"));
    FILE *file = fopen(path, "r");
    VALID(file && fscanf(file, "%39s", mode) == 1);
    fclose(file);
    allowed = options = stopped = 0;
    memset(registration, 0, sizeof(registration));
    registration[32] = 0x45;
    memset(registration + 37, 0x96, 16);
    registration[54] = 4;
    memcpy(registration + 55, IS("wrong-id") ? other : id, 4);
    registration[59] = 0xa0;
    assertion[32] = IS("flags") ? 1 : 5;
    mark("devices", "init");
}
fido_dev_info_t *fido_dev_info_new(size_t n) { VALID(n == 2); return calloc(1, 1); }
void fido_dev_info_free(fido_dev_info_t **v, size_t n) {
    VALID(n == 2 && !ready);
    free(*v); *v = NULL;
    mark("devices", "released");
}
int fido_dev_info_manifest(fido_dev_info_t *v, size_t n, size_t *count) {
    VALID(v && n == 2);
    *count = IS("none") ? 0 : IS("two") ? 2 : 1;
    return 0;
}
const fido_dev_info_t *fido_dev_info_ptr(const fido_dev_info_t *v, size_t index) {
    VALID(index == 0);
    return v;
}
fido_dev_t *fido_dev_new_with_info(const fido_dev_info_t *v) { VALID(v); return calloc(1, 1); }
int fido_dev_set_timeout(fido_dev_t *v, int t) { VALID(v && t == 60000); return 0; }
int fido_dev_open_with_info(fido_dev_t *v) { VALID(v); ready = 1; return 0; }
int fido_dev_close(fido_dev_t *v) { VALID(v); ready = 0; return 0; }
bool fido_dev_has_uv(const fido_dev_t *v) { VALID(ready && v); return !IS("nouser"); }
bool fido_dev_is_fido2(const fido_dev_t *v) { VALID(ready && v); return true; }
int fido_dev_cancel(fido_dev_t *v) { VALID(v); stopped = 1; return 0; }

static int client(const unsigned char *s, size_t n, const char *type) {
    VALID(memmem(s, n, type, strlen(type)) && memmem(s, n, "https://login.example.invalid", 29));
    options |= 1;
    return 0;
}
int fido_cred_set_clientdata(fido_cred_t *v, const unsigned char *s, size_t n) {
    VALID(v); return client(s, n, "webauthn.create");
}
int fido_assert_set_clientdata(fido_assert_t *v, const unsigned char *s, size_t n) {
    VALID(v); return client(s, n, "webauthn.get");
}
int fido_cred_set_type(fido_cred_t *v, int type) { VALID(v && type == COSE_ES256); options |= 2; return 0; }
int fido_cred_set_user(fido_cred_t *v, const unsigned char *s, size_t n, const char *name,
                       const char *display, const char *icon) {
    VALID(v && !icon && n == 4 && !memcmp(s, user, 4) && !strcmp(name, "User") && !strcmp(display, "Demo User"));
    options |= 4;
    return 0;
}
int fido_cred_set_rp(fido_cred_t *v, const char *rp, const char *name) {
    VALID(v && !strcmp(rp, "login.example.invalid") && !strcmp(name, "Demo")); options |= 8; return 0;
}
int fido_assert_set_rp(fido_assert_t *v, const char *rp) {
    VALID(v && !strcmp(rp, "login.example.invalid")); options |= 8; return 0;
}
int fido_cred_set_uv(fido_cred_t *v, fido_opt_t opt) { VALID(v && opt == FIDO_OPT_TRUE); options |= 16; return 0; }
int fido_cred_set_rk(fido_cred_t *v, fido_opt_t opt) { VALID(v && opt == FIDO_OPT_TRUE); options |= 32; return 0; }
int fido_assert_set_uv(fido_assert_t *v, fido_opt_t opt) { VALID(v && opt == FIDO_OPT_TRUE); options |= 16; return 0; }
int fido_assert_set_up(fido_assert_t *v, fido_opt_t opt) { VALID(v && opt == FIDO_OPT_TRUE); options |= 32; return 0; }
int fido_assert_allow_cred(fido_assert_t *v, const unsigned char *s, size_t n) {
    VALID(v && n == 4 && !memcmp(s, id, 4)); ++allowed; return 0;
}
int fido_dev_make_cred(fido_dev_t *v, fido_cred_t *c, const char *pin) {
    VALID(v && ready && c && !pin && options == 63);
    mark("devices", "register"); return 0;
}
int fido_dev_get_assert(fido_dev_t *v, fido_assert_t *a, const char *pin) {
    VALID(v && ready && a && !pin && options == 57 && allowed <= 1);
    mark("devices", allowed ? "allow-list" : "discover");
    if (IS("timeout")) return FIDO_ERR_USER_ACTION_TIMEOUT;
    if (IS("cancel")) return FIDO_ERR_KEEPALIVE_CANCEL;
    if (IS("pending")) {
        mark("waiting", "started");
        for (int i = 0; i < 1000 && !stopped; ++i) usleep(10000);
        VALID(stopped);
        mark("closed", "cancelled");
        return FIDO_ERR_KEEPALIVE_CANCEL;
    }
    return 0;
}
size_t fido_assert_count(const fido_assert_t *v) { VALID(v); return IS("multiple") ? 2 : 1; }
const unsigned char *fido_cred_id_ptr(const fido_cred_t *v) { VALID(v); return id; }
size_t fido_cred_id_len(const fido_cred_t *v) { VALID(v); return 4; }
const unsigned char *fido_cred_authdata_raw_ptr(const fido_cred_t *v) { VALID(v); return registration; }
size_t fido_cred_authdata_raw_len(const fido_cred_t *v) { VALID(v); return IS("short") ? 38 : sizeof(registration); }
#define FIELD(field, data, length) \
    const unsigned char *fido_assert_ ## field ## _ptr(const fido_assert_t *v, size_t i) { \
        VALID(v && i == 0); return data; \
    } \
    size_t fido_assert_ ## field ## _len(const fido_assert_t *v, size_t i) { \
        VALID(v && i == 0); return length; \
    }
FIELD(id, IS("wrong") ? other : id, allowed && !IS("wrong") ? 0 : 4)
FIELD(user_id, user, 4)
FIELD(sig, sig, IS("bad-signature") ? 0 : 7)
FIELD(authdata_raw, assertion, sizeof(assertion))
