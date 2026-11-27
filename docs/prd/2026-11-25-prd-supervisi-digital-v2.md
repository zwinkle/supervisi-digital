# PRD — Supervisi Digital v2 (Rewrite Go + Preact)

| Field | Value |
|---|---|
| Status | Draft untuk review |
| Tanggal | 2026-11-25 |
| Pemilik produk | Tim Supervisi Digital (internal) |
| Baseline | Laravel 12, 87 route, 14.077 LOC (`routes/web.php`, `app/`, `resources/views/`) |
| Target | Go (backend) + Preact 11 + TanStack (frontend) |
| Strategi | Rewrite dengan perbaikan sekaligus (bukan parity 1:1) |
| Keputusan arsitektur terkait | `docs/adr/` (dibuat pada Fase 0) |

---

## 1. Executive Summary

### Problem Statement

Aplikasi supervisi akademik saat ini berjalan di atas Laravel 12 dengan 87 route, 14.077 LOC tanpa test suite substantif (`tests/` hanya 2 file `Example`), logika domain tersebar di controller (terbesar: `SubmissionController.php` 616 baris), dan integritas data bergantung pada token OAuth Google per pengguna — sehingga seluruh area supervisor di-gate middleware `requires_google_linked`. Penyimpanan berkas tidak berbatas (18 berkas/jadwal × `upload_max_filesize = 512M`), tanpa retensi, tanpa deduplikasi, dan tanpa visibilitas konsumsi storage.

### Proposed Solution

Rewrite menjadi aplikasi dua bagian yang dapat dioperasikan dengan biaya rendah:

- **Backend Go** — satu binary statis, `pgx` + `sqlc`, Postgres sebagai satu-satunya state store (session, queue via River), `excelize` untuk Excel, PDF generator Go, S3-compatible storage melalui presigned URL.
- **Frontend Preact 11 + TanStack** — SPA ringan (target ≤ 150 KB gzip initial JS), tipe di-generate dari OpenAPI 3.1 backend, Tailwind v4 + Radix/shadcn via `preact/compat`.
- **Identitas Google hanya untuk login** (tanpa scope Drive, tanpa penyimpanan refresh token).
- **Video = link** (YouTube/Drive), **dokumen = objek kecil di S3-compatible** dengan kuota, deduplikasi hash, dan retensi berjenjang.

### Success Criteria (measurable)

| # | KPI | Target | Cara ukur |
|---|---|---|---|
| K1 | Cakupan kapabilitas v1 | 100% dari 87 route dipetakan ke capability matrix; 0 kapabilitas tanpa pemilik | Matrix di Fase 0, di-review product owner |
| K2 | Latensi API | p95 ≤ 200 ms untuk endpoint list pada dataset 1.000 user / 10.000 jadwal; p95 ≤ 400 ms untuk generate PDF/Excel ≤ 1 jadwal | k6 load test + Prometheus histogram |
| K3 | Berat frontend | Initial JS ≤ 150 KB gzip; LCP ≤ 2,5 s pada Fast 3G; Lighthouse a11y ≥ 95 | `vite build` report + Lighthouse CI |
| K4 | Beban operasional | Image backend ≤ 40 MB; RSS idle ≤ 60 MB; start ≤ 2 s; 0 dependency runtime ke Google API untuk alur inti | `docker images`, `docker stats`, smoke test offline |
| K5 | Storage | Rata-rata ≤ 2 MB per jadwal; hard cap 15 MB per jadwal; ≥ 1 file duplikat terdeteksi & tidak disimpan ulang | Metrik `storage_bytes_per_schedule`, uji dedupe |
| K6 | Retensi | 100% berkas melewati `RETENTION_FILE_DAYS` dihapus otomatis; job sukses ≥ 99% per bulan; 0 berkas yatim > 7 hari | Laporan job + query audit |
| K7 | Kualitas | Coverage domain service ≥ 70%; contract test untuk 100% endpoint; 0 defect Sev-1 dalam 30 hari pertama setelah cutover | CI report + incident log |

---

## 2. User Experience & Functionality

### 2.1 User Personas

