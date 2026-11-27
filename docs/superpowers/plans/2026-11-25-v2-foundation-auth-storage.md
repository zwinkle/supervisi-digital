# Supervisi Digital v2 — Fondasi, Auth & Storage Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Menghasilkan backend Go v2 yang dapat dijalankan, dengan skema Postgres v2, autentikasi berbasis sesi (password + Google identity-only), undangan bertanda tangan, otorisasi membership, audit log, dan adapter storage S3-compatible berkuota — sebagai fondasi semua epic lain.

**Architecture:** Satu binary Go (chi + pgx/sqlc) melayani `/api/*`; Postgres menyimpan data, sesi, dan (nanti) job; objek biner keluar dari proses aplikasi melalui presigned URL. Konfigurasi lewat env, migrasi tertanam di binary (goose), tipe frontend di-generate dari OpenAPI 3.1.

**Tech Stack:** Go 1.24+, chi v5, pgx v5, sqlc, goose, argon2id (`x/crypto`), minio-go v7 (S3-compatible), Prometheus client, OpenAPI 3.1.

**Spec:** `docs/prd/2026-11-25-prd-supervisi-digital-v2.md`

## Global Constraints

- Monorepo baru: `~/code/supervisi-digital-v2` dengan `api/`, `web/`, `deploy/`, `docs/`. Repo Laravel lama tidak diubah selain dokumen PRD/plan ini.
- Go module path: `supervisi/api`. Router: `github.com/go-chi/chi/v5`. DB: `github.com/jackc/pgx/v5`.
- Postgres 16; semua timestamp `timestamptz` UTC.
- Berkas dokumen: maks **3** berkas per kategori (`rpp`, `asesmen`, `administrasi`), maks **5 MB**/berkas, maks **15 MB**/jadwal; tipe diizinkan `application/pdf`, `application/vnd.openxmlformats-officedocument.wordprocessingml.document`, `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`, `image/jpeg`, `image/png`.
- Video **tidak** diunggah; hanya URL dengan host `youtube.com`, `youtu.be`, `drive.google.com`.
- Presigned GET/PUT TTL ≤ **5 menit**.
- Sesi: idle timeout **120 menit**, cookie `sd_session` `HttpOnly; Secure; SameSite=Lax`.
- Rate limit: login **5**/menit/IP, undangan **10**/menit, presign **30**/menit/user.
- Retensi: `RETENTION_FILE_DAYS=730`, trash **30** hari, berkas yatim **7** hari (job-nya di epic E7, bukan plan ini).
- Kuota default per sekolah: **2 GB**.
- Tidak ada kolom `google_access_token`, `google_refresh_token`, `google_token_expires_at`, dan tidak ada scope Drive.
- Image backend ≤ 40 MB, RSS idle ≤ 60 MB, start ≤ 2 s.
- Semua error API berformat `{"error":{"code":"...","message":"..."}}`; tanpa stack trace.
- Rahasia hanya dari env; tidak ada nilai rahasia di repo/fixture.

## Review Focus

1. **Undangan untuk email yang sudah terdaftar** — harus menambah membership, bukan membuat akun kedua dan bukan menimpa password.
2. **Presigned PUT dengan isi/ukuran/tipe palsu** (file 5 MB+1, `content-type` tidak sesuai, 0 byte) — harus ditolak dan tidak meninggalkan objek permanen.
3. **Dua unggahan identik paralel di sekolah yang sama** — harus menghasilkan satu `file_blobs` dengan `ref_count` benar dan tanpa objek yatim.
4. **Sesi kedaluwarsa atau token CSRF hilang saat submit** — harus 401/419 dengan pesan yang bisa ditindaklanjuti, bukan 500 dan bukan data hilang.
5. **Nama entitas non-ASCII, spasi ganda, emoji** — tidak boleh merusak storage key, header HTTP, CSV export, atau JSON.

---

### Task 1: Skeleton monorepo + CI

**Files:**
- Create: `api/go.mod`, `api/cmd/server/main.go`, `api/internal/buildinfo/buildinfo.go`, `.github/workflows/ci.yml`, `Makefile`, `.gitignore`, `README.md`
- Test: `api/internal/buildinfo/buildinfo_test.go`

**Interfaces:**
- Consumes: —
- Produces: `buildinfo.Info() string` (format `v0.1.0+<shortsha>`); target `make test`, `make lint`, `make build`.

- [ ] **Step 1: Write the failing test**

```go
func TestInfoIncludesVersion(t *testing.T) {
	got := buildinfo.Info()
	if !strings.HasPrefix(got, "v0.1.0+") { t.Fatalf("got %q", got) }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd api && go test ./internal/buildinfo/ -run TestInfoIncludesVersion -v`
