# Import & Export Data (Excel / CSV)

Ringkasan jujur kondisi saat ini + format yang sudah disiapkan di kode + panduan
aktivasi export Excel.

---

## 1. Apa yang SUDAH Berfungsi Sekarang

| Keluaran | Format | Siapa | Cara |
|----------|--------|-------|------|
| Laporan penilaian per jadwal | **PDF** (Dompdf) | Supervisor & Guru | `GET /supervisor/schedules/{s}/export` · `GET /guru/schedules/{s}/export` |
| File hasil evaluasi (unggahan supervisor) | PDF/DOC/DOCX | Supervisor & Guru | upload di assessment → unduh via route download-evaluation |
| Data tersimpan di database | PostgreSQL | – | sumber kebenaran |

**Import data: belum ada fitur import** (tidak ada route/controller import Excel/CSV
di kode saat ini). Menambah guru/sekolah dilakukan lewat form/undangan (lihat
[struktur data §3–4](./05-struktur-data.md)).

---

## 2. Export Excel — Kode SUDAH Disiapkan, Belum Diaktifkan

Kode export Excel **lengkap dan sudah ditulis** di repo, tapi **belum dihubungkan ke
route** dan dependency-nya belum terinstall di image Docker:

- `app/Exports/ScheduleEvaluationExport.php` — class export per jadwal
  (menggunakan `Maatwebsite\Excel` / PhpSpreadsheet, `FromArray` + styling + column widths)
- `composer.json` sudah mencantumkan `"maatwebsite/excel": "^3.1"` tapi belum
  `composer install` di image → saat ini `class_exists(...)` = **false**.

### Cara mengaktifkan (langkah untuk developer)
```bash
# 1. Install dependency di image
docker compose build app        # atau: docker compose exec app composer install

# 2. Tambahkan 1 method di app/Http/Controllers/Supervisor/ScheduleController.php
public function exportExcel(Request $request, Schedule $schedule)
{
    $user = $request->user();
    if ($schedule->supervisor_id !== $user->id) abort(403);
    $schedule->load(['school','supervisor','teacher','evaluations']);
    return (new ScheduleEvaluationExport($schedule))
        ->download('penilaian_schedule_'.$schedule->id.'.xlsx');
}

# 3. Tambahkan route (di routes/web.php, grup supervisor):
Route::get('/schedules/{schedule}/export-excel',
    [\App\Http\Controllers\Supervisor\ScheduleController::class, 'exportExcel'])
    ->name('supervisor.schedules.export-excel');
```

---

## 3. Format File Excel Export (sudah ditentukan kode)

File `.xlsx` per jadwal berisi **1 sheet** dengan 3 bagian besar + header metadata:

```
┌─ METADATA ──────────────────────────────────────────────┐
│ Nama Guru            | Siti Rahmawati                  │
│ NIP                 | 1987654321                       │
│ Nama Sekolah        | SD Negeri 1                      │
│ Nama Supervisor     | Budi Santoso                     │
│ Tanggal Supervisi   | 10-04-2026                       │
│ Jenis Guru          | Guru Mata Pelajaran              │
│ Detail Penugasan    | Matematika                       │
│ Kelas Supervisi     | 6A                               │
├─ BAGIAN 1: RPP ─────────────────────────────────────────┤
│ No. | Aspek yang Dinilai              | Skor | Ket.   │
│ 1   | A. KOMPONEN ...                 |      |        │
│     | • Identifikasi Peserta Didik... | 4    |        │
│     | ...                             |      |        │
│     | Subtotal A                      | 34   |        │
│ TOTAL SKOR RPP                        | 105  |        │
│ PERSENTASE RPP                        | 87.5%|        │
├─ BAGIAN 2: PEMBELAJARAN (DEEP LEARNING) ────────────────┤
│ Aspek         | Deskripsi        | Ya | Tidak | Ket.  │
│ A1 Berkesadaran| • ...           | ✓  |       |       │
│ TOTAL YA                              | 18   |       │
│ PERSENTASE PEMBELAJARAN               | 90%  |       │
├─ BAGIAN 3: ASESMEN ─────────────────────────────────────┤
│ (sama seperti RPP: No. | Aspek | Skor | Ket.)         │
│ PERSENTASE ASESMEN                     | 85%  |       │
└─────────────────────────────────────────────────────────┘
```

Struktur item RPP/Asesmen/Pembelajaran **identik dengan form penilaian online**
(diambil dari `EvaluationController::structureFor()`), jadi nilai Excel = nilai yang
sama dengan yang dihitung sistem.

---

## 4. Format CSV/Excel untuk IMPORT (usulan — belum diimplementasikan)

Jika ingin menambah fitur import (misal: bulk tambah guru, atau import nilai dari
spreadsheet lama), format yang paling sesuai dengan skema saat ini:

### 4.1 Import Guru (bulk)
Kolom CSV (header wajib):
```
nama,email,password,nip,teacher_type,subject,class_name,school_name
Siti Rahmawati,siti@sekolah.id,rahasia123,1987654321,subject,Matematika,,SD Negeri 1
Budi Wijaya,budi@sekolah.id,rahasia123,,class,,3A,SD Negeri 1
```
Aturan usulan:
- `teacher_type`: `subject` (maka isi `subject`) atau `class` (maka isi `class_name`)
- `school_name` harus cocok dengan nama sekolah yang sudah ada (atau dibuat otomatis)
- Validasi per baris; baris error dilaporkan (nomor baris + alasan), bukan menggagalkan semua
- Email duplikat → lewati + laporkan

### 4.2 Import Jadwal (bulk)
```
school_name,supervisor_email,teacher_email,date,title,class_name
SD Negeri 1,budi@sekolah.id,siti@sekolah.id,2026-04-10,Supervisi Semester 2,6A
```
- `supervisor_email` harus punya role supervisor di sekolah itu (dicek pivot)
- `teacher_email` harus guru di sekolah itu
- Duplikat `(supervisor,date,title)` ditolak (sesuai unique constraint)

### 4.3 Import Nilai (bulk)
```
schedule_uuid,type,item_key,score
<uuid jadwal>,rpp,A1.a1_1,4
<uuid jadwal>,pembelajaran,B1.b1_1,1
```
- `item_key` harus ada di struktur instrumen (`structureFor()`)
- Nilai dihitung ulang otomatis dengan rumus yang sama

> 📌 Ketiga format di atas **belum dibuat** — disajikan sebagai desain yang siap
> diimplementasikan dengan library yang sudah ada (`maatwebsite/excel` mendukung import).
> Minta ke developer jika fitur ini diperlukan.

---

## 5. Praktik Terbaik yang Sudah/Belum

| Aspek | Status |
|-------|--------|
| Export PDF per jadwal | ✅ aktif |
| Export Excel per jadwal | 🟡 kode siap, perlu install dependency + 1 route |
| Import bulk (guru/jadwal/nilai) | ❌ belum ada (desain tersedia di §4) |
| Styling & column width export Excel | ✅ sudah di class `ScheduleEvaluationExport` |
| Keamanan (hanya pemilik jadwal) | ✅ `abort(403)` di semua export |