| Persona | Konteks | Kebutuhan utama |
|---|---|---|
| **Admin** (dinas/sekolah) | Menyiapkan organisasi, akun, dan undangan | Bulk import/export andal, audit perubahan, kontrol aktif/nonaktif akun |
| **Supervisor** (kepala sekolah/pengawas) | Mengawasi 1..N sekolah, mobile-first saat observasi kelas | Membuat jadwal cepat, menilai 3 instrumen, melihat berkas guru, ekspor laporan |
| **Guru** (mapel/kelas) | Mengerjakan administrasi, diakses dari HP | Unggah dokumen tanpa ribet, tempel link video, melihat hasil & unduhan PDF |
| **Operator infra** | Menjalankan di Proxmox/Docker + Nginx | Deploy ringan, backup/restore teruji, storage terkendali, alert jelas |

### 2.2 User Stories & Acceptance Criteria

**US-01 — Login (kritis)**
Sebagai pengguna, saya ingin login dengan email+password atau Google agar dapat mengakses aplikasi sesuai peran saya.
- AC1: Login email+password dibatasi 5 percobaan/menit/IP, respons 429 dengan pesan jelas.
- AC2: Google OAuth hanya memakai scope `openid email profile`; tidak ada `google_access_token`/`google_refresh_token` yang disimpan.
- AC3: Akun nonaktif (`is_active=false`) tidak dapat login dan sesi aktifnya dicabut ≤ 60 detik.
- AC4: Tidak ada registrasi mandiri; akun hanya via undangan atau dibuat admin.
- AC5: Logout menghapus sesi server-side dan cookie; `Set-Cookie` memakai `HttpOnly; Secure; SameSite=Lax`.

**US-02 — Undangan**
Sebagai admin/supervisor, saya ingin mengundang guru/supervisor via email agar akun dibuat dengan peran dan sekolah yang benar.
- AC1: Token undangan acak ≥ 32 byte, HMAC-signed, kedaluwarsa ≤ 30 hari, sekali pakai, dapat dicabut & dikirim ulang.
- AC2: Undangan role `teacher` wajib menyertakan sekolah + tipe guru (`subject`/`class`) + detail mapel/kelas; `supervisor` wajib 1..N sekolah.
- AC3: Menerima undangan untuk email yang sudah terdaftar menambah membership, bukan membuat akun duplikat.

**US-03 — Kelola pengguna & sekolah (admin)**
- AC1: Import CSV/XLSX menampilkan laporan per baris (sukses/gagal+alasan) dan bersifat idempoten per email.
- AC2: Import > 500 baris diproses sebagai background job dengan progres yang dapat dipantau.
- AC3: Export XLSX pengguna/sekolah menghasilkan kolom yang sama dengan v1 (lihat `docs/06-import-export.md`).
- AC4: Hapus pengguna berjalan dalam satu transaksi dan menolak penghapusan bila masih menjadi supervisor jadwal aktif (pesan eksplisit), bukan cascade silent.

**US-04 — Jadwal supervisi (supervisor)**
- AC1: Supervisor hanya dapat membuat jadwal untuk sekolah pada membership-nya dan guru pada sekolah tersebut (validasi server-side + 403 teruji).
- AC2: Kombinasi `(supervisor, tanggal, judul)` unik; duplikasi mengembalikan pesan field-level, bukan 500.
- AC3: State machine eksplisit `draft → scheduled → conducted → evaluated → closed`; transisi ilegal ditolak 409.
- AC4: Import jadwal massal dan import skor massal memakai template yang identik dengan v1 (kompatibel file lama).
- AC5: Daftar jadwal mendukung filter sekolah/guru/status/rentang tanggal dan bertahan di URL (shareable).

**US-05 — Submisi berkas guru**
- AC1: Video berupa **link** (YouTube/Drive) divalidasi terhadap allowlist host; tidak ada byte video yang disimpan.
- AC2: Dokumen: maks 3 berkas per kategori (`rpp`, `asesmen`, `administrasi`), maks 5 MB/berkas, total ≤ 15 MB per jadwal; tipe diizinkan: PDF, DOCX, XLSX, JPG, PNG.
- AC3: Unggah langsung ke S3-compatible via presigned PUT (server tidak mem-proxy byte); API mencatat objek setelah verifikasi `HEAD` (size + content-type + hash).
- AC4: Berkas dengan SHA-256 identik dalam sekolah yang sama tidak disimpan ulang (referensi di-share).
- AC5: Status unggah terlihat dalam ≤ 2 detik tanpa polling berlebihan (maks 1 request/5 detik/klien, exponential backoff).

