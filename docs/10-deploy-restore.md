# Deploy (Build dari Source) & Restore Backup Produksi

Panduan ini **teruji end-to-end**: image dibuild fresh dari source, dump produksi
direstore, storage tar direstore, aplikasi hidup dengan data asli.

---

## 1. Build Image dari Source (bukan deploy source langsung)

Build otomatis berjalan **3 tahap** (multi-stage):
1. `composer:2.7` → `composer install --no-dev` (vendor diproduksi di sini)
2. `node:22-alpine` → `npm ci` + `npm run build` (aset Vite/Tailwind)
3. `php:8.4-fpm-alpine` → image final: nginx + php-fpm (www-data) + supervisord

```bash
cd ~/BACKUP_VPS/bluezers/supervisi-digital
docker build -t supervisi-digital-app:latest .
# deploy pertama kali disarankan tanpa cache (ambil dependency versi terbaru):
# docker build --no-cache -t supervisi-digital-app:latest .
```

Yang **tidak ikut** ke image (`.dockerignore`): `.env*` (rahasia), `vendor/`,
`node_modules/`, `storage/*` data, `docs/`, tes, git. Tidak ada secret di image.

> Hasil uji: build sukses; export Excel (maatwebsite/excel) dan seluruh fitur
> terbaru aktif di image hasil build. Image sudah berisi migrasi baru
> (`2026_04_27_000001`) dan akan dijalankan otomatis saat container start.

---

## 2. Siapkan `.env` Produksi

Salin dari backup **tanpa mengubah `APP_KEY`** (agar sesi/token lama tetap valid):

```bash
cp ~/BACKUP_SUPDIG/.env.production.backup .env
```

Lalu sesuaikan di `.env`:
| Baris | Nilai | Keterangan |
|-------|-------|------------|
| `APP_ENV` | `production` | backup lama masih `local` |
| `APP_DEBUG` | `false` | backup lama masih `true` (bocor stack trace) |
| `DB_HOST` | `postgres` | **nama service** di docker-compose (bukan `127.0.0.1`) |
| `DB_DATABASE` | `sup_dig` | harus sama dengan compose |
| `DB_USERNAME` / `DB_PASSWORD` | sesuai backup | compose memakainya untuk membuat DB Postgres |
| `APP_KEY` | **biarkan** (dari backup) | jangan regenerate |
| `SESSION_SECURE_COOKIE` | `true` | (php.ini juga memaksa secure cookie) |
| `APP_URL` | `https://supervisi.rendratriana.my.id` | dari backup, biarkan |
| `GOOGLE_CLIENT_ID/SECRET` | dari backup | biarkan |

---

## 3. Restore Database (dump produksi)

Backup: `~/BACKUP_SUPDIG/supervisi_20260426_001013.dump`
(format pg_dump custom, PostgreSQL 16, db `sup_dig` — 22 user, 23 jadwal, 4 sekolah).

Urutan penting: **restore dulu DB, baru start app** (app menjalankan
`migrate --force` otomatis saat start dan hanya menambah migrasi yang belum ada):

```bash
cd ~/BACKUP_VPS/bluezers/supervisi-digital

# 1) Jalankan hanya database (volume baru → DB kosong)
docker compose up -d postgres

# 2) Tunggu healthy, lalu restore
docker compose exec -T postgres pg_restore \
  --clean --if-exists \
  -U postgres -d sup_dig \
  < ~/BACKUP_SUPDIG/supervisi_20260426_001013.dump

# 3) Verifikasi
docker compose exec postgres psql -U postgres -d sup_dig \
  -c "SELECT count(*) FROM users; SELECT count(*) FROM schedules;"
```

Catatan:
- `--clean --if-exists` aman di DB kosong (tidak ada error fatal).
- Jika muncul pesan `already exists`/`does not exist, skipping` itu normal.
- Migrasi baru (`2026_04_27_000001`) belum ada di dump → dijalankan oleh
  entrypoint app saat start (drop tabel mati + tambah index; **tidak menyentuh
  data**).

---

## 4. Restore Storage (file unggahan)

Backup: `~/BACKUP_SUPDIG/storage_20260426.tar.gz`
(isi: `storage/app/public/evaluation_files/*.docx`).

Volume `storage_data` (compose) ter-mount di `/var/www/html/storage/app`, jadi
tar perlu di-*strip* 2 level (`storage/app/`) dan diberi pemilik `www-data` (uid 82):

```bash
# Jalankan SEKALI sebelum `docker compose up -d app` (volume dibuat otomatis)
docker run --rm \
  -v ~/BACKUP_SUPDIG:/src:ro \
  -v supervisi-digital_storage_data:/dst \
  alpine sh -c "tar -xzf /src/storage_20260426.tar.gz --strip-components=2 -C /dst \
    && chown -R 82:82 /dst \
    && ls -R /dst"

# Jika volume belum pernah dibuat sama sekali, buat dulu:
# docker volume create supervisi-digital_storage_data
```

Nama volume persis: `supervisi-digital_storage_data` (prefix = nama folder repo
+ nama volume di compose). Cek dengan `docker volume ls`.

---

## 5. Start Aplikasi

```bash
docker compose up -d --build app
# atau tanpa rebuild ulang (image sudah di-build di langkah 1):
# docker compose up -d app
```

Entrypoint otomatis: tunggu Postgres → `php artisan migrate --force` →
`config/route/view/event:cache` → `storage:link` → jalankan nginx + php-fpm.

Verifikasi:
```bash
curl -s http://localhost:8080/up        # → {"status":"ok"}
docker compose logs app                 # cek tidak ada error
```

---

## 6. Rollback (bila perlu)

```bash
docker compose down
# Kembalikan image lama:
# docker compose up -d app   (image lama masih ada sebagai :latest lama)
# Data tidak hilang: tersimpan di volume postgres_data & storage_data.
```

---

## 7. Backup Berkala (untuk dipakai lain kali)

```bash
docker compose exec postgres pg_dump -U postgres -d sup_dig -F c -f /tmp/sup_dig.dump
docker compose cp postgres:/tmp/sup_dig.dump ~/BACKUP_SUPDIG/supervisi_$(date +%Y%m%d).dump
docker run --rm -v supervisi-digital_storage_data:/data -v ~/BACKUP_SUPDIG:/out \
  alpine tar -czf /out/storage_$(date +%Y%m%d).tar.gz -C /data .
```

---

## Catatan Operasional

- `opcache.validate_timestamps=0` + `config:cache` → setiap deploy **container
  baru** otomatis memuat kode/config baru (tidak perlu flush manual).
- `session.cookie_secure=1` → wajib HTTPS di depan (reverse proxy), kalau tidak
  sesi tidak tersimpan di browser.
- `client_max_body_size 512M` → unggahan file besar aman.
- Satu instance app = aman untuk `migrate --force` otomatis di setiap start
  (migrasi idempoten; hanya yang belum ada yang dijalankan).
