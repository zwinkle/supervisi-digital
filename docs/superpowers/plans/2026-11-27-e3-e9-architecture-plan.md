# Plan E3–E9 — Supervisi Digital v2

**Status:** Draft untuk review
**Tanggal:** 2026-11-27
**Basis:** PRD `2026-11-25-prd-supervisi-digital-v2.md`, breakdown `2026-11-25-epic-breakdown-v2.md`, kode aktual di `~/code/supervisi-digital-v2` (HEAD `dccf51d`)
**Pengganti:** bagian E3–E9 di epic breakdown lama (yang masih generik)

---

## 0. Cara membaca plan ini

Plan ini **bukan** rencana eksekusi detail seperti plan E2 (625 baris, 6 task, TDD per task). Ini **plan arsitektur & urutan**: apa yang dibangun tiap epic, apa yang menjadi blocker, dan keputusan mana yang harus diambil **sebelum** epic itu ditulis detail.

Alasannya sama dengan breakdown lama: detail task untuk E3 bergantung pada skema yang dihasilkan E3 itu sendiri. Plan task-level ditulis per epic saat epic tersebut mulai, dengan pola yang sama seperti E2.

Setiap epic di bawah punya: **deliverable**, **blocker yang terverifikasi**, **keputusan yang harus diambil lebih dulu**, dan **acceptance**.

---

## 1. Jawaban atas tiga pertanyaan pembuka

### 1.1 Apakah E2b punya blocker atau cacat?

E2b (import/export XLSX) **tidak memblokir E3–E9** dan tidak diblokir oleh apa pun yang belum ada. Ada empat hal yang harus diputuskan sebelum E2b ditulis, satu di antaranya cacat desain yang harus diperbaiki lebih dulu:

| # | Hal | Status | Dampak |
|---|---|---|---|
| 1 | **Tidak ada file contoh v1.** `docs/06-import-export.md` mendokumentasikan format kolom, tapi 30 file sampel yang dijanjikan PRD sebagai golden test **tidak ada di repo** | ❌ Blocker untuk acceptance, bukan untuk implementasi | Bisa implementasi lebih dulu; golden test menunggu file dari pemilik v1 |
| 2 | **`password` opsional dengan default `Supervisi123!`** di format import v1 | ⚠️ Konflik dengan keputusan E2 | E2 memutuskan admin **tidak boleh** menetapkan password. Import yang menulis password adalah jalur kedua ke kredensial — harus ditolak, dan itu menyimpang dari v1 |
| 3 | **Import menulis ke tabel yang juga dipakai layanan.** Baris gagal harus dilaporkan per baris tanpa membatalkan baris lain | ✅ Bisa, sudah ada pola | Butuh transaksi per baris, bukan per file |
| 4 | **`docs/06-import-export.md` juga mencakup import jadwal & import skor** | ⚠️ Bukan milik E2b | Import jadwal = E3b, import skor = E5c. E2b hanya users & schools |

**Cacat nyata yang tidak boleh diwarisi:** default password `Supervisi123!` dari v1. Di v2, satu-satunya jalur yang boleh menulis `password_hash` adalah penerimaan undangan (E1). Import pengguna harus membuat akun **tanpa password**, persis seperti `POST /api/users`; aktivasi lewat undangan. Konsekuensi operasional: import 500 guru berarti 500 undangan terkirim, bukan 500 akun siap pakai. Itu harus diterima eksplisit oleh product owner sebelum E2b ditulis, karena mengubah beban kerja admin dari "import lalu selesai" menjadi "import lalu kirim undangan".

**Keputusan yang dibutuhkan sebelum E2b:**
- Apakah import mengirim undangan otomatis (bisa dibanjiri), atau membuat akun pasif yang diundang belakangan (manual per batch)?
- Bagaimana format laporan per baris diekspos — respons JSON sinkron (≤500 baris) atau job + unduh hasil?
- Apakah export harus byte-identik dengan v1, atau cukup kolom-identik? (PRD minta kolom identik.)

### 1.2 Apakah E2 masih punya E2c dan seterusnya?

Tidak. **E2 selesai sebagai E2 + E2b.** Pembagiannya:

| Epic | Isi | Status |
|---|---|---|
| **E2** | School & user CRUD, arsip, membership-scoped read, 8 endpoint | ✅ Selesai (`942e9a6`) |
| **E2b** | Import/export XLSX untuk users & schools | ⬜ Belum, tidak memblokir apa pun |

