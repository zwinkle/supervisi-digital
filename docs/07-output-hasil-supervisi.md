# Output Hasil Supervisi — Bentuk & Alurnya

Apa saja yang dihasilkan dari satu siklus supervisi, dalam bentuk apa, dan bagaimana
guru/supervisor mendapatkannya.

---

## 1. Ringkasan Bentuk Output

| Output | Format | Teknologi | Dibuat oleh | Dilihat oleh |
|--------|--------|-----------|-------------|--------------|
| Nilai per item + skor + predikat | **Data di database** | PostgreSQL (`evaluations`) | supervisor mengisi form | supervisor, guru (status "Dinilai") |
| Laporan penilaian | **PDF** | Dompdf (`SchedulePdfService`) | sistem (render dari data) | supervisor & guru, unduh |
| File hasil supervisi jadi | **PDF/DOC/DOCX** (unggahan) | file di `storage/app/public/evaluation_files/` | supervisor (metode upload) | guru, unduh |
| Rincian nilai per item | **XLSX** | PhpSpreadsheet (`ScheduleEvaluationExport`) — **aktif** | supervisor | supervisor |
| Rekap semua jadwal + skor | **XLSX** | PhpSpreadsheet (`SchedulesExport`) — **aktif** | supervisor | supervisor |
| Daftar guru / pengguna / sekolah | **XLSX** | PhpSpreadsheet (`UsersExport`, `SchoolsExport`, `TeachersExport`) — **aktif** | admin / supervisor | – |

---

## 2. Detail Laporan PDF

**Route:**
- Supervisor: `GET /supervisor/schedules/{schedule}/export`
- Guru: `GET /guru/schedules/{schedule}/export`

**Isi (template `resources/views/exports/schedule_evaluation.blade.php`):**
1. **Header metadata** — nama guru, NIP, sekolah, supervisor, tanggal supervisi,
   jenis guru (mapel/kelas), detail penugasan, kelas.
2. **Bagian RPP** — tabel skala 1–4 per komponen (A–E), subtotal per kelompok,
   total skor & persentase.
3. **Bagian Pembelajaran (Deep Learning)** — tabel Ya/Tidak per aspek, total Ya & persentase.
4. **Bagian Asesmen** — tabel skala 1–4, total & persentase.
5. **Predikat** per bagian (Kurang/Cukup/Baik/Sangat Baik).

**Sifat:** selalu render dari data terkini di DB (bukan snapshot) — PDF diunduh ulang
akan mencerminkan perubahan nilai.

**Keamanan:** hanya pemilik jadwal (supervisor_id / teacher_id) yang bisa export;
remote assets dimatikan (`isRemoteEnabled=false`).

---

## 3. Alur Output Lengkap

```
GURU upload berkas → SUPERVISOR nilai 3 jenis (atau skor manual / upload file jadi)
        │
        ▼
evaluations terisi (breakdown + total_score + category)
        │
        ▼  (3 jenis selesai + berkas lengkap)
schedules.evaluated_at = now  →  jadwal status "Dinilai"
        │
        ├─ GURU melihat di /guru/schedules → tombol:
        │    • Unduh PDF  → /guru/schedules/{s}/export
        │    • Unduh file hasil (metode upload) → /guru/schedules/{s}/download-evaluation
        │
        └─ SUPERVISOR di /supervisor/schedules/{s}/assessment → tombol:
             • Unduh PDF  → /supervisor/schedules/{s}/export
             • Unduh file hasil → /supervisor/schedules/{s}/download-evaluation
             • (nantinya) Export Excel → /supervisor/schedules/{s}/export-excel
```

---

## 4. Metode Evaluasi & Outputnya Masing-masing

### Metode Manual (default)
- Supervisor mengisi **skor angka** per jenis (`manual_rpp_score` dsb, skala 0–100)
  atau mengisi form penilaian digital (RPP/Pembelajaran/Asesmen).
- Output: nilai tersimpan di `evaluations` (jika pakai form digital) +
  skor manual di `schedules.*`.
- PDF laporan tetap tersedia.

### Metode Upload
- Supervisor mengunggah **file hasil supervisi jadi** (PDF/DOC/DOCX) yang memuat
  seluruh penilaian (bisa berisi catatan naratif).
- File disimpan di `storage/app/public/evaluation_files/{uuid}.ext`,
  dicatat di `schedules.uploaded_evaluation_file`.
- Guru mengunduhnya via `download-evaluation`.

> ⚠️ **Operasional:** pastikan `php artisan storage:link` sudah dijalankan di server
> agar file `storage/app/public/...` bisa diunduh.

---

## 5. Format Nilai & Predikat (Referensi)

| Skor (%) | Predikat |
|----------|----------|
| < 60 | Kurang |
| 60 – 75.99 | Cukup |
| 76 – 85.99 | Baik |
| ≥ 86 | Sangat Baik |

Rumus:
- **RPP & Asesmen:** rata-rata skor item (1–4) ÷ 4 × 100
- **Pembelajaran:** (jumlah "Ya" ÷ total item) × 100

---

## 6. Rekomendasi Output Tambahan (opsional)

- **Rekap batch Excel** (semua jadwal satu sekolah/sekolah periode tertentu) —
  membutuhkan class export baru (`FromCollection` dengan query schedules+evalutions).
- **PDF gabungan per guru** (riwayat supervisi) — membutuhkan template baru.
- **Export CSV rekap nilai** untuk diolah di Excel/Dapodik.
