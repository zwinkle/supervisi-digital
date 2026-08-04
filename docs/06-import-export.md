# Import & Export Data (Excel / CSV)

Fitur import/export **aktif penuh** (Maatwebsite/Excel + PhpSpreadsheet terinstall di image).

---

## 1. Export — Tersedia & Aktif

| Fitur | Format | Route | Siapa |
|-------|--------|-------|-------|
| Laporan penilaian per jadwal (rincian per item) | **XLSX** | `GET /supervisor/schedules/{s}/export-excel` | Supervisor |
| Laporan penilaian per jadwal | **PDF** | `GET /supervisor/schedules/{s}/export` | Supervisor & Guru |
| Rekap seluruh jadwal + nilai | **XLSX** | `GET /supervisor/schedules/export-all` | Supervisor |
| Daftar guru di sekolah yang diawasi | **XLSX** | `GET /supervisor/users/export` | Supervisor |
| Daftar semua pengguna | **XLSX** | `GET /admin/users/export` | Admin |
| Daftar semua sekolah | **XLSX** | `GET /admin/schools/export` | Admin |

Semua export divalidasi kepemilikan (`abort(403)` jika bukan pemilik data).

### 1.1 Format Rekap Jadwal (`export-all`)
Kolom per baris: No, Tanggal, Judul, Kelas, Guru, NIP, Sekolah, Status,
Tanggal Dinilai, Metode, **Skor RPP**, **Skor Pembelajaran**, **Skor Asesmen**,
Predikat RPP, Predikat Pembelajaran, Predikat Asesmen, File Hasil.
Skor diambil dari nilai instrumen (`evaluations.total_score`); jika belum ada
memakai skor manual (`schedules.manual_*_score`).

### 1.2 Format Export Per Jadwal (`export-excel`)
Satu sheet: metadata guru/sekolah/supervisor + **3 bagian penilaian** (identik
dengan form online & PDF):
- RPP: No | Aspek | Skor (1–4), subtotal per kelompok A–E, total & persentase
- Pembelajaran: Aspek | Deskripsi | Ya | Tidak, total Ya & persentase
- Asesmen: No | Aspek | Skor (1–4), total & persentase

---

## 2. Import — Tersedia & Aktif

| Fitur | Route | Siapa | Format file |
|-------|-------|-------|-------------|
| Import pengguna (guru/supervisor/admin) bulk | `GET/POST /admin/users/import` | Admin | CSV / XLSX |
| Import jadwal supervisi bulk | `GET/POST /supervisor/schedules/import` | Supervisor | CSV / XLSX |
| Import skor manual bulk | `GET/POST /supervisor/schedules/import-scores` | Supervisor | CSV / XLSX |

Setiap halaman import menyediakan:
- **Unduh template CSV** (route `*-template`) — lengkap dengan contoh nilai
- Tabel penjelasan kolom
- **Laporan per baris** setelah proses: baris yang berhasil & gagal (dengan alasan),
  satu baris gagal tidak membatalkan baris lain

### 2.1 Format Import Pengguna (Admin)
Kolom (baris pertama = header):
```
nama,email,password,nip,role,teacher_type,subject,class_name,school_name
Siti Rahmawati,siti@sekolah.id,,1987654321,teacher,subject,Matematika,,SD Negeri 1
Budi Wijaya,budi@sekolah.id,Rahasia123!,,teacher,class,,3A,SD Negeri 1
Drs. Agus,agus@sekolah.id,,,,supervisor,,,,"SD Negeri 1|SD Negeri 2"
Admin Pusat,admin@sekolah.id,,,,admin,,,,
```
Aturan:
- `role`: `teacher` (default) / `supervisor` / `admin`
- `teacher_type`: `subject` → isi `subject`; `class` → isi `class_name`
- `school_name` wajib untuk guru (1 sekolah) & supervisor (multi dipisah `|`);
  harus cocok dengan nama sekolah yang sudah ada (case-insensitive)
- `password` opsional → default `Supervisi123!` (wajib diganti pengguna)
- `nip` opsional (hanya angka, 8–18 digit)
- Email duplikat (DB atau dalam file) → baris gagal & dilaporkan

### 2.2 Format Import Jadwal (Supervisor)
```
teacher_email,date,title,class_name,school_name
siti@sekolah.id,2026-05-12,Supervisi Semester 2,6A,
budi@sekolah.id,13-05-2026,Observasi Pembelajaran,3A,SD Negeri 1
```
- `date`: `YYYY-MM-DD` atau `DD-MM-YYYY`
- `school_name` opsional (harus sekolah yang diawasi); kosong → sekolah guru
- Guru harus terdaftar & menjadi guru di sekolah tujuan
- Duplikat `(supervisor, date, title)` → baris gagal (sesuai unique constraint)

### 2.3 Format Import Skor (Supervisor)
```
teacher_email,date,title,rpp_score,pembelajaran_score,asesmen_score
siti@sekolah.id,2026-05-12,Supervisi Semester 2,87.5,90,85
```
- Jadwal dicari berdasarkan `(supervisor, teacher_email, date, title)`
- Skor 0–100; kolom kosong = tidak mengubah skor lama
- Menyetel `evaluation_method = 'manual'`; nilai instrumen per item tidak terpengaruh
- Minimal satu skor diisi per baris

---

## 3. Cara Kerja Teknis

- **Baca file:** `App\Imports\ArrayImport` (implement `Maatwebsite\Excel\Concerns\ToArray`)
  + `BulkImportService::assocRows()` mengubah baris numerik menjadi asosiatif
  (kunci = header, di-lowercase & trim).
- **Logika impor:** `App\Services\BulkImportService` — `importUsers()`,
  `importSchedules()`, `importScores()`; setiap baris dalam try/catch →
  laporan `['success' => [], 'errors' => []]`.
- **Template CSV:** `App\Support\Csv` — respons stream CSV dengan BOM UTF-8
  (aksara Indonesia terbaca benar di Excel).
- **Export:** `App\Exports\{ScheduleEvaluationExport, SchedulesExport, UsersExport, SchoolsExport, TeachersExport}`
  (trait `Exportable` → method `->download('file.xlsx')`).

---

## 4. Keamanan

- Hanya pemilik data yang bisa export/import (middleware peran + `abort(403)`).
- Validasi tipe file: `mimes:csv,txt,xlsx,xls`.
- Import tidak pernah menimpa data pengguna lain (email unik diperiksa).
- Import skor hanya untuk jadwal milik supervisor yang bersangkutan.
