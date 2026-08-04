<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Daftar guru (untuk supervisor — guru di sekolah yang diawasi).
 */
class TeachersExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths
{
    use Exportable;
    protected Collection $teachers;

    public function __construct(Collection $teachers)
    {
        $this->teachers = $teachers->load('schools');
    }

    public function headings(): array
    {
        return [
            'No', 'Nama', 'Email', 'NIP', 'Tipe Guru', 'Mapel', 'Kelas', 'Sekolah', 'Aktif',
        ];
    }

    public function collection(): Collection
    {
        $rows = [];
        $no = 1;

        foreach ($this->teachers as $t) {
            $rows[] = [
                $no++,
                $t->name,
                $t->email,
                $t->nip ?? '',
                $t->teacher_type === 'subject' ? 'Guru Mapel' : ($t->teacher_type === 'class' ? 'Guru Kelas' : ''),
                $t->subject ?? '',
                $t->class_name ?? '',
                $t->schools->where('pivot.role', 'teacher')->pluck('name')->implode('; '),
                $t->is_active ? 'Aktif' : 'Nonaktif',
            ];
        }

        return collect($rows);
    }

    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true]]];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 5, 'B' => 26, 'C' => 32, 'D' => 18, 'E' => 14,
            'F' => 16, 'G' => 10, 'H' => 34, 'I' => 10,
        ];
    }
}
