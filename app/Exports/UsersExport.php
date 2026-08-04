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
 * Daftar pengguna untuk admin (semua role).
 */
class UsersExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths
{
    use Exportable;
    protected Collection $users;

    public function __construct(Collection $users)
    {
        $this->users = $users->load('schools');
    }

    public function headings(): array
    {
        return [
            'No', 'Nama', 'Email', 'NIP', 'Peran', 'Tipe Guru',
            'Mapel', 'Kelas', 'Sekolah', 'Aktif', 'Terdaftar',
        ];
    }

    public function collection(): Collection
    {
        $rows = [];
        $no = 1;

        foreach ($this->users as $u) {
            $roles = [];
            if ($u->is_admin) {
                $roles[] = 'Admin';
            }
            foreach ($u->schools->groupBy('pivot.role') as $role => $schools) {
                $roles[] = ucfirst($role);
            }
            $roles = $roles ?: ['Tanpa Peran'];

            $rows[] = [
                $no++,
                $u->name,
                $u->email,
                $u->nip ?? '',
                implode('; ', array_unique($roles)),
                $u->teacher_type === 'subject' ? 'Guru Mapel' : ($u->teacher_type === 'class' ? 'Guru Kelas' : ''),
                $u->subject ?? '',
                $u->class_name ?? '',
                $u->schools->pluck('name')->implode('; '),
                $u->is_active ? 'Aktif' : 'Nonaktif',
                optional($u->created_at)->format('d-m-Y'),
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
            'A' => 5, 'B' => 26, 'C' => 32, 'D' => 18, 'E' => 18,
            'F' => 14, 'G' => 16, 'H' => 10, 'I' => 34, 'J' => 10, 'K' => 14,
        ];
    }
}