Expected: FAIL — `package supervisi/api/internal/buildinfo is not in std` / undefined `Info`.

- [ ] **Step 3: Implement skeleton**

Buat `go.mod` (`module supervisi/api`, `go 1.24`), `buildinfo.Info()` membaca `-ldflags "-X ...version"` dengan fallback `v0.1.0+dev`, `cmd/server/main.go` yang hanya mencetak info lalu keluar, `Makefile` target `test/lint/build`, dan `ci.yml` menjalankan `go vet ./...`, `go test ./...`, serta `npm ci && npm run build` di `web/` (di-skip bila `web/package.json` belum ada).

- [ ] **Step 4: Run test to verify it passes**

Run: `cd api && go test ./... -v`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add api Makefile .github .gitignore README.md
git commit -m "chore: skeleton monorepo + CI"
```

---

### Task 2: Konfigurasi env + server HTTP + health & metrics

**Files:**
- Create: `api/internal/config/config.go`, `api/internal/httpapi/router.go`, `api/internal/httpapi/middleware/requestid.go`, `api/internal/httpapi/middleware/errors.go`, `api/internal/httpapi/health.go`, `api/internal/httpapi/metrics.go`, `api/cmd/server/main.go` (modify)
- Test: `api/internal/config/config_test.go`, `api/internal/httpapi/health_test.go`

**Interfaces:**
- Consumes: `buildinfo.Info() string`
- Produces: `config.Load() (Config, error)` dengan field `Config{Addr string, DatabaseURL string, CSRFKey []byte, SessionKey []byte, InviteHMACKey []byte, GoogleClientID, GoogleClientSecret, GoogleRedirectURL string, S3Endpoint, S3Region, S3Bucket, S3AccessKey, S3SecretKey string, S3UseSSL bool, StorageQuotaBytes int64}`; `httpapi.New(cfg config.Config) (http.Handler, error)`; error envelope via `middleware.WriteError(w, status int, code, message string)`.

- [ ] **Step 1: Write the failing tests**

```go
func TestLoadRejectsMissingDatabaseURL(t *testing.T) {
	t.Setenv("DATABASE_URL", "")
	_, err := config.Load()
	if err == nil || !strings.Contains(err.Error(), "DATABASE_URL") { t.Fatalf("err=%v", err) }
}

func TestHealthzReturnsOK(t *testing.T) {
	h, _ := httpapi.New(testConfig())
	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, httptest.NewRequest("GET", "/healthz", nil))
	if rec.Code != 200 || !strings.Contains(rec.Body.String(), `"status":"ok"`) { t.Fatalf("%d %s", rec.Code, rec.Body) }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `cd api && go test ./internal/config ./internal/httpapi -v`
Expected: FAIL — undefined `config.Load`, `httpapi.New`.

- [ ] **Step 3: Implement**

`config.Load()` memvalidasi env wajib (`DATABASE_URL`, `CSRF_KEY`, `SESSION_KEY`, `INVITE_HMAC_KEY` minimal 32 byte, `S3_*`, `GOOGLE_*`) dan mengembalikan error yang menyebut nama variabel; default `ADDR=:8080`, `STORAGE_QUOTA_BYTES=2147483648`. Router chi: middleware `RequestID`, `Recoverer` → envelope 500, `Logger` (log JSON: method, path, status, durasi, request_id), route `GET /healthz` (`{"status":"ok","version":...}`), `GET /readyz` (cek `db.Ping` dengan timeout 2 s → 503 bila gagal), `GET /metrics` (Prometheus registry, `http_request_duration_seconds` histogram).

- [ ] **Step 4: Verify**

Run: `cd api && go test ./internal/... && go vet ./...`
Expected: PASS. Manual: `ADDR=:8099 DATABASE_URL=... go run ./cmd/server` lalu `curl -s localhost:8099/healthz`.

- [ ] **Step 5: Commit**

```bash
git commit -am "feat(api): config, router, health and metrics endpoints"
```

---

### Task 3: Pool Postgres, migrasi tertanam, skema v2

**Files:**
- Create: `api/internal/db/db.go`, `api/internal/migrations/migrations.go` (goose `embed`), `api/internal/migrations/sql/0001_init.sql`, `api/db/schema.sql`, `api/sqlc.yaml`, `api/internal/db/queries/*.sql`, `api/internal/dbtest/dbtest.go`
- Test: `api/internal/migrations/migrations_test.go`

**Interfaces:**
- Consumes: `config.Config.DatabaseURL`
- Produces: `db.Open(ctx context.Context, url string) (*pgxpool.Pool, error)`; `migrations.Up(ctx, pool) error`; `migrations.Version(ctx, pool) (int64, error)`; `dbtest.NewPool(t *testing.T) *pgxpool.Pool` (schema terisolasi `test_<random>` + `migrations.Up`, auto-drop saat cleanup).

