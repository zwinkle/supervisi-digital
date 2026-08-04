<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Helper respons unduhan CSV dengan BOM UTF-8 (agar aksara Indonesia
 * terbaca benar saat dibuka di Excel).
 */
class Csv
{
    /**
     * @param  string  $filename  nama file (akhiri .csv)
     * @param  array<int, string>  $headers
     * @param  array<int, array<int|string, mixed>>  $rows
     */
    public static function download(string $filename, array $headers, array $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows) {
            $out = fopen('php://output', 'w');
            // BOM UTF-8
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers);
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
