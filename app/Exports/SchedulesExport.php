<?php

namespace App\Exports;

use App\Models\Schedule;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Rekap seluruh jadwal supervisi (per supervisor / filter).
 * Setiap baris = satu jadwal + ringkasan nilai per jenis.
 */
class SchedulesExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths
{
    use Exportable;
    protected Collection $schedules;

    public function __construct(Collection $schedules)
    {
        $this->schedules = $schedules->load(['school', 'teacher', 'evaluations']);
    }

    public function headings(): array
    {
        return [
            'No',
            'Tanggal',
            'Judul',
            'Kelas',
            'Guru',
            'NIP',
            'Sekolah',
            'Status',
            'Tanggal Dinilai',
            'Metode',
            'Skor RPP',
            'Skor Pembelajaran',
            'Skor Asesmen',
            'Predikat RPP',
            'Predikat Pembelajaran',
            'Predikat Asesmen',
            'File Hasil',
        ];
    }

    public function collection(): Collection
    {
        $rows = [];
        $no = 1;

        foreach ($this->schedules as $s) {
            $evalByType = $s->evaluations->keyBy('type');

            $score = function (string $type) use ($s, $evalByType) {
                $e = $evalByType->get($type);
                if ($e && $e->total_score !== null) {
                    return (float) $e->total_score;
                }
                return match ($type) {
                    'rpp' => $s->manual_rpp_score,
                    'pembelajaran' => $s->manual_pembelajaran_score,
                    'asesmen' => $s->manual_asesmen_score,
                };
            };

            $category = fn (string $type) => $evalByType->get($type)?->category;

            $rows[] = [
                $no++,
                optional($s->date)->format('d-m-Y'),
                $s->title,
                $s->class_name,
                $s->teacher->name ?? '',
                $s->teacher->nip ?? '',
                $s->school->name ?? '',
                $s->isCompleted() ? 'Selesai' : 'Berjalan',
                optional($s->evaluated_at)->format('d-m-Y H:i'),
                $s->evaluation_method,
                $score('rpp'),
                $score('pembelajaran'),
                $score('asesmen'),
                $category('rpp'),
                $category('pembelajaran'),
                $category('asesmen'),
                $s->uploaded_evaluation_file ? 'Ada' : '',
            ];
        }

        return collect($rows);
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 5, 'B' => 14, 'C' => 30, 'D' => 8, 'E' => 24,
            'F' => 16, 'G' => 24, 'H' => 10, 'I' => 18, 'J' => 12,
            'K' => 12, 'L' => 16, 'M' => 16, 'N' => 14, 'O' => 14,
            'P' => 14, 'Q' => 12,
        ];
    }
}