- [ ] **Step 1: Write the failing test**

```go
func TestMigrationsCreateCoreTables(t *testing.T) {
	pool := dbtest.NewPool(t)
	for _, table := range []string{"users","schools","memberships","sessions","invitations","audit_logs","file_blobs","storage_quotas"} {
		var exists bool
		_ = pool.QueryRow(ctx, "select exists(select 1 from information_schema.tables where table_schema=current_schema() and table_name=$1)", table).Scan(&exists)
		if !exists { t.Fatalf("missing table %s", table) }
	}
	v, _ := migrations.Version(ctx, pool)
	if v != 1 { t.Fatalf("version=%d want 1", v) }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `cd api && TEST_DATABASE_URL=postgres://... go test ./internal/migrations -run TestMigrationsCreateCoreTables -v`
Expected: FAIL — tabel belum ada.

- [ ] **Step 3: Implement skema `0001_init.sql`**

Kolom wajib (ringkas): `users(id bigserial pk, uuid uuid unique not null, name, email citext unique, password_hash text null, nip, teacher_type, subject, class_name, avatar, google_id text null, google_email text null, is_admin bool default false, is_active bool default true, email_verified_at, created_at, updated_at)`; `schools(id, uuid unique, name, address, created_at, updated_at)`; `memberships(user_id fk, school_id fk, role text check in ('teacher','supervisor'), unique(user_id,school_id,role))`; `sessions(id text pk, user_id fk, csrf_token text, data jsonb, expires_at, last_seen_at)`; `invitations(id, uuid unique, email citext, role text check in ('admin','supervisor','teacher'), school_ids jsonb, teacher_type, subject, class_name, name, token_hash text unique, invited_by fk null, expires_at, used_at, revoked_at, created_at)`; `audit_logs(id, actor_user_id null, action text, entity text, entity_id text, diff jsonb, ip inet, created_at)`; `file_blobs(id, uuid unique, school_id fk, sha256 bytea, size_bytes bigint, content_type text, storage_key text unique, ref_count int default 0, retention_state text default 'active', created_at, deleted_at, unique(school_id, sha256))`; `storage_quotas(school_id pk fk, bytes_limit bigint, bytes_used bigint default 0)`. Tambahkan extension `citext`, index `memberships(school_id, role)`, `sessions(expires_at)`, `audit_logs(entity, entity_id, created_at)`. Hasilkan `api/db/schema.sql` dengan `pg_dump --schema-only` untuk sqlc.

- [ ] **Step 4: Verify**

Run: `cd api && TEST_DATABASE_URL=... go test ./internal/migrations -v && sqlc generate && go build ./...`
Expected: PASS; `internal/db/sqlc` terbentuk.

- [ ] **Step 5: Commit**

```bash
git add api/internal/db api/internal/migrations api/internal/dbtest api/db api/sqlc.yaml
git commit -m "feat(db): pool, embedded migrations, v2 schema and sqlc setup"
```

---

### Task 4: Login password + sesi + CSRF + rate limit

**Files:**
- Create: `api/internal/auth/password.go`, `api/internal/auth/session.go`, `api/internal/auth/service.go`, `api/internal/auth/handler.go`, `api/internal/httpapi/middleware/auth.go`, `api/internal/httpapi/middleware/csrf.go`, `api/internal/httpapi/middleware/ratelimit.go`, `api/internal/db/queries/sessions.sql`, `api/internal/db/queries/users_auth.sql`
- Modify: `api/internal/httpapi/router.go`
- Test: `api/internal/auth/service_test.go`, `api/internal/httpapi/auth_flow_test.go`

**Interfaces:**
- Consumes: `db.Open`, `migrations.Up`, `config.Config`
- Produces:
  - `auth.HashPassword(plain string) (string, error)`, `auth.VerifyPassword(hash, plain string) bool`
  - `auth.Service` dengan `Login(ctx, email, password string, ip net.Addr) (Session, error)`, `Logout(ctx, sessionID string) error`, `Authenticate(ctx, sessionID string) (Principal, error)`
  - `Session{ID string, UserID int64, CSRF string, ExpiresAt time.Time}`, `Principal{UserID int64, UUID string, Email string, IsAdmin bool, Memberships []Membership}` dengan `Membership{SchoolID int64, Role string}`
  - Sentinel error: `auth.ErrInvalidCredentials`, `auth.ErrInactive`, `auth.ErrSessionExpired`
  - Middleware: `middleware.RequireSession(svc *auth.Service)`, `middleware.CSRF(csrfKey []byte)`, `middleware.RateLimit(limit int, window time.Duration, keyFn func(*http.Request) string)`
  - Route: `POST /api/auth/login`, `POST /api/auth/logout`, `GET /api/me`

