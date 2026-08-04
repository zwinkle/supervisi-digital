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
 * Daftar sekolah untuk admin.
 */
class SchoolsExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths
{
    use Exportable;
    protected Collection $schools;

    public function __construct(Collection $schools)
    {
        $this->schools = $schools->load('users');
    }

    public function headings(): array
    {
        return ['No', 'Nama Sekolah', 'Jumlah Supervisor', 'Jumlah Guru', 'Dibuat'];
    }

    public function collection(): Collection
    {
        $rows = [];
        $no = 1;

        foreach ($this->schools as $school) {
            $rows[] = [
                $no++,
                $school->name,
                $school->users->where('pivot.role', 'supervisor')->count(),
                $school->users->where('pivot.role', 'teacher')->count(),
                optional($school->created_at)->format('d-m-Y'),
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
        return ['A' => 5, 'B' => 40, 'C' => 18, 'D' => 14, 'E' => 14];
    }
}