**US-06 — Penilaian (supervisor)**
- AC1: Form RPP/Asesmen memakai skala 1–4; Pembelajaran Ya/Tidak; rumus total sama dengan v1 (`docs/rubrik.md`).
- AC2: Predikat diturunkan dari skor: `Kurang <60`, `Cukup 60–74`, `Baik 75–89`, `Sangat Baik ≥90` — dites dengan tabel kasus batas.
- AC3: Penilaian hanya bisa dibuka bila berkas kategori terkait ada (prasyarat eksplisit dengan pesan, bukan redirect senyap).
- AC4: **Baru**: catatan naratif per instrumen (≤ 2.000 karakter) + rekomendasi tindak lanjut (≤ 2.000 karakter), tercetak di PDF dan kolom Excel.
- AC5: Perubahan nilai setelah `evaluated` tercatat di audit log (siapa, kapan, nilai lama → baru).

**US-07 — Hasil & ekspor**
- AC1: PDF per jadwal ≤ 3 detik (p95) dan identik informasinya dengan v1 (metadata, 3 instrumen, total, predikat) + catatan naratif baru.
- AC2: Export XLSX per jadwal dan rekap semua jadwal mempertahankan susunan kolom v1; kolom baru ditambahkan di akhir.
- AC3: Guru dapat mengunduh PDF & berkas hasil; supervisor dapat mengunduh rekap; akses divalidasi kepemilikan.

**US-08 — Storage & retensi (baru, lintas peran)**
- AC1: Dashboard admin menampilkan total storage, top-10 sekolah, jumlah berkas per status retensi.
- AC2: Berkas di `trash` (soft delete) dihapus permanen setelah 30 hari; berkas yatim tanpa referensi dihapus setelah 7 hari.
- AC3: Berkas pada jadwal `evaluated` lebih dari `RETENTION_FILE_DAYS` (default 730 hari) dihapus binernya; metadata (nama, ukuran, hash, pemilik, jadwal) tetap tersimpan untuk audit.
- AC4: Penghapusan menulis satu baris audit log dan tidak dapat dibatalkan setelah purge.

**US-09 — Profil**
- AC1: Pengguna dapat mengubah nama, NIP, tipe guru, mapel/kelas; email berubah hanya via admin.
- AC2: Tautan Google hanya menampilkan identitas (email terhubung) dengan opsi putus tautan; tidak ada token Drive.

**US-10 — Aksesibilitas & mobile**
- AC1: Semua alur guru & supervisor dapat diselesaikan pada viewport 360 px tanpa horizontal scroll.
- AC2: Fokus keyboard terlihat, target sentuh ≥ 44×44 px, kontras ≥ 4.5:1 (WCAG 2.2 AA pada form & tabel utama).

### 2.3 Non-Goals

- Aplikasi mobile native (Android/iOS) dan mode offline.
- Registrasi mandiri, reset password via UI v1 lama (reset password termasuk v1.1).
- Hosting/transcoding video di infrastruktur sendiri.
- Multi-tenant SaaS komersial, billing, atau kuota berbayar.
- Penilaian otomatis berbasis AI/LLM.
- Fitur chat/realtime notifikasi push.
- Migrasi data lintas instansi di luar satu database yang ada.

---

## 3. AI System Requirements

**Tidak berlaku.** Tidak ada komponen AI/LLM pada v2.0. Skor dan predikat dihitung deterministik dari rubrik (`docs/rubrik.md`) dan wajib dapat direproduksi. Bila kelak ditambahkan (misal saran rekomendasi naratif), wajib melalui PRD terpisah dengan evaluation harness dan human-in-the-loop.

---

## 4. Technical Specifications

### 4.1 Architecture Overview

