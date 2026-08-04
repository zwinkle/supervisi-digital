# Struktur Data & Relasi Database

Skema dibuat dari migrasi Laravel (`database/migrations/`), **PostgreSQL** sebagai database.
Berikut diagram relasi, penjelasan per tabel, dan cara penambahan data.

---

## 1. Diagram Relasi (ERD Teks)

```
users 1───N school_user N───1 schools
users 1───N schedules N───1 schools
users 1───N evaluations
users 1───N submissions
users 1───N files (owner)
users 1───N invitations (invited_by)

schedules 1───1 submissions (schedule_id, teacher_id unik)
schedules 1───N evaluations (type: rpp|pembelajaran|asesmen)
schedules 1───N files (schedule_id — berkas hasil evaluasi)

submissions 1───N submission_documents N───1 files
submissions 1───1 files (video_file_id)

files 1───1 google_file_id (unik di Drive)
```

---

## 2. Daftar Tabel & Kolom Penting

### `users` — pengguna (semua role)
| Kolom | Tipe | Keterangan |
|-------|------|------------|
| `id` | bigint PK | |
| `uuid` | uuid unik | **route key** (URL memakai uuid, bukan id) |
| `name`, `email` (unik), `password` | | kredensial login |
| `is_admin` | boolean | penanda role admin |
| `is_active` | boolean | nonaktif = tidak bisa login |
| `nip` | string | NIP guru |
| `teacher_type` | string | `subject` (guru mapel) / `class` (guru kelas) |
| `subject`, `class_name` | string | mapel / kelas (sesuai tipe) |
| `avatar` | string | foto profil (URL Google) |
| `google_id`, `google_email` | string | identitas Google OAuth |
| `google_access_token`, `google_refresh_token`, `google_token_expires_at` | text/timestamp | **token Google Drive** (lihat [akun & token](./08-akun-sesi-token.md)) |
| `email_verified_at`, `remember_token`, timestamps | | standar Laravel |

### `schools` — sekolah
`id`, `uuid`, `name`, timestamps.

### `school_user` — **pivot role** (relasi users ↔ schools)
| Kolom | Keterangan |
|-------|------------|
| `school_id`, `user_id` | FK |
| `role` | **`teacher`** atau **`supervisor`** |
| unik `(school_id, user_id, role)` | 1 user bisa guru di sekolah A & supervisor di sekolah B |

> 💡 **Ini kunci konsep role:** peran guru/supervisor BUKAN kolom di users,
> melainkan baris di pivot. Admin = kolom `is_admin`.

### `schedules` — jadwal supervisi
| Kolom | Keterangan |
|-------|------------|
| `uuid` (unik) | route key |
| `school_id`, `supervisor_id`, `teacher_id` | FK (users/schools) |
| `date` | tanggal supervisi |
| `title`, `class_name` | judul & kelas |
| `conducted_at` | waktu ditandai dilaksanakan |
| `evaluated_at` | **otomatis terisi** saat semua nilai + berkas lengkap |
| `evaluation_method` | `manual` / `upload` |
| `uploaded_evaluation_file` | path file hasil evaluasi (metode upload) |
| `manual_rpp_score`, `manual_pembelajaran_score`, `manual_asesmen_score` | skor manual (metode manual) |
| unik `(supervisor_id, date, title)` | anti jadwal kembar |
| **index** `teacher_id`, `(school_id, date)` | percepat query dashboard guru & daftar |

### `files` — berkas di Google Drive
`id`, `owner_user_id`, `schedule_id` (nullable), `google_file_id` (unik),
`name`, `mime`, `web_view_link`, `web_content_link`, `folder_id`, `extra` (JSON: ukuran, durasi video).
**index:** `schedule_id`, `owner_user_id`.

### `submissions` — submisi guru per jadwal
`id`, `schedule_id`, `teacher_id`, `video_file_id` (FK files), `submitted_at`.
unik `(schedule_id, teacher_id)` — **1 jadwal = 1 submisi guru**.

### `submission_documents` — dokumen per kategori
`id`, `submission_id`, `file_id`, `category` (`rpp` | `asesmen` | `administrasi`).
**index:** `submission_id`, `category`.

### `evaluations` — nilai supervisor
| Kolom | Keterangan |
|-------|------------|
| `schedule_id`, `teacher_id` | FK |
| `type` | `rpp` / `pembelajaran` / `asesmen` |
| `breakdown` | JSON: `{ "A1.a1_1": 4, ... }` — skor per item |
| `total_score` | decimal 0–100 |
| `category` | `Kurang` / `Cukup` / `Baik` / `Sangat Baik` |
| unik `(schedule_id, teacher_id, type)` | 1 penilaian per jenis per jadwal |

