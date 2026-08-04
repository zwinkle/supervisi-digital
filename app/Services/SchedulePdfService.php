<?php

namespace App\Services;

use App\Models\Schedule;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;
use Throwable;

/**
 * Service pembuat laporan evaluasi supervisi (PDF).
 * Dipakai bersama oleh Supervisor dan Guru untuk menghindari duplikasi kode.
 */
class SchedulePdfService
{
    /**
     * Menghasilkan response unduhan PDF laporan evaluasi jadwal.
     *
     * @param  Schedule  $schedule  Jadwal yang sudah dimuat relasinya (school, supervisor, teacher, evaluations).
     * @param  string    $filename  Nama file unduhan (tanpa ekstensi).
     * @return Response
     *
     * @throws Throwable
     */
    public static function download(Schedule $schedule, string $filename): Response
    {
        $html = view('exports.schedule_evaluation', ['schedule' => $schedule])->render();

        // Konfigurasi Dompdf: HTML5 parser aktif, remote asset dimatikan demi keamanan.
        $options = new Options();
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', false);
        $options->set('defaultPaperSize', 'a4');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.pdf"',
        ]);
    }
}