```
                      ┌──────────────────────────────┐
  Browser (Preact 11) │ SPA: TanStack Router/Query   │
   ≤150KB gzip        │ Tailwind v4 + Radix/shadcn   │
                      └──────────────┬───────────────┘
                                     │ HTTPS, cookie session + CSRF
                      ┌──────────────▼───────────────┐
                      │ Nginx (TLS, static SPA)      │
                      └──────────────┬───────────────┘
                                     │ /api/*
                      ┌──────────────▼───────────────┐
                      │ Go API (single binary)       │
                      │ chi · pgx/sqlc · River queue │
                      │ excelize · PDF gen           │
                      └───┬───────────────┬──────────┘
                          │               │
             ┌────────────▼───┐   ┌───────▼─────────────────┐
             │ PostgreSQL 16  │   │ S3-compatible (RustFS/  │
             │ data+session+  │   │ R2/MinIO) presigned URL │
             │ queue (River)  │   └─────────────────────────┘
             └────────────────┘
       Video/YouTube/Drive: hanya URL (tanpa byte)
       Google: OAuth identity-only (tanpa scope Drive)
```

Prinsip: satu state store (Postgres) untuk data, sesi, dan job queue agar tidak menambah Redis; objek biner keluar dari server aplikasi (presigned URL) agar memory/disk container tetap kecil.

### 4.2 Integration Points

| Integrasi | Arah | Catatan |
|---|---|---|
| PostgreSQL 16 | baca/tulis | Skema v2 + migrasi data v1; `sqlc` untuk query type-safe |
| S3-compatible | PUT/GET presigned | Driver: `rustfs` \| `r2` \| `minio` \| `b2`; server hanya menandatangani & verifikasi metadata |
| Google OAuth | identitas | Scope `openid email profile`; mapping berdasarkan email terdaftar; tanpa refresh token |
| SMTP | keluar | Undangan + notifikasi retensi; template HTML sederhana; retry 3× dengan backoff |
| YouTube/Drive (video) | keluar (klien) | Hanya URL; validasi host + metadata oEmbed opsional (tanpa byte) |
| Prometheus | keluar | `/metrics`: HTTP histogram, job duration, storage bytes, auth failures |

### 4.3 Storage, Kuota, dan Retensi (keputusan desain)

**Prinsip: simpan sesedikit mungkin, simpan yang tidak bisa dibuat ulang.**

1. **Video tidak disimpan.** Sudah berupa link di v1 (`video_link`). v2 memvalidasi host allowlist (`youtube.com`, `youtu.be`, `drive.google.com`) dan menampilkan peringatan akses.
2. **Dokumen kecil, berkuota, terdeduplikasi.**
   - Batas: 3 berkas/kategori (bukan 6), 5 MB/berkas, 15 MB/jadwal → turun drastis dari potensi 18 × 512 MB.
   - Dedupe: SHA-256 per sekolah; satu objek fisik, banyak referensi.
   - Presigned PUT menghindari beban RAM/disk container dan memungkinkan batas ukuran ditegakkan di storage policy.
3. **Retensi berjenjang** (`RETENTION_FILE_DAYS`, default 730 hari):
   - `active` → `trash` (soft delete, 30 hari) → `purged` (biner dihapus, metadata tetap).
   - Lifecycle storage: objek `arsip/` dipindah ke kelas cold jika provider mendukung (R2 tidak punya kelas storage; RustFS bisa memakai tier eksternal).
   - Job harian: purge trash, hapus yatim > 7 hari, tandai berkas kedaluwarsa, kirim ringkasan ke admin.
4. **Opsi storage (trade-off):**

| Opsi | Biaya | Kelebihan | Kekurangan | Rekomendasi |
|---|---|---|---|---|
| **Cloudflare R2** | 10 GB gratis, egress gratis | Presigned URL, tanpa biaya keluar, dependensi minim | Data di luar infrastruktur sendiri | **Default bila ingin nol ops** |
| **RustFS self-host (Proxmox)** | 0 (listrik+disk) | Data internal, sudah ada di inventories, S3 API | Backup & kapasitas jadi tanggung jawab sendiri | **Default bila data harus internal** |
| MinIO | 0 | Mature, S3 penuh | Ops lebih berat, lisensi AGPL | Alternatif lokal |
| Backblaze B2 | 10 GB gratis | Murah | Egress berbayar | Cadangan |

5. **Guardrail**: kuota per sekolah (default 2 GB) dan alarm `storage_bytes_per_school > 80%`. Upload ditolak 413 dengan pesan yang menyebut kuota.