### `invitations` — undangan
`id`, `uuid`, `email`, `role` (`admin`/`supervisor`/`teacher`), `school_ids` (JSON),
`teacher_type`, `token` (unik), `invited_by`, `expires_at`, `used_at`.
**index:** `used_at`.

### Tabel pendukung standar Laravel
`cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `sessions`,
`password_reset_tokens` — dipakai framework; `password_reset_tokens` saat ini kosong
(fitur reset password belum diaktifkan di UI).

### Tabel yang SUDAH DIHAPUS (migrasi cleanup `2026_04_27_000001`)
- ~~`notes`~~ — 0 baris & tidak dipakai
- ~~`activity_logs`~~ — 0 baris & tidak dipakai
- Kolom mati: ~~`schedules.description`~~, ~~`submissions.asesmen_file_id`~~, ~~`submissions.administrasi_file_id`~~

> ⚠️ Spatie permission (`roles`, `permissions`, `model_has_*`) ada di skema tapi **kosong
> dan tidak dipakai** — sengaja dipertahankan (scaffold standar, tanpa beban).

---

## 3. Bagaimana Menambah Guru Baru

**Opsi A — Undangan email (disarankan):**
1. `admin/invitations/create` atau `supervisor/invitations/create` → email + role `teacher`
   + sekolah + tipe guru (mapel/kelas).
2. Sistem buat `invitations` (token, expires) + kirim link signed.
3. Penerima isi nama & password → sistem membuat `users` + pivot
   `school_user(role='teacher', sekolah induk)` + set `teacher_type/subject/class_name`.
   Undangan ditandai `used_at` (sekali pakai).

**Opsi B — Buat manual oleh admin:**
`admin/users/create` → isi data + pilih sekolah & tipe guru → `users` + pivot dibuat langsung.

**Efek pada relasi (Opsi A & B sama):**
```
users(id)  ── school_user(user_id, school_id, role='teacher') ── schools(id)
users.teacher_type, subject/class_name  → profil guru di laporan
```

---

## 4. Bagaimana Menambah Sekolah Baru

1. `admin/schools/create` → isi nama → baris `schools` dibuat.
2. **Hubungkan supervisor:** edit user supervisor (`admin/users/{user}/edit`) → centang
   sekolah baru → pivot `school_user(role='supervisor')`. (Atau undangan role supervisor
   dengan `school_ids` berisi sekolah baru.)
3. **Hubungkan guru:** edit user guru atau undang guru ke sekolah itu.
4. Setelah terhubung, supervisor otomatis melihat sekolah baru di form jadwal,
   dan Data Guru menampilkan guru-guru sekolah itu.

```
schools(id=5) ── school_user(role='supervisor', user_id=3) ── users(3)   → bisa buat jadwal sekolah 5
schools(id=5) ── school_user(role='teacher', user_id=7)    ── users(7)   → muncul di daftar guru sekolah 5
```

---

## 5. Alur Data Satu Siklus (contoh nilai nyata)

```
schools: SD Negeri 1
users: Supervisor Budi (id=3, supervisor di SDN1), Guru Siti (id=7, teacher di SDN1)

schedules: { id=24, uuid=..., school_id=SDN1, supervisor_id=3, teacher_id=7,
             date='2026-04-10', title='Supervisi Semester 2', class_name='6A' }

submissions: { schedule_id=24, teacher_id=7, video_file_id=99 }
submission_documents: { submission_id=24, file_id=98, category='rpp' },
                       { submission_id=24, file_id=100, category='asesmen' }
files: { id=99, google_file_id='1xYz...', name='video.mp4', extra={durationMillis,...} }

evaluations: { schedule_id=24, teacher_id=7, type='rpp',
               breakdown={A1.a1_1:4, B1.b1_1:3, ...}, total_score=87.5, category='Baik' }
             { type='pembelajaran', ... total_score=90, category='Sangat Baik' }
             { type='asesmen', ... }

schedules.evaluated_at = 2026-04-12 09:00   ← otomatis setelah 3 nilai + berkas lengkap
schedules.evaluation_method='manual', manual_rpp_score=87.5 (jika metode manual)
```

---

## 6. Aturan Cascade Delete (Perilaku Menghapus)

| Hapus | Akibat |
|-------|--------|
| `schools` | jadwal & pivot sekolah ikut terhapus (cascade) |
| `users` | pivot, submisi, nilai, file miliknya ikut terhapus (cascade) |
| `schedules` | submisi, nilai, dokumen ikut terhapus; `files.schedule_id` jadi NULL (nullOnDelete) |
| `files` | dokumen submisi yang menunjuknya ikut terhapus |
