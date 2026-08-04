# Alur Kerja Antar Role — Siapa Bertemu di Menu Apa

Dokumen ini menjelaskan **di mana dan bagaimana ketiga role berinteraksi** dalam satu
siklus supervisi: siapa yang membuat jadwal, siapa yang mengisi form, siapa yang menilai,
siapa yang memberi catatan, dan apa yang dilihat masing-masing.

---

## 1. Peta Pertemuan Antar Role

| Titik temu | Menu / Halaman | Admin | Supervisor | Guru |
|------------|----------------|:-----:|:----------:|:----:|
| Pembuatan akun | Undangan email → `/invites/accept` | ✅ buat | ✅ buat | ✅ terima |
| Data guru & sekolah | `/admin/users`, `/admin/schools` | ✅ kelola | 👁️ lihat (`/supervisor/users`) | – |
| **Jadwal supervisi** | `/supervisor/schedules` | – | ✅ buat/edit/hapus | 👁️ lihat ("Jadwal Saya") |
| **Submisi berkas** | `/guru/schedules/{s}/submit` | – | 👁️ lihat read-only (`/supervisor/schedules/{s}/files`) | ✅ isi/upload |
| **Penilaian** | `/supervisor/schedules/{s}/evaluate/{type}` | – | ✅ mengisi form & menilai | 👁️ lihat hasilnya |
| **Hasil akhir** | `/guru/schedules` (status Dinilai), export PDF | – | ✅ export PDF | ✅ unduh PDF & file |
| Akun & token | `/profile` | ✅ | ✅ | ✅ |

---

## 2. Satu Siklus Supervisi Lengkap (Urutan Waktu)

```
STEP 1 — ADMIN menyiapkan organisasi
        ├─ membuat sekolah (admin/schools)
        └─ membuat/ mengundang supervisor & guru (admin/users atau undangan)

STEP 2 — SUPERVISOR menyusun jadwal
        └─ /supervisor/schedules/create
           pilih: sekolah diawasi → guru di sekolah itu → tanggal → judul → kelas
           (proteksi duplikat: (supervisor, tanggal, judul) unik)

STEP 3 — GURU melengkapi berkas (sebelum/awal supervisi)
        └─ /guru/schedules/{s}/submit
           unggah/tempel link: RPP, video pembelajaran, asesmen, administrasi
           (semua via Google Drive; polling status otomatis)

STEP 4 — SUPERVISOR melaksanakan & menilai
        ├─ tandai dilaksanakan: POST /schedules/{s}/conduct
        ├─ cek berkas guru: GET /schedules/{s}/files
        ├─ pilih metode: manual (isi skor) / upload (unggah file hasil jadi)
        └─ isi form penilaian per jenis (hanya jika berkasnya sudah ada):
           ├─ evaluate/rpp          → skala 1-4 (komponen A-E)
           ├─ evaluate/pembelajaran → Ya/Tidak (deep learning)
           └─ evaluate/asesmen      → skala 1-4
           → sistem hitung skor 0-100 + predikat (Kurang/Cukup/Baik/Sangat Baik)
           → bila 3 jenis + berkas lengkap, jadwal otomatis "Selesai" (evaluated_at)

STEP 5 — GURU melihat hasil
        ├─ status "Dinilai {tanggal}" di /guru/schedules
        ├─ unduh PDF laporan: GET /guru/schedules/{s}/export
        └─ unduh file hasil (jika metode upload): GET /guru/schedules/{s}/download-evaluation

STEP 6 — (opsional) ADMIN memantau
        └─ dashboard admin (statistik pengguna/sekolah/undangan) — bukan data nilai
```

---

## 3. Siapa Melakukan Apa (Menilai / Mencatat / Mengisi Form)