- [ ] **Step 1: Write the failing tests**

```go
func TestLoginRejectsWrongPassword(t *testing.T) {
	svc := newTestAuthService(t) // user aktif, password "Rahasia#123"
	_, err := svc.Login(ctx, "guru@example.test", "salah", remoteIP("10.0.0.1"))
	if !errors.Is(err, auth.ErrInvalidCredentials) { t.Fatalf("err=%v", err) }
}

func TestLoginInactiveUserForbidden(t *testing.T) {
	// is_active=false
	_, err := svc.Login(ctx, "nonaktif@example.test", "Rahasia#123", remoteIP("10.0.0.1"))
	if !errors.Is(err, auth.ErrInactive) { t.Fatalf("err=%v", err) }
}

func TestExpiredSessionReturns401Envelope(t *testing.T) {
	// sesi expires_at = now-1m
	rec := doGET(h, "/api/me", sessionCookie("expired"))
	if rec.Code != 401 || !strings.Contains(rec.Body.String(), `"code":"session_expired"`) { t.Fatalf("%d %s", rec.Code, rec.Body) }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `cd api && TEST_DATABASE_URL=... go test ./internal/auth ./internal/httpapi -v`
Expected: FAIL — undefined `auth.Service`.

- [ ] **Step 3: Implement**

argon2id (`time=1, memory=64*1024, threads=4, keyLen=32, saltLen=16`, format `$argon2id$v=19$m=65536,t=1,p=4$<salt>$<hash>`). Login: `crypto/subtle` compare, selalu jalankan hash dummy untuk email tak dikenal (anti user-enumeration), tolak `is_active=false`, buat sesi 32 byte acak + CSRF 32 byte acak, simpan hash sesi apa adanya sebagai `sessions.id`, set cookie `sd_session` (Max-Age 7200 s), update `last_seen_at` pada setiap request dan tolak sesi `expires_at < now()`. `Authenticate` ikut memuat `users.is_active` dan menolak (401 `session_revoked`) bila akun nonaktif, sehingga penonaktifan berlaku pada request berikutnya (≤ 60 s). CSRF: cookie `sd_csrf` non-HttpOnly + header `X-CSRF-Token` harus sama untuk metode non-GET; bila beda → 419 `{"code":"csrf_failed"}`. Rate limit: token bucket in-memory per kunci (IP untuk login, user untuk presign); 429 dengan `Retry-After`.

- [ ] **Step 4: Verify**

Run: `cd api && TEST_DATABASE_URL=... go test ./internal/... -v`
Expected: PASS, termasuk 429 pada percobaan ke-6 dan 419 tanpa header CSRF.

- [ ] **Step 5: Commit**

```bash
git commit -am "feat(auth): password login, server-side sessions, csrf and rate limits"
```

---

### Task 5: Google OAuth identity-only + `/api/me`

**Files:**
- Create: `api/internal/auth/google.go`, `api/internal/db/queries/users_google.sql`
- Modify: `api/internal/httpapi/router.go`, `api/internal/auth/handler.go`
- Test: `api/internal/auth/google_test.go`

**Interfaces:**
- Consumes: `auth.Service.Login` (Task 4), `config.Config.Google*`
- Produces: `auth.GoogleExchanger` interface `{ Exchange(ctx context.Context, code string) (GoogleIdentity, error) }` dengan `GoogleIdentity{Subject, Email string, EmailVerified bool}`; `auth.Service.LoginWithGoogle(ctx, id GoogleIdentity) (Session, error)`; `auth.Service.UpdateProfile(ctx, actor Principal, in ProfileInput) (Principal, error)` dengan `ProfileInput{Name, NIP, TeacherType, Subject, ClassName *string}`; route `GET /api/auth/google/start`, `GET /api/auth/google/callback`, `PATCH /api/me`.

- [ ] **Step 1: Write the failing test**

```go
type fakeGoogle struct{ id auth.GoogleIdentity; err error }
func (f fakeGoogle) Exchange(context.Context, string) (auth.GoogleIdentity, error) { return f.id, f.err }

func TestUpdateProfileRejectsEmailChange(t *testing.T) {
	// ProfileInput tidak memiliki field Email; body {"email":"x@y"} diabaikan
	p, err := svc.UpdateProfile(ctx, actor, auth.ProfileInput{Name: ptr("Nama Baru")})
	if err != nil || p.Email != actor.Email { t.Fatalf("p=%+v err=%v", p, err) }
}

func TestGoogleLoginUnknownEmailRejected(t *testing.T) {
	_, err := svc.LoginWithGoogle(ctx, auth.GoogleIdentity{Subject: "123", Email: "baru@example.test", EmailVerified: true})
	if !errors.Is(err, auth.ErrNoAccount) { t.Fatalf("err=%v", err) }
}

