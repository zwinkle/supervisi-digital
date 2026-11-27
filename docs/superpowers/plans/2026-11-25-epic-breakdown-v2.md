# Epic Breakdown — Supervisi Digital v2

**Spec:** `docs/prd/2026-11-25-prd-supervisi-digital-v2.md`
**Status:** Draft, menunggu review
**Prinsip pemecahan:** setiap epic menghasilkan perangkat lunak yang berjalan dan dapat diuji sendiri; epic yang tidak bisa berdiri sendiri digabung atau diberi dependency eksplisit.

---

## 1. Peta Epic

```
E0 Fondasi & Kontrak  ──►  E1 Auth/Identitas  ──►  E2 Organisasi & Master Data
                                    │                        │
                                    ▼                        ▼
                             E3 Penjadwalan  ──►  E4 Submisi Berkas  ──►  E5 Penilaian
                                                                  │
                                                                  ▼
                                                        E6 Pelaporan (PDF/XLSX)
                                    ┌─────────────────────────────┘
                                    ▼
E7 Storage Lifecycle & Retensi  ──►  E8 SPA Shell & Design System  ──►  E9 Migrasi Data & Cutover
```

| Epic | Nama | Dependensi | Plan file | Status plan |
|---|---|---|---|---|
| E0 | Fondasi & Kontrak | — | `2026-11-25-v2-foundation-auth-storage.md` | **siap dieksekusi** |
| E1 | Auth, Undangan, Identitas | E0 | idem (digabung) | **siap dieksekusi** |
| E2 | Organisasi & Master Data | E1 | `2026-11-27-e2-organisasi-master-data.md` (inti); `2026-11-27-e2b-import-ekspor.md` | **inti selesai (`942e9a6`)**; **E2b selesai** (`19e0758` users route, `7ea83dd` ekspor, `b6b1666` impor pengguna, `ca1456c` impor jadwal+skor, `c18c5b3` serve.go wiring) |
| E3 | Penjadwalan | E2 | `TBD` (arsitektur di plan E3–E9) | **siap ditulis** |
| E4 | Submisi Berkas | E3 | `TBD` (arsitektur di plan E3–E9) | menunggu E3 + perbaikan tenancy |
| E5 | Penilaian | E4 | `TBD` | belum ditulis |
| E6 | Pelaporan | E5 | `TBD` | belum ditulis |
| E7 | Storage Lifecycle & Retensi | E6 | primitif di plan E0/E1; lifecycle penuh `TBD` | menunggu E6 |
| E8 | SPA Shell & Design System | E2 (E8a), epic backend (E8b) | `TBD` (pakai skill `frontend-design`); dipecah E8a/b/c | **E8a selesai** (`fa36304`); E8b/E8c ⬜ |
| E9 | Migrasi Data & Cutover | E2–E8 | `TBD` | belum ditulis |

Alasan plan per-epic ditulis bergiliran (bukan semua di muka): detail task untuk E3–E9 bergantung pada skema & kontrak yang dihasilkan epic sebelumnya. Menulis task-level sekarang berarti menulis tebakan.

**Namun arsitektur dan urutan E3–E9 sudah ditulis:** `2026-11-27-e3-e9-architecture-plan.md`. Dokumen itu menetapkan deliverable, blocker terverifikasi dari kode, keputusan yang harus diambil sebelum tiap epic, dan pembagian E8 menjadi E8a/b/c. Detail task per epic tetap ditulis saat epic itu mulai.

---

## 2. Definisi Epic

### E0 — Fondasi & Kontrak
**Deliverable:** monorepo `supervisi-digital-v2` (api + web + deploy), CI, server Go dengan `/healthz` `/readyz` `/metrics`, migrasi skema v2, OpenAPI 3.1 + generator tipe TS, adapter storage S3-compatible, audit log, Dockerfile multi-stage.
**Acceptance:** `docker compose up` jalan; `go test ./...` hijau; `tsc --noEmit` hijau pada tipe hasil generate; image ≤ 40 MB; RSS idle ≤ 60 MB; `storage` adapter lulus test presigned PUT/GET terhadap RustFS/R2.
**PRD:** §4.1–4.6, K2, K4.

### E1 — Auth, Undangan, Identitas
**Deliverable:** login email+password, Google OAuth identity-only, session server-side, CSRF, rate limit, undangan signed token (buat/cabut/kirim ulang/terima), otorisasi per resource, tanpa kolom token Drive.
**Acceptance:** US-01, US-02, US-09 AC terpenuhi; test negatif antar-role & antar-sekolah hijau; tidak ada `google_refresh_token` di skema.
**PRD:** §2.2 US-01/02/09, §4.5.