Tapi ada **utang E2 yang harus dilunasi di epic lain**, bukan sebagai E2c:

1. **`GET/PATCH /api/users/{uuid}` dan arsip user belum punya route.** Layanan `user` punya `Get`/`Update`/`Archive`, spec hanya punya `List`/`Create`. Ini lubang fungsional: admin tidak bisa mengubah atau menonaktifkan pengguna lewat API. → Masuk **E2b** sebagai task pertama (bukan epic baru), karena tanpa itu UI admin E8 tidak bisa dibangun.
2. **`MemberCount` hanya terisi di `Get`, nol di `List`.** Cacat tampilan, bukan data. → Perbaiki saat E8 mulai memakainya, atau saat E6 butuh agregat.
3. **Rate limit rute master data tidak ada.** Surface sempit (sesi + CSRF + admin). → Kandidat E7.
4. **`file_attachments.school_id` tidak diverifikasi terhadap `schedules.school_id`.** Ini cacat serius, lihat §3.2.

### 1.3 Frontend: alur, stack, dan epic-nya

**Stack (sudah diputuskan di PRD, tidak berubah):**

| Lapisan | Pilihan | Catatan |
|---|---|---|
| Framework | **Preact 11** | ~4 KB, kompatibel React via `preact/compat` |
| Build | **Vite** | dev server + `vite build` |
| Routing | **TanStack Router** | type-safe route + search param |
| Data | **TanStack Query** | cache, retry, invalidasi; pasangan alami untuk OpenAPI |
| Styling | **Tailwind v4** | token via CSS variables |
| Komponen | **Radix UI + shadcn** lewat `preact/compat` | butuh spike, lihat risiko di PRD |
| Tipe | **Dari `openapi.yaml`** | sudah ada, `make types` |
| Bahasa | **TypeScript** | versi dipin, lihat catatan di bawah |

**Catatan versi TypeScript:** plan awal menyebut TS 7, implementasi memakai **5.9.3** karena `openapi-typescript@7.13.0` mendeklarasikan peer `^5.x`. Itu deviasi yang diterima; TS 7 ditunda sampai rantai tooling mendukung. Type-check tetap `tsc --noEmit`, dan `build` saat ini **sama** dengan `typecheck` karena belum ada bundle.

**Ya, frontend punya epic sendiri: E8.** Tapi E8 **dipecah tiga bagian** yang dieksekusi pada waktu berbeda, karena menunggu seluruh backend selesai berarti tidak ada umpan balik UI sampai akhir:

| Bagian | Isi | Kapan | Butuh backend |
|---|---|---|---|
| **E8a — Shell & fondasi** | Vite, Tailwind, token desain, layout per role, TanStack Router/Query, auth flow (login, undangan, profil), komponen dasar (button, input, table, dialog, toast, empty state) | **Segera setelah E2** | Hanya E0–E2 |
| **E8b — Halaman per domain** | Sekolah, pengguna, jadwal, submisi, penilaian, pelaporan | Menyusul per epic (E3 selesai → halaman jadwal, dst.) | Bertahap |
| **E8c — Poles & a11y** | Dashboard, audit log UI, a11y, responsif 360 px, Lighthouse CI, bundle budget | Setelah E6 | Seluruh API |

**Kapan E8a harus dimulai:** begitu E2 selesai. Alasannya bukan selera: E8a memvalidasi **spike `preact/compat` + Radix**, yang menurut PRD adalah risiko teknis berperingkat tinggi dan punya rencana fallback (Ark UI). Menemukan kegagalan itu sekarang jauh lebih murah daripada setelah enam epic backend dibangun di atas asumsi kompatibilitas. Spike 2 hari itu **harus** ada sebelum E8a dinyatakan layak; bila gagal, fallback Ark UI diputuskan sebelum menulis komponen.

**Alur frontend per epic (pola tetap):**

```
1. Spec OpenAPI ditulis lebih dulu (bagian dari epic backend)
2. make types  → tipe TS tersedia
3. Halaman dibangun memakai tipe itu
4. Contract test backend memastikan spec == router
```

Pola ini sudah terbukti di E2: spec ditulis sebelum handler, sehingga contract test merah dengan daftar 8 route yang belum dilayani — bukti yang lebih kuat daripada menulis handler dulu.