### 4.4 Data Model v2 (perubahan terhadap v1)

- Pertahankan `users`, `schools`, `school_user` (rename konsep → `memberships`), `schedules`, `evaluations`, `submissions`, `submission_documents`, `invitations`, `files`.
- Tambahan: `evaluations.notes`, `evaluations.follow_up`, `audit_logs`, `file_blobs` (hash, size, storage_key, ref_count, retention_state), `storage_quotas`.
- Hapus: `users.google_access_token`, `google_refresh_token`, `google_token_expires_at`, tabel Spatie permission yang tidak terpakai.
- `schedules.status` eksplisit dengan transisi teruji; `evaluated_at`/`conducted_at` tetap sebagai timestamp audit.
- Semua route key tetap UUID agar URL lama dapat dialihkan (301) ke SPA.

### 4.5 Security & Privacy

- Session server-side di Postgres; cookie `HttpOnly; Secure; SameSite=Lax`; rotasi ID saat login; idle timeout 120 menit; "remember me" memakai token hashed.
- CSRF double-submit untuk semua mutasi; `Origin`/`Referer` check untuk request non-GET.
- Rate limit: login 5/menit/IP, undangan 10/menit, presigned upload 30/menit/user.
- Otorisasi di layer service (bukan hanya middleware): policy per resource + test negatif wajib (403 antar-role, antar-sekolah).
- Audit log tidak boleh memuat PII berlebih: simpan ID, aksi, diff field non-sensitif.
- Data pribadi: NIP, email, nama, tautan video. Retensi metadata 5 tahun; biner 2 tahun (default).
- Presigned GET berlaku ≤ 5 menit; tidak ada objek publik.
- Secrets di Infisical/env; tidak ada kredensial di repo; `GOOGLE_CLIENT_SECRET` hanya server-side.

### 4.6 Non-Functional Requirements

| Aspek | Target |
|---|---|
| Availability | ≥ 99,5%/bulan (jam kerja); deploy tanpa downtime (rolling/replace) |
| Backup | `pg_dump` harian + PITR bila tersedia; uji restore tiap kuartal (tercatat) |
| Observability | Log JSON terstruktur + request ID; `/healthz`, `/readyz`, `/metrics`; alert: 5xx > 1%, job gagal, storage > 80% |
| Reproducibility | Dockerfile multi-stage, image di-pin by digest; build CI deterministik |
| Accessibility | WCAG 2.2 AA pada alur utama |
| Browser | Chrome/Edge/Firefox/Safari versi 2 terakhir; Android Chrome ≥ 120 |

---

## 5. Risks & Roadmap

### 5.1 Phased Rollout

| Fase | Isi | Exit criteria |
|---|---|---|
| **Fase 0 — Kontrak & fondasi** (1–2 minggu) | Capability matrix 87 route → endpoint v2; skema v2 + ERD; OpenAPI 3.1; skeleton Go+Preact+CI; ADR (backend, storage, auth); checklist parity | Matrix disetujui; `docker compose up` jalan; OpenAPI menghasilkan tipe TS tanpa error |
| **v2.0 MVP** | Auth+undangan+profil; admin users/schools/import/export; jadwal + state machine; submisi (link video + dokumen S3); 3 instrumen penilaian; PDF/XLSX; storage+retensi; dashboard | K1..K7 terpenuhi; UAT 3 role lulus; rollback drill sukses |
| **v1.1** | Catatan naratif & rekomendasi; audit log UI; reset password; dashboard storage/retensi; perbaikan a11y | Semua AC US-06/08 terverifikasi |
| **v2.0 ops** | Hardening metrik/alert; runbook; restore drill; load test 10k jadwal | Runbook diuji; p95 stabil di staging |

### 5.2 Technical Risks

