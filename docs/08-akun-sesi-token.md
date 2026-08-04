# Akun, Sesi & Token

Cara login, cara sesi berjalan, token Google OAuth & Drive, dan menu akun/profil.

---

## 1. Login

Ada **dua jalur masuk**:

### A. Email + Password
- `GET /login` (form) → `POST /login` (proses)
- Dibatasi **`throttle:5,1`** — maksimal 5 percobaan gagal per menit per IP.
  Setelah itu HTTP **429** (Too Many Requests) dengan pesan ramah.
- Form punya proteksi CSRF (`_token`) otomatis oleh Laravel.

### B. Google OAuth
- `GET /auth/google/redirect` → alihkan ke Google → `GET /auth/google/callback`
- Jika email Google cocok dengan email terdaftar → masuk & **token Google ditautkan**
  ke akun (dipakai untuk akses Drive).
- Jika email belum terdaftar → pengguna diarahkan ke alur kelengkapan profil
  (`/profile/complete`) atau undangan (sistem ini **tidak mengizinkan registrasi mandiri**
  — semua akun dibuat oleh admin/supervisor via undangan atau form admin).

### Logout
- `POST /logout` (form, CSRF) — session dihapus, cookie login dibersihkan.

---

## 2. Sesi (Session)

| Aspek | Nilai |
|-------|-------|
| Driver | database (`sessions` table) — server default |
| Cookie | `session` (Laravel), `XSRF-TOKEN` |
| Umur sesi | default Laravel (120 menit) |
| Regenerasi | dilakukan saat login (anti session fixation) |
| Keamanan produksi | set `SESSION_SECURE_COOKIE=true` di `.env` jika HTTPS (sudah dicatat di `.env.example`) |
| Remember me | didukung `remember_token` (cookie permanen, di-hash) |

---

## 3. Token Google (Inti Integrasi Drive)

### Apa yang disimpan di `users`
| Kolom | Isi |
|-------|-----|
| `google_id` | ID akun Google (unik) |
| `google_email` | email Google |
| `google_access_token` | token akses sementara (Drive API) |
| `google_refresh_token` | token refresh (umur panjang) |
| `google_token_expires_at` | waktu kedaluwarsa access token |

### Bagaimana token dipakai (`GoogleDriveService`)
1. **Sebelum panggil Google Drive**, sistem cek `google_token_expires_at`.
2. Jika **expired** → pakai `refresh_token` untuk mendapatkan access token baru,
   lalu **simpan kembali** (dedupe — tidak ada panggilan ganda saat bersamaan).
3. Jika **tidak ada refresh token** → arahkan user ke `route('profile.index')`
   untuk menautkan Google ulang (middleware `requires_google_linked`).

### Fitur yang WAJIB punya token Google
| Role | Fitur |
|------|-------|
| Guru | halaman `Jadwal Saya` & `Submit` (upload RPP/video/asesmen/administrasi) |
| Supervisor | **seluruh area supervisor** (dashboard, jadwal, penilaian, undangan) |

Tanpa token → redirect ke **Profil** dengan pesan "tautkan akun Google".

---

## 4. Menu Akun / Profil (`/profile`)

Halaman **Profil** (semua role):

| Bagian | Isi |
|--------|-----|
| Data diri | nama, email, NIP (guru), jenis guru, mapel/kelas, avatar |
| Peran saya | daftar peran & sekolah (admin / supervisor di sekolah X / guru di sekolah Y) |
| **Tautan Google** | status: terhubung (email Google) / belum. Tombol **Putuskan Tautan** |
| Keamanan | tombol **Keluar** (logout) |

### Putuskan Tautan Google
- `POST /profile/disconnect-google` → menghapus `google_id/email/token` dari akun.
- Efek: fitur yang butuh Google berhenti berfungsi sampai menautkan ulang.

### Kelengkapan Profil (user baru)
- `GET /profile/complete` → wajib bagi pengguna baru (hasil undangan/login Google)
  yang datanya belum lengkap: NIP, tipe guru (`subject`/`class`), mapel/kelas, sekolah.
- `POST /profile/complete` → simpan.

---

## 5. Keamanan Sesi & Token (Checklist Operasional)

| Item | Status |
|------|--------|
| Brute-force login | ✅ throttle 5/menit |
| CSRF semua form | ✅ token otomatis Laravel |
| XSS | ✅ helper `esc()` untuk output pengguna, `rel="noopener noreferrer"` pada link luar |
| Session cookie secure (HTTPS) | ⚠️ **aktifkan `SESSION_SECURE_COOKIE=true` di produksi** |
| `APP_DEBUG` | ⚠️ **set `false` di produksi** (route `/debug/*` hanya aktif saat `APP_ENV=local`) |
| Reset password | 🟡 tabel siap, UI belum tersedia — pengguna yang lupa password bisa minta admin reset via edit user |
| Token Drive | ✅ refresh otomatis + disimpan ulang (tidak ada token bocor di log; log hanya menyimpan error message) |

---

## 6. Alur "Koneksi Google Hilang / Token Kedaluwarsa"

```
Guru/Supervisor buka fitur yang butuh Google
        │
        ▼
middleware requires_google_linked cek users.google_access_token
        │
        ├─ ada → lanjut (service akan refresh otomatis jika expired)
        └─ tidak ada → redirect ke /profile dengan pesan:
                        "Tautkan akun Google untuk melanjutkan"
                           │
                           ▼
              user klik tautan Google → callback → token tersimpan → kembali ke fitur
```