---

## 2. Urutan eksekusi (revisi)

Urutan lama di breakdown (`E2 → E3 → E4 → E5 → E6`) **tidak bisa dipertahankan apa adanya**, karena satu temuan: `schedules` belum ada sebagai tabel, padahal `file_attachments.schedule_id` sudah menunjuk ke sana.

```
E2 ✅ ──► E3 (jadwal + state machine)
           │
           ├──► E3b (import/export jadwal)   [boleh ditunda]
           │
           ▼
         E4 (submisi berkas)  ◄── WAJIB memperbaiki FK + tenancy
           │
           ▼
         E5 (penilaian)
           │
           ├──► E5c (import skor)            [boleh ditunda]
           ▼
         E6 (pelaporan PDF/XLSX)

E8a (shell) ── paralel, mulai setelah E2
E7 (lifecycle & retensi) ── setelah E6; primitif sudah ada
E2b (import/export users+schools) ── kapan saja, tidak memblokir
E9 (migrasi & cutover) ── terakhir, butuh E2–E8
```

**E8a sengaja paralel.** Backend E3–E6 adalah pekerjaan penuh; menunggu sampai selesai berarti SPA baru dimulai berbulan-bulan kemudian, padahal E8a hanya butuh E0–E2.

---

## 3. Blockers yang sudah terverifikasi dari kode

Ini bukan dugaan — dibaca dari `api/internal/` pada HEAD `dccf51d`.

### 3.1 `schedules` belum ada; `file_attachments.schedule_id` tanpa FK

`0002_file_attachments.sql:41` dan `:62` mendeklarasikan `schedule_id bigint NOT NULL` **tanpa** foreign key, dengan komentar bahwa tabel `schedules` datang di epic E4.

**Konsekuensi:** E3 **harus** membuat tabel `schedules`, bukan E4. Bila E3 tidak membuatnya, E4 tidak punya tabel tujuan dan FK tidak bisa ditambahkan.

**Pembagian yang benar:**
- **E3** membuat `schedules` + `schedule_state_history` (untuk state machine).
- **E4** menambahkan FK `file_attachments.schedule_id → schedules(id)` lewat migrasi baru, sekaligus memperbaiki tenancy.

### 3.2 Cacat tenancy: guru sekolah A bisa menghabiskan kuota jadwal sekolah B

Ini **defect keamanan, bukan sekadar kebersihan kode.** Terverifikasi di tiga tempat:

1. `api/internal/db/queries/files.sql:51` — `CountScheduleCategoryAttachments` hanya `WHERE schedule_id = $1 AND category = $2`. Tidak ada `school_id`.
2. `api/internal/storage/service.go` — `BeginUpload` tidak memverifikasi bahwa jadwal milik sekolah yang diklaim.
3. Batas `3 berkas/kategori` dan `15 MB/jadwal` dihitung murni per `schedule_id`.

**Skenario serangan:** guru di sekolah A mengirim `POST /api/files` dengan `schedule_id` milik sekolah B. Tanpa pemeriksaan kepemilikan, ia bisa:
- Mengisi 3 slot kategori jadwal sekolah lain sehingga supervisor sekolah B tidak bisa mengunggah.
- Menghabiskan 15 MB anggaran jadwal itu.
- Melihat bahwa `schedule_id` tertentu ada atau tidak (lewat perbedaan 404 vs 400), membocorkan jumlah jadwal sekolah lain.

**Saat ini belum bisa dieksploitasi** hanya karena `schedules` belum ada sehingga tidak ada `schedule_id` yang valid. **Begitu E3 selesai, cacat ini aktif.** Karena itu perbaikannya masuk **E4 sebagai task pertama**, dan E3 tidak boleh dirilis ke produksi bersama E4 tanpa perbaikan ini.

**Perbaikan yang dibutuhkan** (sudah tertulis sebagai `TODO(E4)` di migrasi):
1. FK `file_attachments.schedule_id → schedules(id)`.
2. `BeginUpload` memverifikasi `schedule.SchoolID == input.SchoolID`.
3. Empat query limit mendapat `AND school_id = $N`.
4. Test negatif: guru sekolah A gagal menempel ke jadwal sekolah B (`404`, bukan `403`).

### 3.3 Tidak ada rate limit pada rute master data