### E2 — Organisasi & Master Data
**Deliverable:** CRUD sekolah, CRUD pengguna, import CSV/XLSX (laporan per baris, idempoten, >500 baris via job), export XLSX pengguna/sekolah dengan kolom identik v1.
**Acceptance:** US-03 AC; 30 file contoh v1 dijadikan golden test; jumlah baris & agregat hasil import sama dengan v1.
**PRD:** US-03, `docs/06-import-export.md`.

### E3 — Penjadwalan
**Deliverable:** CRUD jadwal, state machine `draft→scheduled→conducted→evaluated→closed`, validasi membership, unique `(supervisor,tanggal,judul)`, import jadwal, import skor, filter shareable.
**Acceptance:** US-04 AC; transisi ilegal 409; import template v1 kompatibel.
**PRD:** US-04, `docs/04-alur-kerja.md`.

### E4 — Submisi Berkas
**Deliverable:** link video tervalidasi (tanpa byte), dokumen via presigned PUT (3/kategori, 5 MB, 15 MB/jadwal), dedupe SHA-256 per sekolah, kuota sekolah, status unggah tanpa polling agresif.
**Acceptance:** US-05 AC; uji race dedupe; 413 saat kuota/ukuran lewat.
**PRD:** US-05, §4.3.

### E5 — Penilaian
**Deliverable:** 3 instrumen (RPP 1–4, Pembelajaran Ya/Tidak, Asesmen 1–4), rumus & predikat identik v1, catatan naratif + rekomendasi, audit perubahan setelah `evaluated`.
**Acceptance:** US-06 AC; tabel kasus batas predikat hijau; golden test skor dari 10 jadwal v1.
**PRD:** US-06, `docs/rubrik.md`.

### E6 — Pelaporan
**Deliverable:** PDF per jadwal (≤ 3 s p95) dengan catatan naratif, XLSX per jadwal & rekap, unduhan oleh guru/supervisor dengan validasi kepemilikan.
**Acceptance:** US-07 AC; snapshot field v1 vs v2 sign-off.
**PRD:** US-07, `docs/07-output-hasil-supervisi.md`.

### E7 — Storage Lifecycle & Retensi
**Deliverable:** job harian (purge trash 30 hari, hapus yatim 7 hari, tandai/purge biner lewat `RETENTION_FILE_DAYS` default 730), lifecycle prefix `arsip/`, dashboard storage admin, metrik `storage_bytes_per_schedule` & `storage_bytes_per_school`.
**Acceptance:** US-08 AC; K5, K6; uji dengan storage fake + uji satu putaran di staging.
**PRD:** US-08, §4.3.

### E8 — SPA Shell & Design System
**Deliverable:** SPA Preact 11 + TanStack Router/Query, design token & komponen dasar (button, input, table, dialog, toast, empty state), layout per role, alur login/undangan, halaman admin/supervisor/guru bertahap; TS 7 type-check; bundle ≤ 150 KB gzip.
**Acceptance:** K3, US-10; Lighthouse a11y ≥ 95; semua alur mobile 360 px.
**Wajib:** jalankan skill `frontend-design` sebelum menulis UI (arah visual, tipografi, layout), bukan meniru default dashboard admin.
**PRD:** §2.2 US-10, §4.1.

### E9 — Migrasi Data & Cutover
**Deliverable:** tool migrasi skema v1→v2 (UUID dipertahankan), tool migrasi berkas Drive→S3 dengan persetujuan pemilik (read-only), laporan rekonsiliasi, runbook cutover & rollback, drill restore.
**Acceptance:** 100% baris DB v1 termigrasi & tervalidasi; ≥ 90% berkas termigrasi atau ditandai `legacy_link`; rollback diuji < 30 menit.
**PRD:** §5.2, §5.3.

---

## 3. Urutan Eksekusi yang Disarankan

1. **E0+E1** (plan tersedia) → API dapat dipakai & diuji, kontrak stabil.
2. **E8 shell** paralel setelah kontrak auth stabil (pakai `frontend-design`).
3. **E2** → **E3** → **E4** (+E7 primitif) → **E5** → **E6**.
4. **E7 penuh** dan **E9** setelah semua fitur stabil; cutover di jendela antar-semester.

## 4. Gate Kualitas per Epic

- Test wajib hijau di CI (`go test`, `tsc --noEmit`, `vite build`).
- Contract test endpoint baru wajib ada sebelum merge.
- Setiap epic menambah entri di `docs/` (operasional) dan, bila mengubah keputusan teknis, ADR di `docs/adr/`.
- Tidak ada merge tanpa review; rollback path ditulis di deskripsi PR bila epic menyentuh deploy/migrasi.
