# Peran Guru — Semua yang Bisa Dilakukan

**Guru** adalah subjek supervisi. Ditandai dengan baris pivot `school_user.role = 'teacher'`
(terikat **satu sekolah induk**). Guru **tidak** membuat jadwal, **tidak** menilai —
tugasnya: melengkapi berkas supervisi dan melihat hasilnya.

> ⚠️ Semua menu guru (kecuali profil) memerlukan **akun Google tertaut**
> (middleware `requires_google_linked`) karena berkas disimpan via **Google Drive**.

---

## 1. Menu yang Tersedia (Sidebar Guru)

| Menu | Route | Isi |
|------|-------|-----|
| **Dashboard** | `GET /guru/dashboard` | Ringkasan: jadwal supervisi terdekat, jumlah jadwal, status penilaian (RPP/Pembelajaran/Asesmen: dinilai/belum) |
| **Jadwal Saya** | `GET /guru/schedules` | Daftar jadwal supervisi miliknya (paginasi 10/20, pencarian) + status |
| **Profil** | `GET /profile` | Akun sendiri |

---

## 2. Alur Kerja Guru per Jadwal Supervisi

### 2.1 Melihat Jadwal
`GET /guru/schedules` menampilkan kartu jadwal dengan:
- Tanggal supervisi, judul, kelas, nama supervisor, nama sekolah
- Status: **Dinilai `{tanggal}`** jika supervisor sudah menyelesaikan penilaian
  (`evaluated_at` terisi), atau **Menunggu** jika belum
- Tombol aksi sesuai status.

### 2.2 Mengunggah Berkas Supervisi (Submisi)
Halaman **Submit** (`GET /guru/schedules/{schedule}/submit`) — hanya untuk jadwal miliknya:

Guru mengunggah **4 kategori berkas** ke **Google Drive** (folder supervisi institusi):

| Kategori | Contoh berkas | Keterangan |
|----------|--------------|------------|
| **RPP** | file RPP (.docx/.pdf) | 1–3 berkas |
| **Video Pembelajaran** | video observasi kelas | 1 video (durasi & ukuran tampil dari metadata Drive) |
| **Asesmen** | instrumen/soal asesmen | 1–3 berkas |
| **Administrasi** | presensi, jurnal, daftar nilai, dll | 1–3 berkas |

Mekanisme:
- **Upload file** → file diunggah ke Google Drive, metadata (nama, tipe, link tampil,
  ukuran, durasi video) dicatat di tabel `files`.
- **Atau tempel link Google Drive** (jika file sudah ada di Drive).
- **Polling status otomatis** (`async/await`, interval 3 detik, maks 60×) menampilkan
  progres sinkronisasi → toast sukses/gagal.
- Guru bisa **menghapus** berkas yang keliru:
  - `DELETE /guru/schedules/{schedule}/submit/delete/{kind}` (video)
  - `DELETE /guru/schedules/{schedule}/submit/documents/{document}` (dokumen)
- Tombol dikunci (`disabled`) selama proses berjalan → **tidak bisa double-submit**.

### 2.3 Menunggu Penilaian
Setelah berkas lengkap, supervisor akan menilai (lihat [alur kerja antar role](./04-alur-kerja.md)).
Guru hanya menunggu — tidak bisa mengubah nilai.

### 2.4 Melihat & Mengunduh Hasil
Setelah `evaluated_at` terisi:
- Status jadwal menjadi **"Dinilai"**
- **Unduh PDF laporan:** `GET /guru/schedules/{schedule}/export`
  (format PDF via Dompdf — berisi rincian nilai RPP/Pembelajaran/Asesmen)
- **Unduh file hasil evaluasi** (jika supervisor memilih metode *upload*):
  `GET /guru/schedules/{schedule}/download-evaluation`

---

## 3. Yang TIDAK Bisa Dilakukan Guru

- ❌ Membuat/mengedit/menghapus jadwal
- ❌ Mengisi/mengubah penilaian
- ❌ Melihat data guru lain / halaman admin / halaman supervisor
- ❌ Menghapus nilai yang sudah diberikan supervisor

---

## 4. Catatan Teknis

- **Login:** email/password (5×/menit) atau Google OAuth.
- **Tautan Google wajib** untuk upload & halaman jadwal guru (lihat [akun & token](./08-akun-sesi-token.md)).
- **Kelengkapan otomatis:** sistem menandai jadwal **Selesai** (`evaluated_at`)
  hanya jika: 3 jenis penilaian ada **dan** semua berkas (RPP + video + asesmen + administrasi) lengkap.
- **Data pribadi:** profil guru (NIP, mapel/kelas) ditampilkan di laporan PDF.
- Guru baru yang belum lengkap datanya diarahkan ke **`/profile/complete`**
  (wajib isi NIP, tipe guru, mapel/kelas, dan pilih sekolah) sebelum bisa menggunakan fitur.