| Aktivitas | Siapa | Di mana | Bentuk |
|-----------|-------|---------|--------|
| **Membuat jadwal** | Supervisor | form create jadwal | mengisi form (sekolah, guru, tanggal, judul, kelas) |
| **Menandai jadwal dilaksanakan** | Supervisor | tombol "conduct" | satu klik → catat status |
| **Mengunggah berkas** | Guru | form submit | upload file / tempel link Drive |
| **Memberi catatan/penilaian RPP** | Supervisor | `evaluate/rpp` | skala 1–4 per item (komponen A–E) |
| **Memberi penilaian pembelajaran** | Supervisor | `evaluate/pembelajaran` | Ya/Tidak per item |
| **Memberi penilaian asesmen** | Supervisor | `evaluate/asesmen` | skala 1–4 per item |
| **Skor manual (metode manual)** | Supervisor | halaman assessment | angka 0–100 per jenis |
| **Unggah hasil jadi (metode upload)** | Supervisor | halaman assessment | file PDF/DOC/DOCX |
| **Catatan bebas** | – | *(tidak ada kolom catatan bebas di form penilaian — nilai per item + predikat otomatis; file hasil unggahan supervisor bisa memuat catatan naratif)* | – |

> ℹ️ Catatan: form penilaian saat ini **tidak** memiliki kolom "catatan bebas" per item.
> Nilai tersimpan sebagai skor/ya-tidak per item + `total_score` + `category`.
> Jika butuh kolom catatan/rekomendasi, itu penambahan fitur — lihat [struktur data](./05-struktur-data.md).

---

## 4. Aturan Akses (Siapa yang Boleh Melihat Apa)

| Data | Admin | Supervisor | Guru |
|------|:-----:|:----------:|:----:|
| Semua pengguna sistem | ✅ | 👁️ hanya guru di sekolahnya | – |
| Semua sekolah | ✅ | 👁️ hanya sekolah yang diawasi | – |
| Semua jadwal | – | ✅ jadwal miliknya (`supervisor_id`) | ✅ jadwal miliknya (`teacher_id`) |
| Berkas submisi | – | 👁️ read-only (jadwalnya) | ✅ kelola (jadwalnya) |
| Nilai & hasil | – | ✅ kelola (jadwalnya) | ✅ lihat + unduh (jadwalnya) |

**Pola validasi di kode:**
- Middleware: `is_admin` / `is_supervisor` / `is_teacher` / `requires_google_linked`
- Validasi kepemilikan tambahan di controller:
  - `$schedule->supervisor_id !== $user->id → abort(403)`
  - `$schedule->teacher_id !== $user->id → abort(403)`
- Route model binding memakai **UUID** (`{schedule}` = kolom `uuid`) untuk model
  Schedule, User, School, Invitation — URL tidak bisa ditebak. (`{document}` pada
  penghapusan dokumen memakai ID numerik karena SubmissionDocument tidak punya UUID.)

---

## 5. Skenario Umum Lainnya

### Guru yang juga Supervisor
Satu akun bisa punya kedua peran (pivot di sekolah berbeda atau sama).
Sidebar menampilkan **gabungan** menu: Jadwal Saya (sebagai guru) + Jadwal Supervisi (sebagai supervisor).

### Supervisor di Beberapa Sekolah
Pivot `school_user` berisi beberapa baris `role=supervisor` → form jadwal
menampilkan sekolah-sekolah tersebut; Data Guru menampilkan guru dari semua sekolah itu.

### Guru Pindah Sekolah / Berganti Peran
Admin edit user → ganti pivot `school_user` (detach sekolah lama, attach baru).
Jadwal lama tetap tersimpan (mengacu ke `teacher_id` yang sama).

---

## 6. Ringkasan Form yang Ada di Sistem

| Form | Pengisi | Data yang dimasukkan |
|------|---------|----------------------|
| Login | semua | email + password |
| Terima undangan | undangan | nama + password |
| Kelengkapan profil | user baru | NIP, tipe guru, mapel/kelas, sekolah |
| Buat/ubah pengguna | admin | nama, email, password, peran, NIP, sekolah |
| Buat/ubah sekolah | admin | nama sekolah |
| Buat undangan | admin/supervisor | email, peran, sekolah, (nama, tipe guru) |
| Buat/ubah jadwal | supervisor | sekolah, guru, tanggal, judul, kelas |
| Submisi berkas | guru | file RPP/video/asesmen/administrasi atau link Drive |
| Penilaian RPP | supervisor | skor 1–4 per item |
| Penilaian pembelajaran | supervisor | ya/tidak per item |
| Penilaian asesmen | supervisor | skor 1–4 per item |
| Skor manual | supervisor | angka 0–100 per jenis |
| Unggah hasil evaluasi | supervisor | file PDF/DOC/DOCX |
