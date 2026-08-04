# Peran Admin — Semua yang Bisa Dilakukan

**Admin** adalah peran pengelola sistem. Ditandai dengan `users.is_admin = true`.
Admin **tidak** membuat jadwal supervisi dan **tidak** menilai — itu wewenang supervisor.
Fokus admin: **pengguna, sekolah, dan undangan**.

---

## 1. Menu yang Tersedia (Sidebar Admin)

| Menu | Route | Isi halaman |
|------|-------|-------------|
| **Dashboard** | `GET /admin/dashboard` | Statistik: total pengguna, total sekolah, jumlah guru & supervisor, aktivitas terbaru (pengguna baru, sekolah baru, undangan terkirim) |
| **Pengguna** | `GET /admin/users` | Daftar semua pengguna (search, paginasi 10/20) |
| **Sekolah** | `GET /admin/schools` | Daftar sekolah + jumlah pengguna per sekolah |
| **Profil** | `GET /profile` | Akun sendiri (semua role punya) |

> Undangan admin ada di halaman `GET /admin/invitations` (menu akses cepat dari dashboard).

---

## 2. Kelola Pengguna (CRUD)

### 2.1 Membuat Pengguna Manual
- **Form:** `GET /admin/users/create` — simpan: `POST /admin/users`
- **Field yang diisi:** nama, email, password (min 8), peran (`admin`/`supervisor`/`teacher`),
  NIP (opsional), dan **sekolah + relasi** sesuai peran:
  - **Supervisor** → pilih **satu atau banyak sekolah** (dipivot dengan `role = 'supervisor'`)
  - **Guru** → pilih **satu sekolah induk** + tipe guru:
    - `subject` (guru mata pelajaran) → pilih **mata pelajaran**
    - `class` (guru kelas) → pilih **kelas**
  - **Admin** → cukup nama/email/password
- Email dibuat **unik** — menolak duplikat.

### 2.2 Mengedit Pengguna
- **Form:** `GET /admin/users/{user}/edit` — simpan: `POST /admin/users/{user}`
- Bisa mengubah nama, NIP, peran, sekolah/relasi, status aktif.

### 2.3 Menonaktifkan / Mengaktifkan
- `POST /admin/users/{user}/deactivate` → set `is_active = false`
- `POST /admin/users/{user}/activate` → set `is_active = true`
- ⚠️ Pengguna nonaktif **tidak bisa login** (dicek middleware auth).

### 2.4 Menghapus
- `DELETE /admin/users/{user}` → hapus permanen. Relasi di tabel lain
  (pivot `school_user`, `submissions`, `evaluations`, dll) ikut terhapus
  karena **cascade delete**.

---

## 3. Kelola Sekolah (CRUD)

| Aksi | Endpoint |
|------|----------|
| Daftar sekolah | `GET /admin/schools` |
| Form tambah | `GET /admin/schools/create` → `POST /admin/schools` |
| Form edit | `GET /admin/schools/{school}/edit` → `POST /admin/schools/{school}` |
| Hapus | `DELETE /admin/schools/{school}` |

- Hapus sekolah = menghapus juga jadwal & relasi yang menunjuk ke sekolah tersebut (cascade).
- Guru/supervisor **tidak** dihapus saat sekolah dihapus — hanya relasi pivotnya.

---

## 4. Undangan (Invitation) — Cara Paling Disarankan Menambah Anggota

Admin bisa mengundang orang **melalui email** (baik untuk guru maupun supervisor, bahkan admin):

1. **Form buat undangan:** `GET /admin/invitations/create` → `POST /admin/invitations`
   - Isi: email tujuan, peran (`admin`/`supervisor`/`teacher`), sekolah tujuan,
     nama (opsional), tipe guru (jika role guru), masa berlaku (opsional).
2. Sistem membuat **token acak unik** + **link signed** (ditandatangani URL, berlaku hingga
   `expires_at`).
3. Email undangan dikirim berisi link: `/invites/accept?signature=...`.
4. Penerima membuka link → mengisi **nama + password** (min 8) →
   `POST /invites/accept` (dibatasi `throttle:10,1`).
5. Akun langsung dibuat, **relasi sekolah & peran otomatis terpasang**, undangan
   ditandai `used_at` (atomik — tidak bisa dipakai dua kali walau dibuka paralel).

Aksi lain:
| Aksi | Endpoint | Keterangan |
|------|----------|------------|
| Daftar undangan | `GET /admin/invitations` | Filter status: pending/terpakai/kadaluarsa |
| Kirim ulang email | `POST /admin/invitations/{invitation}/resend` | Membuat link signed baru |
| Batalkan | `POST /admin/invitations/{invitation}/revoke` | Menandai kadaluarsa, link mati |

> 🔒 Keamanan undangan: token unik + URL signed + anti race-condition (`lockForUpdate`)
> + limit percobaan. Undangan yang sudah terpakai tidak bisa dipakai ulang.

---

## 5. Yang TIDAK Bisa Dilakukan Admin

- ❌ Membuat/mengedit/menghapus jadwal supervisi (khusus supervisor)
- ❌ Mengisi penilaian (khusus supervisor)
- ❌ Mengunggah berkas supervisi (khusus guru/supervisor)
- ❌ Melihat halaman guru (`/guru/*`) atau supervisor (`/supervisor/*`)
  → akses ditolak middleware (`is_admin`, `is_supervisor`, `is_teacher`).

---

## 6. Catatan Operasional

- Login dibatasi **5 percobaan per menit** (`throttle:5,1`) untuk mencegah brute-force.
- Admin yang terdaftar via undangan role `admin` otomatis mendapat `is_admin = true`.
- Halaman `/debug/*` **hanya aktif saat `APP_ENV=local`** — di produksi nonaktif.
