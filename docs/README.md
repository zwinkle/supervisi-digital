# Dokumentasi Aplikasi Supervisi Digital

> Dokumen teknis & fungsional aplikasi **Supervisi Digital** — sistem supervisi pembelajaran
> (observasi kelas, penilaian perangkat pembelajaran, dan pelaporan hasil supervisi)
> berbasis **Laravel 12 + PostgreSQL + Google Drive**.

---

## 📖 Daftar Isi

| # | Dokumen | Isi |
|---|---------|-----|
| 01 | [Peran Admin](./01-role-admin.md) | Semua yang bisa dilakukan admin, menu & alur kerjanya |
| 02 | [Peran Guru](./02-role-guru.md) | Semua yang bisa dilakukan guru, menu & alur kerjanya |
| 03 | [Peran Kepala Sekolah / Supervisor](./03-role-supervisor.md) | Semua yang bisa dilakukan supervisor, menu & alur kerjanya |
| 04 | [Alur Kerja Antar Role](./04-alur-kerja.md) | Di menu mana role bertemu, siapa menilai/mencatat/mengisi form, urutan lengkap 1 siklus supervisi |
| 05 | [Struktur Data & Relasi](./05-struktur-data.md) | Skema database, relasi antar tabel, cara menambah guru/sekolah |
| 06 | [Import & Export Data](./06-import-export.md) | Format Excel/CSV, apa yang sudah ada & yang bisa ditambahkan |
| 07 | [Output Hasil Supervisi](./07-output-hasil-supervisi.md) | Bentuk keluaran: PDF, Excel, data tersimpan di database |
| 08 | [Akun, Sesi & Token](./08-akun-sesi-token.md) | Login, session, token Google OAuth, menu profil |
| 09 | [Routing & Endpoint](./09-routing-endpoint.md) | Daftar lengkap URL, metode HTTP, middleware, dan hak akses |
| 10 | [Deploy & Restore Backup](./10-deploy-restore.md) | Build image dari source, restore dump DB & storage, rollback, backup berkala |
| 11 | [Reverse Proxy & SSL](./11-reverse-proxy-ssl.md) | Nginx host + Certbot: domain + HTTPS di depan container app |
| 10 | [Deploy & Restore Backup](./10-deploy-restore.md) | Build image dari source, restore dump DB & storage, rollback, backup berkala |

---

## 🧭 Gambaran Singkat Sistem

```
┌────────────────────────────────────────────────────────────────────┐
│                        SUPERVISI DIGITAL                           │
│                                                                    │
│   ┌──────────┐    ┌────────────────────┐    ┌──────────────────┐   │
│   │  ADMIN   │    │  SUPERVISOR        │    │  GURU            │   │
│   │ (is_admin)│   │  (kepala sekolah)  │    │  (mapel/kelas)   │   │
│   └────┬─────┘    └─────────┬──────────┘    └────────┬─────────┘   │
│        │                    │                        │            │
│        │   Kelola user,     │  Buat jadwal,          │  Upload     │
│        │   sekolah, undang- │  nilai RPP/Pembela-    │  RPP, video,│
│        │   an (email)       │  jaran/Asesmen,        │  asesmen,   │
│        │                    │  export PDF/Excel      │  administrasi│
│        │                    │                        │  via Drive  │
│        └────────────────────┴──────────┬─────────────┘             │
│                                        │                           │
│                        Google Drive (berkas supervisi)             │
│                        PostgreSQL (data & nilai)                   │
└────────────────────────────────────────────────────────────────────┘
```

### Tiga Peran (Role)

Peran ditentukan dari 2 tempat:

| Peran | Penanda di database | Cara diberi |
|-------|--------------------|-------------|
| **Admin** | `users.is_admin = true` | Dibuat manual oleh admin lain, atau via undangan role `admin` |
| **Supervisor** (kepala sekolah / pengawas) | baris pivot `school_user` dengan `role = 'supervisor'` | Dibuat manual / undangan role `supervisor`; **bisa menangani banyak sekolah** |
| **Guru** | baris pivot `school_user` dengan `role = 'teacher'` | Dibuat manual / undangan role `teacher`; **terikat 1 sekolah induk** |

> 💡 Satu akun bisa punya lebih dari satu peran (misalnya guru yang juga supervisor
> di sekolahnya sendiri). Menu sidebar otomatis menampilkan menu gabungan.

### Ringkasan Kemampuan per Peran

| Kemampuan | Admin | Supervisor | Guru |
|-----------|:-----:|:----------:|:----:|
| Dashboard | ✅ | ✅ | ✅ |
| Kelola pengguna (tambah/edit/aktif/nonaktif/hapus) | ✅ | – (lihat saja) | – |
| Kelola sekolah | ✅ | – | – |
| Buat & kelola undangan email | ✅ | ✅ (guru di sekolahnya) | – |
| CRUD jadwal supervisi | – | ✅ | – |
| Import massal (pengguna/jadwal/nilai) | ✅ (pengguna) | ✅ (jadwal & nilai) | – |
| Export Excel (rekap, daftar) | ✅ | ✅ | – |
| Isi penilaian (RPP/Pembelajaran/Asesmen) | – | ✅ | – |
| Unggah berkas supervisi ke Google Drive | – | ✅ (hasil evaluasi) | ✅ (RPP/video/dll) |
| Unduh hasil supervisi (PDF) | – | ✅ | ✅ |
| Kelola akun sendiri (profil, tautan Google) | ✅ | ✅ | ✅ |

---

## 🚀 Menjalankan

```bash
# prasyarat: Docker (image supervisi-digital-app), PostgreSQL, env di .env
docker compose build app
php artisan migrate          # jalankan migrasi database
php artisan storage:link     # symlink storage/public untuk file hasil supervisi
php artisan serve            # atau expose lewat web server
```

---

📌 Setiap dokumen ditulis berdasarkan kode sumber (`routes/web.php`, controller, model,
dan migrasi) — bukan perkiraan. Jika kode berubah, perbarui dokumen ini.
