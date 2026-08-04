# Routing & Endpoint — Daftar Lengkap

Semua route aplikasi (dari `routes/web.php`), dikelompokkan per area, lengkap dengan
metode HTTP, nama route, dan middleware.

**Konvensi:**
- `{schedule}` / `{user}` / `{school}` / `{invitation}` → binding memakai **UUID** (kolom `uuid`)
- `{document}` → ID numerik (SubmissionDocument tidak punya UUID)
- `{type}` pada `evaluate/{type}` → `rpp` | `pembelajaran` | `asesmen` (selain itu 404)
- Semua route (kecuali login/undangan/docs) butuh **auth**
- Middleware peran: `is_admin` · `is_supervisor` · `is_teacher` · `requires_google_linked`

---

## 1. Publik (Tanpa Login)

| Metode | URL | Nama route | Keterangan |
|--------|-----|-----------|------------|
| GET | `/` | – | redirect ke `/login` |
| GET | `/login` | `login` | form login |
| POST | `/login` | `login.attempt` | proses login — `throttle:5,1` |
| POST | `/logout` | `logout` | keluar — `auth` |
| GET | `/auth/google/redirect` | `google.redirect` | mulai OAuth Google |
| GET | `/auth/google/callback` | `google.callback` | callback OAuth |
| GET | `/invites/accept` | `invites.accept.show` | form terima undangan — `signed` |
| POST | `/invites/accept` | `invites.accept.store` | proses — `signed`, `throttle:10,1` |
| GET | `/docs` | `docs.index` | halaman dokumentasi publik |
| GET | `/docs/privacy-policy` | `docs.privacy` | kebijakan privasi |
| GET | `/docs/terms-of-service` | `docs.terms` | syarat & ketentuan |

---

## 2. Area Login (Auth)

| Metode | URL | Nama route | Middleware |
|--------|-----|-----------|------------|
| GET | `/profile/complete` | `profile.complete.show` | auth |
| POST | `/profile/complete` | `profile.complete.store` | auth |
| GET | `/profile` | `profile.index` | auth |
| POST | `/profile/disconnect-google` | `profile.google.disconnect` | auth |

---

## 3. Admin (`is_admin`)

| Metode | URL | Nama route |
|--------|-----|-----------|
| GET | `/admin/dashboard` | `admin.dashboard` |
| GET | `/admin/users` | `admin.users.index` |
| GET | `/admin/users/create` | `admin.users.create` |
| POST | `/admin/users` | `admin.users.store` |
| GET | `/admin/users/{user}/edit` | `admin.users.edit` |
| POST | `/admin/users/{user}` | `admin.users.update` |
| POST | `/admin/users/{user}/deactivate` | `admin.users.deactivate` |
| POST | `/admin/users/{user}/activate` | `admin.users.activate` |
| DELETE | `/admin/users/{user}` | `admin.users.destroy` |
| GET | `/admin/users/import` | `admin.users.import` (form import bulk) |
| POST | `/admin/users/import` | `admin.users.import.process` |
| GET | `/admin/users/import-template` | `admin.users.import-template` (template CSV) |
| GET | `/admin/users/export` | `admin.users.export` (XLSX) |
| GET | `/admin/schools` | `admin.schools.index` |
| GET | `/admin/schools/create` | `admin.schools.create` |
| POST | `/admin/schools` | `admin.schools.store` |
| GET | `/admin/schools/{school}/edit` | `admin.schools.edit` |
| POST | `/admin/schools/{school}` | `admin.schools.update` |
| DELETE | `/admin/schools/{school}` | `admin.schools.destroy` |
| GET | `/admin/schools/export` | `admin.schools.export` (XLSX) |
| GET | `/admin/invitations` | `admin.invitations.index` |
| GET | `/admin/invitations/create` | `admin.invitations.create` |
| POST | `/admin/invitations` | `admin.invitations.store` |
| POST | `/admin/invitations/{invitation}/resend` | `admin.invitations.resend` |
| POST | `/admin/invitations/{invitation}/revoke` | `admin.invitations.revoke` |

---

## 4. Guru (`is_teacher`)

| Metode | URL | Nama route | Middleware tambahan |
|--------|-----|-----------|---------------------|
| GET | `/guru/dashboard` | `guru.dashboard` | – |
| GET | `/guru/schedules` | `guru.schedules` | – |
| GET | `/guru/schedules/{schedule}/export` | `guru.schedules.export` | – (PDF) |
| GET | `/guru/schedules/{schedule}/download-evaluation` | `guru.schedules.download-evaluation` | – (file hasil) |
| GET | `/guru/schedules/{schedule}/submit` | `guru.submissions.show` | `requires_google_linked` |
| POST | `/guru/schedules/{schedule}/submit` | `guru.submissions.store` | `requires_google_linked` |
| GET | `/guru/schedules/{schedule}/submit/status` | `guru.submissions.status` | `requires_google_linked` (polling) |
| DELETE | `/guru/schedules/{schedule}/submit/delete/{kind}` | `guru.submissions.delete` | – |
| DELETE | `/guru/schedules/{schedule}/submit/documents/{document}` | `guru.submissions.documents.destroy` | – |

