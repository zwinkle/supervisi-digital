<?php

namespace App\Imports;

use Maatwebsite\Excel\Concerns\ToArray;

/**
 * Import generik untuk membaca file CSV/XLSX menjadi array mentah
 * (semua sheet, baris numerik). Dipakai oleh proses import bulk.
 */
class ArrayImport implements ToArray
{
    /** @var array<int, array<int, array<int, mixed>>> */
    public array $sheets = [];

    public function array(array $array): void
    {
        $this->sheets[] = $array;
    }
}