func TestGoogleLoginStoresIdentityWithoutTokens(t *testing.T) {
	s, err := svc.LoginWithGoogle(ctx, auth.GoogleIdentity{Subject: "g-1", Email: "guru@example.test", EmailVerified: true})
	// assert: users.google_id="g-1"; kolom token tidak ada di skema
	if err != nil || s.ID == "" { t.Fatalf("err=%v", err) }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `cd api && TEST_DATABASE_URL=... go test ./internal/auth -run Google -v`
Expected: FAIL — undefined `LoginWithGoogle`.

- [ ] **Step 3: Implement**

Authorization Code flow dengan `golang.org/x/oauth2` + `google.Endpoint`, scope `openid email profile`, `state` = 32 byte random disimpan di cookie `sd_oauth_state` (HttpOnly, 10 menit) dan diverifikasi; `id_token` diverifikasi memakai `google.golang.org/api/idtoken` dengan audience `GOOGLE_CLIENT_ID`; email tidak terverifikasi atau email tidak terdaftar → 403 `{"code":"no_account"}` (tanpa membuat akun); simpan `google_id`, `google_email`; **tidak** menyimpan token apa pun. `PATCH /api/me` hanya mengubah field pada `ProfileInput` (email tidak dapat diubah pengguna) dan menulis audit log.

- [ ] **Step 4: Verify**

Run: `cd api && TEST_DATABASE_URL=... go test ./internal/auth -v && go vet ./...`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git commit -am "feat(auth): google identity-only login"
```

---

### Task 6: Undangan bertanda tangan

**Files:**
- Create: `api/internal/invitation/service.go`, `api/internal/invitation/token.go`, `api/internal/invitation/handler.go`, `api/internal/db/queries/invitations.sql`, `api/internal/mailer/mailer.go`
- Modify: `api/internal/httpapi/router.go`
- Test: `api/internal/invitation/token_test.go`, `api/internal/invitation/service_test.go`

**Interfaces:**
- Consumes: `auth.HashPassword`, `Principal` (Task 4), `config.Config.InviteHMACKey`
- Produces:
  - `invitation.SignToken(key []byte, id string, expiresAt time.Time) (string, error)`, `invitation.VerifyToken(key []byte, token string, now time.Time) (id string, err error)` (HMAC-SHA256, format base64url(`id|unix`)+`.`+base64url(mac))
  - `invitation.Service.Create(ctx, actor Principal, in CreateInput) (Invitation, error)` dengan `CreateInput{Email, Name, Role string, SchoolIDs []int64, TeacherType, Subject, ClassName string, ExpiresInDays int}`
  - `invitation.Service.Accept(ctx, token, password, name string) (int64, error)` → userID; `Revoke(ctx, actor Principal, id string) error`; `Resend(ctx, actor Principal, id string) (string, error)`
  - Sentinel: `invitation.ErrExpired`, `invitation.ErrUsed`, `invitation.ErrRevoked`, `invitation.ErrInvalidToken`
  - Routes: `POST /api/admin/invitations`, `POST /api/admin/invitations/{id}/revoke`, `POST /api/admin/invitations/{id}/resend`, `GET /api/invites/{token}`, `POST /api/invites/{token}`

- [ ] **Step 1: Write the failing tests**

```go
func TestTokenRejectsTamperedSignature(t *testing.T) {
	tok, _ := invitation.SignToken(key, "inv-1", time.Now().Add(time.Hour))
	if _, err := invitation.VerifyToken(key, tok[:len(tok)-1]+"A", time.Now()); err == nil {
		t.Fatal("tampered token accepted")
	}
}

func TestAcceptExistingEmailAddsMembershipNotDuplicateUser(t *testing.T) {
	// user guru@example.test sudah ada (id=7); undangan role=supervisor school_ids=[3]
	uid, err := svc.Accept(ctx, token, "", "")
	if err != nil || uid != 7 { t.Fatalf("uid=%d err=%v", uid, err) }
	// assert: count(users where email=...) == 1; memberships berisi (7,3,'supervisor'); used_at != null
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `cd api && TEST_DATABASE_URL=... go test ./internal/invitation -v`
Expected: FAIL — undefined `SignToken`.

- [ ] **Step 3: Implement**

Simpan `token_hash = sha256(token)` (bukan token mentah). `Create` memvalidasi: role `teacher` wajib `SchoolIDs` 1 buah + `TeacherType`; role `supervisor` wajib ≥ 1 sekolah; semua sekolah harus ada; `ExpiresInDays` default 7, maks 30; kirim email via `mailer.Mailer` interface `Send(ctx, to, subject, html string) error` dengan template `invite` (token + URL `/invites/{token}`). `Accept`: verifikasi token → cek revoked/used/expired → jika email sudah ada: verifikasi password **hanya bila** user belum punya password (undangan pertama), tambah `memberships` idempoten (`on conflict do nothing`), jangan mengubah `password_hash` yang sudah ada; jika email belum ada: buat user + password (argon2id) + membership dalam satu transaksi; set `used_at=now()`. `Resend` membuat token baru (token lama otomatis invalid karena `token_hash` diganti) dan memperpanjang `expires_at`.

- [ ] **Step 4: Verify**

Run: `cd api && TEST_DATABASE_URL=... go test ./internal/invitation -v`
Expected: PASS, termasuk kasus tamper, expired, used, revoked, dan email duplikat.

- [ ] **Step 5: Commit**

```bash
git commit -am "feat(invitation): signed single-use invitations with membership merge"
```

---

### Task 7: Otorisasi membership + audit log

**Files:**
- Create: `api/internal/authz/authz.go`, `api/internal/audit/audit.go`, `api/internal/db/queries/audit.sql`
- Modify: `api/internal/httpapi/router.go`, `api/internal/auth/handler.go` (`/api/me` memakai `authz`)
- Test: `api/internal/authz/authz_test.go`, `api/internal/audit/audit_test.go`

**Interfaces:**
- Consumes: `auth.Principal`
- Produces:
  - `authz.Can(actor auth.Principal, action Action, res Resource) bool` dengan `Action` (`ActionRead`, `ActionWrite`, `ActionDelete`), `Resource{Type string, SchoolID int64, OwnerUserID int64}`
  - `authz.RequireAdmin(actor auth.Principal) error`, `authz.RequireSupervisorOf(actor auth.Principal, schoolID int64) error`, `authz.RequireTeacherOf(actor auth.Principal, schoolID int64) error` → `authz.ErrForbidden`
  - `audit.Logger` interface `Log(ctx context.Context, e Entry) error`; `Entry{ActorUserID *int64, Action, Entity, EntityID string, Diff map[string]any, IP string}`
  - Route: `GET /api/audit-logs` (admin only, `?entity=&entity_id=&limit=`)

- [ ] **Step 1: Write the failing tests**

```go
func TestTeacherCannotWriteOtherSchoolSchedule(t *testing.T) {
	actor := auth.Principal{UserID: 7, Memberships: []auth.Membership{{SchoolID: 3, Role: "teacher"}}}
	if authz.Can(actor, authz.ActionWrite, authz.Resource{Type: "schedule", SchoolID: 4}) {
		t.Fatal("teacher allowed to write school 4")
	}
	if !authz.Can(actor, authz.ActionRead, authz.Resource{Type: "schedule", SchoolID: 3}) {
		t.Fatal("teacher denied own school")
	}
}

func TestAuditLogRedactsSensitiveFields(t *testing.T) {
	// Diff: {"name":"A","password_hash":"x","google_refresh_token":"y"}
	// assert: baris audit_logs.diff hanya berisi "name"
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `cd api && TEST_DATABASE_URL=... go test ./internal/authz ./internal/audit -v`
Expected: FAIL — undefined `authz.Can`.

- [ ] **Step 3: Implement**

`authz.Can` memetakan peran: admin → semua; supervisor → read/write bila `actor` punya membership `supervisor` pada `res.SchoolID`; teacher → read pada sekolahnya, write hanya bila `res.OwnerUserID == actor.UserID`. `audit.Logger` menulis ke `audit_logs`, dengan **allowlist** field (`name`, `email`, `nip`, `status`, `date`, `title`, `role`) dan membuang kunci yang mengandung `password`, `token`, `secret`, `refresh`.

- [ ] **Step 4: Verify**

Run: `cd api && TEST_DATABASE_URL=... go test ./internal/authz ./internal/audit -v`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git commit -am "feat(authz): membership authorization and redacted audit log"
```

---

### Task 8: Adapter storage S3-compatible + presign + kuota + dedupe

**Files:**
- Create: `api/internal/storage/storage.go`, `api/internal/storage/s3.go`, `api/internal/storage/service.go`, `api/internal/storage/handler.go`, `api/internal/db/queries/files.sql`, `api/internal/db/queries/quotas.sql`
- Modify: `api/internal/httpapi/router.go`
- Test: `api/internal/storage/service_test.go` (fake store), `api/internal/storage/s3_integration_test.go` (build tag `integration`)

**Interfaces:**
- Consumes: `auth.Principal`, `authz`, `config.Config.S3*`, `config.Config.StorageQuotaBytes`
- Produces:
  - `storage.ObjectStore` interface: `PresignPut(ctx context.Context, key, contentType string, maxBytes int64, ttl time.Duration) (url string, headers map[string]string, err error)`; `PresignGet(ctx context.Context, key string, ttl time.Duration) (string, error)`; `Head(ctx context.Context, key string) (ObjectInfo, error)`; `Delete(ctx context.Context, key string) error`; `ObjectInfo{SizeBytes int64, ContentType string, ChecksumSHA256 []byte}`
  - `storage.Service` dengan `BeginUpload(ctx, actor auth.Principal, in BeginUploadInput) (UploadIntent, error)`, `CompleteUpload(ctx, actor auth.Principal, blobUUID string, declaredSize int64) (Blob, error)`
  - `BeginUploadInput{SchoolID int64, ScheduleID int64, Category string, Filename string, ContentType string, SizeBytes int64, SHA256Hex string}`
  - `UploadIntent{BlobUUID, Key string, URL string, Headers map[string]string, ExpiresAt time.Time}`
  - `Blob{UUID string, Key string, SizeBytes int64, ContentType string, SHA256Hex string, RefCount int}`
  - Errors: `storage.ErrQuotaExceeded`, `storage.ErrInvalidType`, `storage.ErrTooLarge`, `storage.ErrChecksumMismatch`
  - Routes: `POST /api/files/upload-intents`, `POST /api/files/{uuid}/complete`, `GET /api/files/{uuid}/download`

- [ ] **Step 1: Write the failing tests**

```go
func TestBeginUploadRejectsOversize(t *testing.T) {
	_, err := svc.BeginUpload(ctx, teacher, storage.BeginUploadInput{SchoolID: 3, ScheduleID: 11, Category: "rpp", Filename: "rpp.pdf", ContentType: "application/pdf", SizeBytes: 5*1024*1024 + 1, SHA256Hex: hexOf("a")})
	if !errors.Is(err, storage.ErrTooLarge) { t.Fatalf("err=%v", err) }
}

func TestBeginUploadRejectsDisallowedType(t *testing.T) {
	// ContentType: "application/zip" → storage.ErrInvalidType
}

func TestCompleteUploadDeduplicatesWithinSchool(t *testing.T) {
	// dua intent dengan SHA256Hex sama, sekolah sama
	// assert: satu baris file_blobs; ref_count == 2; store.Delete dipanggil pada key kedua
}

func TestBeginUploadRejectsOverQuota(t *testing.T) {
	// quota 2GB, bytes_used = 2GB-1MB, SizeBytes = 5MB → storage.ErrQuotaExceeded
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `cd api && go test ./internal/storage -v`
Expected: FAIL — undefined `storage.Service`.

- [ ] **Step 3: Implement**

Key: `s3://<bucket>/schools/<school_id>/blobs/<sha256>/<sanitized-filename>` (nama difilter ke `[A-Za-z0-9._-]`, maks 80 char, non-ASCII → `file`), sehingga key tidak bergantung nama asli. `BeginUpload` memvalidasi ContentType (allowlist Global Constraints), SizeBytes ∈ (0, 5 MB], `Category ∈ {rpp,asesmen,administrasi}`, `SHA256Hex` 64 hex, kuota (`bytes_used + size ≤ bytes_limit`), dan menjalankan `insert ... on conflict (school_id, sha256) do nothing`; presign PUT menyertakan header `x-amz-checksum-sha256` (base64 dari hex) dan `Content-Type` sehingga storage menolak isi berbeda. `CompleteUpload`: `Head` objek → bandingkan `SizeBytes` dan `ChecksumSHA256`; bila blob sudah ada (kasus dedupe) → `Delete` objek baru, `ref_count = ref_count + 1`, `bytes_used` tidak bertambah; bila belum → set `ref_count = 1`, `bytes_used += size`. Bila verifikasi gagal → `Delete` objek + `ErrChecksumMismatch`, tanpa baris aktif. `Download` → `PresignGet` TTL 5 menit, hanya untuk anggota sekolah terkait atau admin.

- [ ] **Step 4: Verify**

Run: `cd api && go test ./internal/storage -v`
Expected: PASS. Opsional integrasi: `docker compose -f deploy/compose.test.yml up -d rustfs && go test -tags integration ./internal/storage -v`.

- [ ] **Step 5: Commit**

```bash
git commit -am "feat(storage): presigned s3 uploads with quota and sha256 dedupe"
```

---

### Task 9: Kontrak OpenAPI 3.1 + tipe TypeScript + contract test

**Files:**
- Create: `api/openapi/openapi.yaml`, `api/internal/httptest/contract_test.go`, `web/package.json`, `web/tsconfig.json`, `web/src/lib/types.gen.ts` (generated), `scripts/gen-types.sh`
- Modify: `Makefile`, `.github/workflows/ci.yml`
- Test: `api/internal/httptest/contract_test.go`

**Interfaces:**
- Consumes: semua route Task 2, 4, 5, 6, 7, 8
- Produces: `npm run gen:types` → `web/src/lib/types.gen.ts`; contract test memverifikasi setiap route di `openapi.yaml` benar-benar terdaftar di chi dan sebaliknya.

- [ ] **Step 1: Write the failing test**

```go
func TestEveryChiRouteDocumentedInOpenAPI(t *testing.T) {
	spec := loadSpec(t, "../openapi/openapi.yaml")   // 4 paths minimum pada fase ini
	routes := chiRoutes(t)                            // dari httpapi.New(testConfig())
	for path, methods := range routes {
		for m := range methods {
			if !spec.Has(m, normalize(path)) { t.Errorf("undocumented route %s %s", m, path) }
		}
	}
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `cd api && go test ./internal/httptest -run TestEveryChiRoute -v`
Expected: FAIL — `openapi.yaml` belum ada / route tidak terdokumentasi.

- [ ] **Step 3: Implement**

Tulis `openapi.yaml` (openapi 3.1.0): `info.version: 0.1.0`, `components.schemas` untuk `Error`, `Session`, `Principal`, `Invitation`, `UploadIntent`, `Blob`; `securitySchemes.cookieAuth` (apiKey in cookie `sd_session`). Tambahkan `web/package.json` dengan script `gen:types: openapi-typescript ../api/openapi/openapi.yaml -o src/lib/types.gen.ts` dan `typecheck: tsc --noEmit` (TypeScript 7). `scripts/gen-types.sh` menjalankan kedua langkah.

- [ ] **Step 4: Verify**

Run: `cd api && go test ./internal/httptest -v && cd ../web && npm ci && npm run gen:types && npm run typecheck`
Expected: PASS; `types.gen.ts` memuat `Principal` dan `Blob`.

- [ ] **Step 5: Commit**

```bash
git add api/openapi api/internal/httptest web scripts Makefile .github
git commit -m "feat(contract): openapi spec, generated ts types and contract test"
```

---

### Task 10: Artefak deploy + smoke test

**Files:**
- Create: `deploy/Dockerfile`, `deploy/compose.yml`, `deploy/compose.test.yml`, `deploy/nginx/supervisi.conf`, `.dockerignore`, `docs/runbooks/deploy-v2.md`
- Modify: `Makefile`
- Test: `scripts/smoke.sh`

**Interfaces:**
- Consumes: binary dari Task 1–8, `openapi.yaml`
- Produces: `make image` (build image production), `make smoke` (jalankan compose + curl health/ready/metrics).

- [ ] **Step 1: Write the failing check**

`scripts/smoke.sh` berisi: `curl -fsS localhost:8080/healthz | grep -q '"status":"ok"'`, `curl -fsS localhost:8080/readyz`, `curl -fsS localhost:8080/metrics | grep -q http_request_duration_seconds`; exit non-zero bila gagal.

- [ ] **Step 2: Run to verify it fails**

Run: `make smoke`
Expected: FAIL — image/compose belum ada.

- [ ] **Step 3: Implement**

Dockerfile multi-stage: `golang:1.24-alpine` → `CGO_ENABLED=0 go build -trimpath -ldflags="-s -w -X main.version=$(VERSION)"`; runtime `gcr.io/distroless/static-debian12:nonroot` (atau `scratch` + CA certs), `USER nonroot`, `EXPOSE 8080`, `ENTRYPOINT ["/api"]`; jalankan migrasi lewat subcommand `api migrate` (atau job terpisah di compose). `compose.yml`: service `api` (env_file, `ports: 127.0.0.1:8080:8080`, `healthcheck` ke `/healthz`), `postgres:16-alpine`, `rustfs` (profil `storage-local`). `compose.test.yml` hanya `postgres` + `rustfs` untuk test.

- [ ] **Step 4: Verify**

Run: `make image && docker image inspect supervisi/api:v2 --format '{{.Size}}'` (harus ≤ 41943040) lalu `make smoke`
Expected: smoke lulus; ukuran image ≤ 40 MB.

- [ ] **Step 5: Commit**

```bash
git add deploy scripts docs/runbooks Makefile .dockerignore
git commit -m "build(deploy): distroless image, compose stack and smoke test"
```

---

## Execution Handoff

Plan ini sengaja berhenti pada fondasi yang dapat diuji tanpa UI. Epic E2–E9 mendapat plan sendiri dengan pola yang sama (lihat `2026-11-25-epic-breakdown-v2.md`); E8 (UI) wajib memuat langkah memakai skill `frontend-design` sebelum menulis komponen.
