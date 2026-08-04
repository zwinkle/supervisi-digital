# Peran Kepala Sekolah / Supervisor — Semua yang Bisa Dilakukan

**Supervisor** (kepala sekolah / pengawas) adalah pelaksana supervisi. Ditandai dengan
baris pivot `school_user.role = 'supervisor'`. **Satu supervisor bisa menangani banyak
sekolah** — semua menu supervisor beroperasi di lingkup sekolah yang ditautkan.

> ⚠️ Seluruh area supervisor memerlukan **akun Google tertaut** (middleware
> `requires_google_linked`) karena berkas supervisi disimpan via Google Drive.

---

## 1. Menu yang Tersedia (Sidebar Supervisor)

| Menu | Route | Isi |
|------|-------|-----|
| **Dashboard** | `GET /supervisor/dashboard` | Statistik jadwal (total, mendatang, tren), jadwal terdekat, akses cepat "Undang Guru" |
| **Jadwal Supervisi** | `GET /supervisor/schedules` | CRUD jadwal + penilaian (inti fitur) |
| **Data Guru** | `GET /supervisor/users` | Daftar guru di sekolahnya (read-only, search) |
| **Profil** | `GET /profile` | Akun sendiri |

---

## 2. Jadwal Supervisi — CRUD Penuh

| Aksi | Endpoint |
|------|----------|
| Daftar jadwal (paginasi 10/20, search) | `GET /supervisor/schedules` |
| Form buat jadwal | `GET /supervisor/schedules/create` → `POST /supervisor/schedules` |
| Form edit jadwal | `GET /supervisor/schedules/{schedule}/edit` → `POST /supervisor/schedules/{schedule}` |
| Hapus jadwal | `DELETE /supervisor/schedules/{schedule}` |
| Tandai "dilaksanakan" | `POST /supervisor/schedules/{schedule}/conduct` |
| Halaman penilaian ringkas | `GET /supervisor/schedules/{schedule}/assessment` |

**Field jadwal:** sekolah (dari sekolah yang diawasi), **guru** (dari daftar guru sekolah itu),
tanggal, judul, kelas.

**Proteksi duplikat:** kombinasi `(supervisor_id, date, title)` unik —
tidak bisa membuat jadwal kembar di hari & judul sama. Double-submit paralel
ditangkap (`QueryException` 23505) → pesan ramah, bukan error 500.

---

## 3. Menilai Guru (Inti Fitur)

### 3.1 Syarat: Berkas Guru Harus Ada
Supervisor hanya bisa menilai setelah guru mengunggah berkasnya:

| Jenis penilaian | Syarat berkas |
|-----------------|---------------|
| **RPP** | minimal 1 dokumen kategori `rpp` |
| **Pembelajaran** | video pembelajaran tersedia |
| **Asesmen** | minimal 1 dokumen kategori `asesmen` |

Jika syarat belum terpenuhi → redirect ke halaman penilaian dengan pesan peringatan.

### 3.2 Tiga Jenis Penilaian
| Jenis | Endpoint | Format instrumen |
|-------|----------|------------------|
| **RPP** | `GET/POST /supervisor/schedules/{s}/evaluate/rpp` | Skala **1–4** (Likert), komponen **A–E**: A (identifikasi peserta didik), B (perancangan pembelajaran: CP, lintas disiplin, tujuan, topik, praktik pedagogis, kemitraan, lingkungan, digital), C (kegiatan: awal–inti–penutup), D (asesmen), E (koherensi & inovasi) |
| **Pembelajaran** | `GET/POST /supervisor/schedules/{s}/evaluate/pembelajaran` | **Ya/Tidak** (boolean) — instrumen deep learning: A (berkesadaran/mindful), B (memahami–mengaplikasi), C (praktik pedagogik) |
| **Asesmen** | `GET/POST /supervisor/schedules/{s}/evaluate/asesmen` | Skala **1–4** (Likert) |

**Perhitungan otomatis** (di `EvaluationController::computeTotals`):

| Jenis | Rumus | Predikat |
|-------|-------|----------|
| RPP | rata-rata skor item ÷ 4 × 100 | Kurang <60 · Cukup <76 · Baik <86 · **Sangat Baik ≥86** |
| Pembelajaran | (jumlah "Ya" ÷ total item) × 100 | sama seperti di atas |
| Asesmen | rata-rata skor item ÷ 4 × 100 | sama seperti di atas |

- Setiap jenis tersimpan di tabel `evaluations` (`breakdown` JSON per item,
  `total_score` 0–100, `category` predikat).
- Nilai bisa **diperbarui** (edit ulang) — `updateOrCreate` per `(schedule, teacher, type)`.
- Jika **3 jenis sudah dinilai & berkas lengkap** → `evaluated_at` terisi otomatis
  (jadwal berstatus **Dinilai**, guru langsung melihatnya).

### 3.3 Metode Evaluasi: Manual vs Upload File
Di halaman `assessment`, supervisor memilih **metode** (`POST /supervisor/schedules/{s}/update-method`):

- **Manual** → supervisor mengisi **skor manual per jenis** (kolom
  `manual_rpp_score`, `manual_pembelajaran_score`, `manual_asesmen_score`) lewat form.
- **Upload** → supervisor mengunggah **file hasil supervisi jadi** (PDF/DOC/DOCX)
  (`POST /supervisor/schedules/{s}/upload-evaluation`) — file disimpan di
  `storage/app/public/evaluation_files/`, dan guru bisa mengunduhnya.
  - Unduh file: `GET /supervisor/schedules/{s}/download-evaluation`
  - File hasil juga bisa diunduh guru: `GET /guru/schedules/{s}/download-evaluation`

### 3.4 Melihat Berkas Guru
`GET /supervisor/schedules/{s}/files` → tampilan **read-only** semua berkas submisi guru
(dokumen RPP/asesmen/administrasi + video, link tampil via Drive).

---

## 4. Data Guru (Read-Only)

`GET /supervisor/users` — daftar guru **hanya di sekolah yang diawasi** (pencarian + paginasi).
Tidak bisa edit/hapus; hanya melihat NIP, mapel/kelas, status.

---

## 5. Undangan Guru ke Sekolahnya

Supervisor bisa mengundang guru baru (di sekolah yang diawasinya):
- `GET /supervisor/invitations` — daftar undangan
- `GET /supervisor/invitations/create` → `POST /supervisor/invitations`
- `POST /supervisor/invitations/{invitation}/resend` — kirim ulang email
- `POST /supervisor/invitations/{invitation}/revoke` — batalkan

Link undangan = **URL signed**; penerima isi nama+password → akun dibuat dengan relasi
guru di sekolah itu (lihat [alur undangan admin](./01-role-admin.md#4-undangan-invitation--cara-paling-disarankan-menambah-anggota)).

---

## 6. Yang TIDAK Bisa Dilakukan Supervisor

- ❌ Mengelola pengguna/sistem (hanya admin)
- ❌ Mengelola sekolah (hanya admin)
- ❌ Mengunggah berkas atas nama guru (submisi tetap dari akun guru)
- ❌ Menilai jadwal yang bukan miliknya (`abort(403)` jika `supervisor_id` tidak cocok)

---

## 7. Catatan Teknis

- Akses penilaian divalidasi dua lapis: middleware `is_supervisor` + cek
  `$schedule->supervisor_id === $user->id`.
- Export PDF: `GET /supervisor/schedules/{s}/export` — laporan lengkap via Dompdf.
- Semua perubahan metode penilaian memakai AJAX (`update-method`) dengan toast feedback.