Rute tulis dilindungi sesi + CSRF + admin, jadi surface-nya sempit. Bukan blocker; kandidat E7.

### 3.4 `RETENTION_FILE_DAYS` tidak ada di config dan tidak ada sweeper

PRD K6 belum terpenuhi. Sudah tercatat di runbook §8. Ini isi E7.

---

## 4. Plan per epic

### E3 — Penjadwalan

**Deliverable:**
- Tabel `schedules`: `uuid`, `school_id`, `teacher_user_id`, `supervisor_user_id`, `scheduled_on date`, `title`, `class_name`, `state`, `evaluation_method`, skor manual (`manual_rpp_score`, `manual_pembelajaran_score`, `manual_asesmen_score`), `created_at`, `updated_at`.
- Tabel `schedule_state_history`: transisi + aktor + timestamp, untuk audit.
- Unique `(supervisor_user_id, scheduled_on, title)` — mencerminkan constraint v1.
- State machine: `draft → scheduled → conducted → evaluated → closed`, transisi ilegal `409`.
- CRUD + filter: per sekolah, per guru, per supervisor, per rentang tanggal, per state.
- Kolom skor manual (`manual_rpp_score`, `manual_pembelajaran_score`, `manual_asesmen_score`, semuanya nullable 0–100) dan `evaluation_method` (`instrument` | `manual`) dibuat di sini **meski baru dipakai E5**, karena menambahkannya belakangan berarti migrasi tabel yang sudah berisi data. Pola ini sama dengan `0002` yang mendahulukan `schedule_id` sebelum `schedules` ada.
- Membership check: supervisor hanya menjadwalkan guru di sekolah yang ia awasi.

**Blocker:** tidak ada. `schools`/`users`/`memberships` sudah ada.

**Keputusan yang harus diambil lebih dulu:**
1. **Apakah `schedules` menyimpan `school_id` secara redundant** (bisa diturunkan dari `teacher_user_id → memberships`)? Rekomendasi: **ya**, karena guru bisa pindah sekolah dan jadwal lama harus tetap menunjuk sekolah saat itu. Ini juga yang membuat `AND school_id = $N` di E4 mungkin.
2. **Siapa yang boleh membuat jadwal** — hanya supervisor, atau admin juga? Rekomendasi: keduanya, dengan `authz.Can` diperluas.
3. **Apakah `closed` final?** Rekomendasi: ya, tidak ada transisi keluar; pembatalan menandai `state = 'cancelled'` (state keenam) atau ditolak. Perlu keputusan.
4. **Apakah jadwal bisa dihapus?** Mengikuti pola E2: **tidak**. Arsip via `cancelled`.

**Acceptance:** US-04 AC; transisi ilegal `409`; unique constraint terbukti menggigit; guru tidak bisa melihat jadwal sekolah lain; test state machine mencakup seluruh matriks transisi (5 state × 5 tujuan).

**Kontrak frontend:** `openapi.yaml` diperluas lebih dulu; `make types`; contract test merah dengan daftar route baru.

---

### E3b — Import/export jadwal (opsional, dapat ditunda)

Format: `teacher_email,date,title,class_name,school_name` (`docs/06-import-export.md:70`).
- `date` menerima `YYYY-MM-DD` dan `DD-MM-YYYY` — **dua format**, harus diterima keduanya untuk kompatibilitas v1.
- Duplikat `(supervisor, date, title)` → baris gagal, bukan menggagalkan file.
- `school_name` kosong → sekolah guru.

**Blocker:** file contoh v1 tidak ada. Implementasi bisa jalan dari dokumentasi; golden test menunggu.

---

### E4 — Submisi Berkas

**Deliverable:**
- Link video tervalidasi (tanpa byte) — hanya simpan URL + metadata.
- Dokumen via presigned PUT; primitif **sudah ada** di `internal/storage`.
- Perbaikan tenancy §3.2 (task pertama).
- Status unggah tanpa polling agresif.

**Blocker:** **§3.2 harus diperbaiki lebih dulu**, dan `schedules` harus ada (dari E3).