| Risiko | Dampak | Mitigasi |
|---|---|---|
| **Migrasi berkas dari Google Drive per-user** (v1 menyimpan token milik tiap user) | Berkas historis tidak dapat diakses setelah cutover | Tool migrasi 1-kali: setiap pemilik menautkan Google read-only sekali → job copy ke S3 → verifikasi SHA-256 → tandai `migrated`. Berkas tanpa persetujuan setelah 90 hari disimpan sebagai **link legacy** read-only + peringatan eksplisit |
| Perilaku edge-case v1 (validasi import, unik constraint, kalkulasi skor) hilang saat rewrite | Defect data & keluhan pengguna | Golden test: 30 sampel file import v1 + tabel kasus skor; contract test per endpoint; uji rekonsiliasi jumlah baris/agregat DB |
| Perbedaan layout PDF/XLSX | Dokumen resmi ditolak pemangku kepentingan | Snapshot test: render v1 vs v2 untuk 5 jadwal contoh, bandingkan field & total; sign-off supervisor sebelum cutover |
| Ekosistem Preact (`preact/compat`) tidak 100% untuk Radix/Portals/react-hook-form | UI rusak halus, biaya perbaikan naik | Spike 2 hari di Fase 0: pagination, modal, combobox, date picker, toast; jika gagal → fallback Ark UI/TanStack Form |
| TypeScript 7.x belum didukung penuh tooling non-`tsc` (ESLint plugin, editor, codegen) | DX menurun, false error di CI | Type-check via `tsc` (TS 7) terpisah dari build (Vite/esbuild); pin versi; gate migrasi bila ada blocker; fallback TS 6.x untuk sementara |
| Go + tim non-programmer: kecepatan iterasi lebih lambat dari Laravel | Jadwal molor | Skeleton + pola CRUD konsisten (`handler → service → repo`), generator internal via `sqlc`, pairing review; batasi abstraksi |
| Cutover di tengah semester | Data jadwal/nilai terbelah | Cutover hanya pada jendela antar-semester; freeze input 24 jam; snapshot DB + image lama disimpan sampai 30 hari |
| River queue (Postgres) membebani DB saat import besar | Latensi API naik | Batch 500 baris, `COPY`/multi-row insert, concurrency job = 2, statement timeout, uji beban di staging |

### 5.3 Dependency & Asumsi

- Go ≥ 1.2x, Postgres 16, S3-compatible storage tersedia (RustFS atau R2), SMTP relay, domain + TLS via Nginx (sudah ada, `docs/11-reverse-proxy-ssl.md`).
- Dataset produksi saat ini kurang dari 10.000 jadwal (asumsi perencanaan; **wajib diverifikasi** sebelum load test — TBD).
- File lama di Drive berjumlah < 50 GB (asumsi; diverifikasi pada Fase 0).
- Product owner bersedia menerima **tidak ada parity 1:1**: 6 berkas/kategori → 3, tanpa upload video, tanpa token Drive.

---

## 6. Lampiran — Baseline Terverifikasi (v1)

| Temuan | Bukti |
|---|---|
| 87 route web | `grep -c "Route::" routes/web.php` |
| 14.077 LOC app+views | `find app resources/views -name '*.php' \| xargs wc -l` |
| Hanya 2 file test | `tests/Feature/ExampleTest.php`, `tests/Unit/ExampleTest.php` |
| Controller terbesar | `SubmissionController.php` 616 baris; `Supervisor/ScheduleController.php` 569 |
| Gate token Drive per-user | `RequiresGoogleLinked` pada seluruh prefix `/supervisor`; `routes/web.php` |
| Video sudah berupa link | `resources/views/submissions/upload.blade.php` (`input-video-link`, `name="video_link"`) |
| Batas berkas longgar | `SubmissionDocument::MAX_PER_CATEGORY = 6`; `docker/php/php.ini` `upload_max_filesize = 512M`, `post_max_size = 512M` |
| Tanpa retensi/dedupe | Tidak ada job/lifecycle; `files` tanpa hash |
| Skema mati | `notes`, `activity_logs` dihapus migrasi `2026_04_27_000001`; Spatie permission kosong |

## 7. Keputusan Terbuka (perlu jawaban sebelum Fase 0 selesai)

1. **Storage default**: R2 (nol ops, data di luar) vs RustFS self-host (data internal, backup sendiri).
2. **Retensi biner**: 2 tahun (default usulan) atau disamakan dengan kebutuhan arsip dinas (bisa 5 tahun, biaya naik).
3. **Jumlah data produksi** (jadwal, berkas, total GB Drive) untuk validasi kuota & load test.
4. **Hosting tujuan**: Proxmox existing (Docker + Nginx) atau K8s; memengaruhi manifest deploy.