---

## 5. Supervisor (`is_supervisor` + `requires_google_linked`)

| Metode | URL | Nama route |
|--------|-----|-----------|
| GET | `/supervisor/dashboard` | `supervisor.dashboard` |
| GET | `/supervisor/schedules` | `supervisor.schedules` |
| GET | `/supervisor/schedules/export-all` | `supervisor.schedules.export-all` (rekap XLSX) |
| GET | `/supervisor/schedules/import` | `supervisor.schedules.import` (form import jadwal) |
| POST | `/supervisor/schedules/import` | `supervisor.schedules.import.process` |
| GET | `/supervisor/schedules/import-template` | `supervisor.schedules.import-template` |
| GET | `/supervisor/schedules/import-scores` | `supervisor.schedules.import-scores` (form import skor) |
| POST | `/supervisor/schedules/import-scores` | `supervisor.schedules.import-scores.process` |
| GET | `/supervisor/schedules/import-scores-template` | `supervisor.schedules.import-scores-template` |
| GET | `/supervisor/schedules/create` | `supervisor.schedules.create` |
| POST | `/supervisor/schedules` | `supervisor.schedules.store` |
| GET | `/supervisor/schedules/{schedule}/edit` | `supervisor.schedules.edit` |
| POST | `/supervisor/schedules/{schedule}` | `supervisor.schedules.update` |
| DELETE | `/supervisor/schedules/{schedule}` | `supervisor.schedules.destroy` |
| GET | `/supervisor/schedules/{schedule}/export` | `supervisor.schedules.export` (PDF) |
| GET | `/supervisor/schedules/{schedule}/export-excel` | `supervisor.schedules.export-excel` (XLSX per jadwal) |
| POST | `/supervisor/schedules/{schedule}/conduct` | `supervisor.schedules.conduct` |
| GET | `/supervisor/schedules/{schedule}/assessment` | `supervisor.schedules.assessment` |
| POST | `/supervisor/schedules/{schedule}/upload-evaluation` | `supervisor.schedules.upload-evaluation` |
| GET | `/supervisor/schedules/{schedule}/download-evaluation` | `supervisor.schedules.download-evaluation` |
| POST | `/supervisor/schedules/{schedule}/update-method` | `supervisor.schedules.update-method` (AJAX) |
| GET | `/supervisor/schedules/{schedule}/files` | `supervisor.submissions.show` (lihat berkas guru, read-only) |
| GET | `/supervisor/schedules/{schedule}/files/status` | `supervisor.submissions.status` (polling) |
| GET | `/supervisor/schedules/{schedule}/evaluate/{type}` | `supervisor.evaluations.show` |
| POST | `/supervisor/schedules/{schedule}/evaluate/{type}` | `supervisor.evaluations.store` |
| GET | `/supervisor/users` | `supervisor.users.index` (daftar guru, read-only) |
| GET | `/supervisor/users/export` | `supervisor.users.export` (XLSX) |
| GET | `/supervisor/invitations` | `supervisor.invitations.index` |
| GET | `/supervisor/invitations/create` | `supervisor.invitations.create` |
| POST | `/supervisor/invitations` | `supervisor.invitations.store` |
| POST | `/supervisor/invitations/{invitation}/resend` | `supervisor.invitations.resend` |
| POST | `/supervisor/invitations/{invitation}/revoke` | `supervisor.invitations.revoke` |

> `{type}` pada evaluate = `rpp` | `pembelajaran` | `asesmen` (selain itu → 404).

---

## 6. Debug (HANYA `APP_ENV=local`)

| Metode | URL | Keterangan |
|--------|-----|-----------|
| GET | `/debug/google-config` | tampilkan URL redirect & scopes Google |
| POST | `/debug/create-sample-schedule` | buat jadwal contoh untuk user login |

⚠️ Tidak aktif di produksi.

---

## 7. Matriks Akses Cepat (URL → Role)

| URL prefix | Admin | Supervisor | Guru |
|------------|:-----:|:----------:|:----:|
| `/admin/*` | ✅ | ❌ | ❌ |
| `/supervisor/*` | ❌ | ✅ | ❌ |
| `/guru/*` | ❌ | ❌ | ✅ |
| `/profile*` | ✅ | ✅ | ✅ |
| `/login`, `/invites/*`, `/docs` | publik | publik | publik |

---

## 8. Catatan Middleware

| Middleware | Fungsi |
|------------|--------|
| `auth` | wajib login |
| `is_admin` | cek `users.is_admin` |
| `is_supervisor` | cek pivot `school_user.role='supervisor'` |
| `is_teacher` | cek pivot `school_user.role='teacher'` |
| `requires_google_linked` | cek `users.google_access_token`; redirect ke profil jika kosong |
| `signed` | validasi tanda tangan URL (undangan) |
| `throttle:5,1` | login: 5 percobaan/menit |
| `throttle:10,1` | accept undangan: 10 percobaan/menit |
| `verified` | tidak dipakai (email verification nonaktif) |