**Keputusan yang harus diambil lebih dulu:**
1. **Validasi link video**: apakah hanya pola URL yang diterima, atau harus domain tertentu (YouTube/Drive)? PRD menyebut "link only" tanpa membatasi domain. Rekomendasi: skema `https` + host allowlist yang dapat dikonfigurasi, bukan regex bebas.
2. **Apakah `schedule_id` di API publik memakai `uuid` jadwal** (bukan `bigint`)? Rekomendasi: **ya**, konsisten dengan aturan "uuid satu-satunya identifier publik". Ini berarti `file_attachments.schedule_id` internal tetap `bigint` dan API memetakan lewat `schedules.uuid`.

**Acceptance:** US-05 AC; uji race dedupe; `413` saat kuota/ukuran lewat; **test negatif tenancy** (guru sekolah A ditolak pada jadwal sekolah B); FK terbukti ada di skema.

---

### E5 — Penilaian

**Deliverable:**
- 3 instrumen: RPP (1–4), Pembelajaran (Ya/Tidak), Asesmen (1–4).
- Rumus & predikat **identik v1**; tabel kasus batas sebagai golden test.
- Catatan naratif + rekomendasi.
- Audit perubahan setelah `evaluated`.

**Blocker:** butuh `schedules` dan struktur instrumen dari `docs/rubrik.md`.

**Keputusan yang harus diambil lebih dulu:**
1. **Apakah instrumen disimpan sebagai tabel** (`instrument_items`, `evaluation_answers`) atau JSONB? Rekomendasi: **tabel**, karena butuh agregat per aspek untuk E6 dan audit per item.
2. **Apakah seluruh 3 instrumen wajib diisi sebelum `evaluated`?** v1 memakai skor manual sebagai alternatif. Rekomendasi: `evaluated` boleh dari instrumen atau manual, dengan `evaluation_method` mencatat mana yang dipakai. Kolom `evaluation_method` dan tiga kolom skor manual **belum ada** — tabel `schedules` belum dibuat; E3 yang harus menambahkannya, sehingga E5 tinggal memakainya.
3. **Skor manual vs instrumen**: mana yang menang bila keduanya ada? v1: skor manual dipakai bila instrumen kosong.

**Acceptance:** US-06 AC; tabel kasus batas predikat hijau; golden test skor dari jadwal v1 (butuh data v1).

---

### E5c — Import skor (opsional, dapat ditunda)

Format: `teacher_email,date,title,rpp_score,pembelajaran_score,asesmen_score`.
- Skor 0–100; kolom kosong = tidak mengubah.
- Menyetel `evaluation_method = 'manual'`.
- Minimal satu skor per baris.

---

### E6 — Pelaporan

**Deliverable:**
- PDF per jadwal (p95 ≤ 3 s) dengan catatan naratif.
- XLSX per jadwal & rekap.
- Unduhan oleh guru/supervisor dengan validasi kepemilikan.

**Blocker:** E5 (butuh skor & predikat).

**Keputusan yang harus diambil lebih dulu:**
1. **Library PDF**: pure-Go (mis. `maroto`, `gofpdf`) vs headless Chrome. Pure-Go menghindari dependensi berat di image distroless dan menjaga image ≤ 40 MB (K4). Rekomendasi: **pure-Go**, dengan konsekuensi layout harus dibangun manual.
2. **Apakah PDF dibuat saat diminta atau di-cache?** p95 ≤ 3 s menunjukkan dibuat saat diminta, kecuali terbukti lambat.
3. **Sign-off layout** sebelum cutover, membandingkan field & total dengan v1.

**Acceptance:** US-07 AC; snapshot field v1 vs v2 sign-off; PDF terbukti memuat catatan naratif.

---

### E7 — Storage Lifecycle & Retensi

**Deliverable:**
- Job harian: purge trash 30 hari, hapus yatim 7 hari, tandai/purge biner lewat `RETENTION_FILE_DAYS` (default 730).
- Lifecycle prefix `arsip/` di bucket.
- Dashboard storage admin; metrik `storage_bytes_per_schedule`, `storage_bytes_per_school`.
- Rate limit rute master data (§3.3).

**Blocker:** `RETENTION_FILE_DAYS` belum ada di `config.go`; tidak ada job runner. **Keputusan:** job berjalan sebagai binary ketiga di image (pola sama dengan `api-migrate`), dijalankan cron host — bukan komponen baru di dalam API.

**Keputusan yang harus diambil lebih dulu:**
1. **Apakah sweeper berjalan sebagai binary terpisah** (`/api-sweep`) atau goroutine di dalam API? Rekomendasi: **binary terpisah**, konsisten dengan keputusan "API tidak memigrasi saat start".
2. **Apa yang terjadi pada berkas yang direferensikan jadwal `closed`?** Retensi 730 hari dihitung dari apa — tanggal jadwal atau `created_at` berkas?

**Acceptance:** US-08 AC; K5, K6; uji dengan storage fake + satu putaran di staging; job terbukti menghapus (bukan hanya melaporkan).

---

### E8 — SPA (dipecah a/b/c, lihat §1.3)

**Deliverable E8a:** Vite + Tailwind v4 + token desain; TanStack Router/Query; layout per role; alur login/undangan/profil; komponen dasar; spike `preact/compat` + Radix selesai dengan keputusan tertulis.

**Blocker:** tidak ada (butuh E0–E2 saja). **Risiko tinggi:** `preact/compat` + Radix/Portals — PRD sudah menandai ini dengan rencana fallback Ark UI.

**Keputusan sebelum E8a:**
1. Hasil spike: Radix layak, atau fallback Ark UI?
2. Apakah SPA di-serve NGINX (sama dengan `deploy/nginx/supervisi.conf`) atau oleh Go? Rekomendasi: **NGINX**, sudah jadi kontrak di runbook.
3. Budget bundle 150 KB gzip — diukur di CI sejak komit pertama, bukan di akhir.

**Acceptance:** K3 (≤150 KB gzip, LCP ≤2,5 s, a11y ≥95); semua alur mobile 360 px; `npm run build` benar-benar menghasilkan bundle (saat ini masih `tsc --noEmit`).

---

### E9 — Migrasi Data & Cutover

**Deliverable:**
- Tool migrasi v1→v2 dengan **UUID dipertahankan**.
- Migrasi berkas Drive→S3 dengan persetujuan pemilik (read-only), verifikasi SHA-256.
- Laporan rekonsiliasi, runbook cutover & rollback, drill restore.

**Blocker:** seluruh E2–E8. Plus keputusan bisnis: berkas tanpa persetujuan setelah 90 hari menjadi `legacy_link` read-only.

**Acceptance:** 100% baris DB v1 termigrasi & tervalidasi; ≥90% berkas termigrasi atau ditandai `legacy_link`; rollback diuji < 30 menit.

---

## 5. Ringkasan status

| Epic | Dependensi | Blocker terverifikasi | Bisa mulai |
|---|---|---|---|
| E2 | — | — | ✅ selesai |
| E2b | E2 | File contoh v1 tidak ada (untuk golden test); keputusan password | ✅ bisa (tanpa golden test) |
| E3 | E2 | — | ✅ **siap** |
| E3b | E3 | File contoh v1 | ✅ bisa |
| E4 | E3 | **§3.2 tenancy (wajib diperbaiki dulu)** | setelah E3 |
| E5 | E4 | Struktur instrumen dari `docs/rubrik.md` | setelah E4 |
| E5c | E5 | — | ✅ bisa |
| E6 | E5 | Pilihan library PDF | setelah E5 |
| E7 | E6 | `RETENTION_FILE_DAYS` + job runner | setelah E6 |
| E8a | E2 | Spike `preact/compat` | ✅ **siap, paralel** |
| E8b | E8a + epic backend | — | bertahap |
| E8c | E6, E8b | — | setelah E6 |
| E9 | E2–E8 | — | terakhir |

---

## 6. Rekomendasi urutan kerja berikutnya

1. **E8a lebih dulu, paralel dengan E3.** Spike `preact/compat` adalah risiko berperingkat tertinggi di PRD dan hasilnya mempengaruhi seluruh E8b–E8c. Menundanya berarti membangun enam epic backend lalu menemukan UI tidak bisa memakai Radix.
2. **E3 berikutnya** — jadwal membuka E4, E5, E6 sekaligus.
3. **E4 memperbaiki §3.2 sebelum apa pun yang lain** di epic itu.
4. **E2b kapan saja**, setelah keputusan password/undangan diambil.
5. **E7 dan E9 terakhir**, setelah fitur stabil.

**Yang harus diputuskan Anda sebelum E3 ditulis detail:**
- Apakah `closed` final, dan apakah pembatalan menjadi state `cancelled`?
- Apakah admin boleh membuat jadwal?
- `schedules.school_id` disimpan redundant (rekomendasi: ya)?