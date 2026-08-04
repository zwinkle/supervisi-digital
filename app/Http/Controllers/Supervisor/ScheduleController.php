<?php

namespace App\Http\Controllers\Supervisor;

use App\Http\Controllers\Controller;
use App\Exports\ScheduleEvaluationExport;
use App\Exports\SchedulesExport;
use App\Models\Schedule;
use App\Services\BulkImportService;
use App\Services\SchedulePdfService;
use App\Support\Csv;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class ScheduleController extends Controller
{
    /**
     * Menampilkan daftar seluruh jadwal supervisi di bawah pengelolaan supervisor ini.
     * Mendukung pemfilteran (Bulan/Tahun) dan navigasi halaman.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $month = $request->input('month');
        $year = $request->input('year', date('Y'));

        $perPage = (int) $request->input('per_page', 10);
        if (!in_array($perPage, [10, 20])) {
            $perPage = 10;
        }

        // Optimasi Query: Load data relasi yang dibutuhkan di depan (Eager Loading)
        // Termasuk data sekolah, guru, file submisi, video, dan riwayat evaluasi
        $query = Schedule::with([
                'school',
                'teacher',
                'submission.documents.file',
                'submission.videoFile',
                'evaluations',
            ])
            ->where('supervisor_id', $user->id);

        // Filter tanggal
        if ($month && $year) {
            $query->whereYear('date', $year)
                  ->whereMonth('date', $month);
        } elseif ($year) {
            $query->whereYear('date', $year);
        }

        $schedules = $query->orderByDesc('date')->paginate($perPage)->withQueryString();

        // Respon Khusus AJAX: Hanya merender potongan HTML tabel (Partial View)
        // Digunakan untuk fitur pencarian/filter yang mulus tanpa reload halaman penuh
        if ($request->wantsJson()) {
            return response()->json([
                'html' => view('schedules.partials.supervisor_list', [
                    'schedules' => $schedules,
                ])->render(),
            ]);
        }

        return view('schedules.supervisor', [
            'schedules' => $schedules,
        ]);
    }

    /**
     * Menampilkan halaman penilaian (Assessment).
     * Di sini supervisor bisa melihat status upload guru dan memberikan nilai.
     */
    public function assessment(Request $request, Schedule $schedule)
    {
        $user = $request->user();
        // Pastikan jadwal ini milik supervisor yang sedang login
        if ($schedule->supervisor_id !== $user->id) abort(403);
        
        $schedule->load(['school','teacher','evaluations','submission.documents.file','submission.videoFile']);
        
        // Mengelompokkan evaluasi yang sudah ada berdasarkan tipenya (RPP, Pembelajaran, Asesmen)
        $evalByType = ($schedule->evaluations ?? collect())->keyBy('type');
        
        // Metadata kartu penilaian untuk UI
        $cards = [
            'rpp' => [
                'label' => 'RPP',
                'icon' => 'document',
                'description' => 'Evaluasi kelengkapan perangkat pembelajaran.'
            ],
            'pembelajaran' => [
                'label' => 'Pembelajaran',
                'icon' => 'layout-dashboard',
                'description' => 'Penilaian pelaksanaan proses belajar mengajar.'
            ],
            'asesmen' => [
                'label' => 'Asesmen',
                'icon' => 'badge-check',
                'description' => 'Kualitas instrumen penilaian yang digunakan.'
            ],
        ];
        return view('supervisor.schedules.assessment', [
            'schedule' => $schedule,
            'evalByType' => $evalByType,
            'cards' => $cards,
            'availability' => [
                // Cek ketersediaan dokumen submisi dari guru sebelum bisa dinilai
                'rpp' => $schedule->hasSubmissionFor('rpp'),
                'pembelajaran' => $schedule->hasSubmissionFor('pembelajaran'),
                'asesmen' => $schedule->hasSubmissionFor('asesmen'),
                'administrasi' => $schedule->hasSubmissionFor('administrasi'),
            ],
        ]);
    }

    /**
     * Menampilkan form untuk menjadwalkan supervisi baru.
     * Hanya menampilkan sekolah dan guru yang relevan dengan supervisor ini.
     */
    public function create(Request $request)
    {
        $user = $request->user();
        return view('supervisor.schedules.create', [
            'schools' => $this->supervisorSchools($user),
            'teachersBySchool' => $this->teachersBySchool($user),
        ]);
    }

    /**
     * Menampilkan halaman edit jadwal supervisi.
     */
    public function edit(Request $request, Schedule $schedule)
    {
        $user = $request->user();
        if ($schedule->supervisor_id !== $user->id) abort(403);

        return view('supervisor.schedules.edit', [
            'schedule' => $schedule,
            'schools' => $this->supervisorSchools($user),
            'teachersBySchool' => $this->teachersBySchool($user),
        ]);
    }

    /**
     * Sekolah yang dikelola supervisor yang sedang login.
     */
    protected function supervisorSchools($user)
    {
        return $user->schools()->wherePivot('role', 'supervisor')->orderBy('name')->get();
    }

    /**
     * Guru-guru per sekolah yang dikelola supervisor (dipakai untuk dropdown berjenjang).
     */
    protected function teachersBySchool($user)
    {
        $schools = $this->supervisorSchools($user);
        if ($schools->isEmpty()) {
            return collect();
        }

        $teacherRecords = DB::table('school_user')
            ->join('users', 'users.id', '=', 'school_user.user_id')
            ->whereIn('school_user.school_id', $schools->pluck('id'))
            ->where('school_user.role', 'teacher')
            ->orderBy('users.name')
            ->get([
                'school_user.school_id',
                'users.id as user_id',
                'users.name',
                'users.nip',
            ]);

        return $teacherRecords->groupBy('school_id')->map(function ($records) {
            return $records->map(function ($record) {
                return [
                    'id' => $record->user_id,
                    'name' => $record->name,
                    'nip' => $record->nip,
                ];
            })->values();
        });
    }

    /**
     * Menyimpan jadwal supervisi baru ke sistem.
     * Melakukan pengecekan validitas data sekolah, guru, dan mencegah duplikasi jadwal.
     */
    public function store(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'school_id' => ['required','integer','exists:schools,id'],
            'teacher_id' => ['required','integer','exists:users,id'],
            'date' => ['required','date'],
            'title' => ['required','string','max:255'],
            'class_name' => ['required','string','max:50'],
            'notes' => ['nullable','string'],
        ]);
        
        // Validasi: Apakah sekolah ini dikelola supervisor?
        if (!$user->schools()->wherePivot('role','supervisor')->where('schools.id',$data['school_id'])->exists()) {
            return back()->withErrors(['school_id' => 'Sekolah ini tidak berada dalam pengelolaan Anda.'])->withInput();
        }
        
        // Validasi: Apakah guru terdaftar di sekolah ini?
        $belongs = DB::table('school_user')
            ->where('school_id',$data['school_id'])
            ->where('user_id',$data['teacher_id'])
            ->where('role','teacher')->exists();
        if (!$belongs) {
            return back()->withErrors(['teacher_id' => 'Guru tidak terdaftar pada sekolah ini.'])->withInput();
        }
        
        // Validasi: Judul unik per tanggal per supervisor (mencegah double entry tidak sengaja)
        $dupCreate = Schedule::where('supervisor_id', $user->id)
            ->whereDate('date', $data['date'])
            ->whereRaw('LOWER(title) = ?', [mb_strtolower($data['title'])])
            ->exists();
        if ($dupCreate) {
            return back()->withErrors(['title' => 'Judul jadwal pada tanggal tersebut sudah digunakan. Gunakan judul lain atau ubah tanggal.'])->withInput();
        }

        // Proteksi double-submit: jika dua request masuk bersamaan, unique constraint DB
        // akan menolak duplikat — tangkap dan tampilkan pesan ramah, bukan error 500.
        try {
            Schedule::create([
                'school_id' => $data['school_id'],
                'supervisor_id' => $user->id,
                'teacher_id' => $data['teacher_id'],
                'date' => $data['date'],
                'title' => $data['title'] ?? 'Sesi Supervisi',
                'class_name' => $data['class_name'],
                'remarks' => $data['notes'] ?? null,
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            if ($e->getCode() === '23505') { // unique_violation
                return back()->withErrors(['title' => 'Judul jadwal pada tanggal tersebut sudah digunakan. Gunakan judul lain atau ubah tanggal.'])->withInput();
            }
            throw $e;
        }
        return redirect()->route('supervisor.schedules')->with('success', 'Jadwal dibuat');
    }

    /**
     * Memperbarui detail jadwal supervisi yang sudah ada.
     */
    public function update(Request $request, Schedule $schedule)
    {
        $user = $request->user();
        // Pastikan supervisor yang mengubah adalah pemilik jadwal
        if ($schedule->supervisor_id !== $user->id) abort(403);
        
        $data = $request->validate([
            'school_id' => ['required','integer','exists:schools,id'],
            'teacher_id' => ['required','integer','exists:users,id'],
            'date' => ['required','date'],
            'title' => ['nullable','string','max:255'],
            'class_name' => ['required','string','max:50'],
            'notes' => ['nullable','string'],
        ]);
        
        if (!$user->schools()->wherePivot('role','supervisor')->where('schools.id',$data['school_id'])->exists()) {
            return back()->withErrors(['school_id' => 'Sekolah ini tidak berada dalam pengelolaan Anda.'])->withInput();
        }
        $belongs = DB::table('school_user')
            ->where('school_id',$data['school_id'])
            ->where('user_id',$data['teacher_id'])
            ->where('role','teacher')->exists();
        if (!$belongs) {
            return back()->withErrors(['teacher_id' => 'Guru tidak terdaftar pada sekolah ini.'])->withInput();
        }
        
        // Cek duplikasi judul selain jadwal ini sendiri
        $dupUpdate = Schedule::where('supervisor_id', $user->id)
            ->whereDate('date', $data['date'])
            ->whereRaw('LOWER(title) = ?', [mb_strtolower($data['title'])])
            ->where('id', '!=', $schedule->id)
            ->exists();
        if ($dupUpdate) {
            return back()->withErrors(['title' => 'Judul jadwal pada tanggal tersebut sudah digunakan. Gunakan judul lain atau ubah tanggal.'])->withInput();
        }
        
        // Mapping input 'notes' ke field database 'remarks'
        $payload = $data;
        $payload['remarks'] = $data['notes'] ?? null;
        unset($payload['notes']);

        // Proteksi race: tangkap unique violation dari constraint DB (double-submit paralel)
        try {
            $schedule->update($payload);
        } catch (\Illuminate\Database\QueryException $e) {
            if ($e->getCode() === '23505') { // unique_violation
                return back()->withErrors(['title' => 'Judul jadwal pada tanggal tersebut sudah digunakan. Gunakan judul lain atau ubah tanggal.'])->withInput();
            }
            throw $e;
        }
        return redirect()->route('supervisor.schedules')->with('success', 'Jadwal diperbarui');
    }

    /**
     * Menghapus jadwal supervisi dari sistem.
     */
    public function destroy(Request $request, Schedule $schedule)
    {
        $user = $request->user();
        if ($schedule->supervisor_id !== $user->id) abort(403);
        $schedule->delete();
        return redirect()->route('supervisor.schedules')->with('success', 'Jadwal dihapus');
    }

    /**
     * Menandai status jadwal menjadi "Sudah Dilaksanakan".
     */
    public function conduct(Request $request, Schedule $schedule)
    {
        $user = $request->user();
        if ($schedule->supervisor_id !== $user->id) abort(403);
        $schedule->conducted_at = now();
        $schedule->save();
        return redirect()->route('supervisor.schedules')->with('success', 'Jadwal ditandai telah dilaksanakan.');
    }

    /**
     * Menghasilkan laporan hasil supervisi dalam format PDF.
     */
    public function export(Request $request, Schedule $schedule)
    {
        $user = $request->user();
        if ($schedule->supervisor_id !== $user->id) abort(403);

        // Load data yang dibutuhkan di PDF
        $schedule->load(['school', 'supervisor', 'teacher', 'evaluations']);

        try {
            return SchedulePdfService::download(
                $schedule,
                'penilaian_supervisor_schedule_' . $schedule->id
            );
        } catch (Throwable $e) {
            report($e);
            return back()->with('error', 'Gagal membuat PDF. Silakan coba lagi.');
        }
    }

    /**
     * Mengunggah hasil evaluasi manual (File & Skor).
     * Digunakan jika metode penilaian yang dipilih tidak menggunakan sistem digital penuh.
     */
    public function uploadEvaluation(Request $request, Schedule $schedule)
    {
        $user = $request->user();
        if ($schedule->supervisor_id !== $user->id) abort(403);

        // Sanitisasi skor: ganti koma dengan titik untuk format desimal
        if ($request->has('scores')) {
            $scores = $request->input('scores');
            foreach ($scores as $key => $val) {
                 if (is_string($val) || is_numeric($val)) {
                    $scores[$key] = str_replace(',', '.', $val);
                 }
            }
            $request->merge(['scores' => $scores]);
        }

        $request->validate([
            'evaluation_file' => 'required|file|mimes:pdf,doc,docx|max:10240', // max 10MB
            'scores.rpp' => 'required|numeric|min:0|max:100',
            'scores.pembelajaran' => 'required|numeric|min:0|max:100',
            'scores.asesmen' => 'required|numeric|min:0|max:100',
        ]);

        // Hapus file lama jika ada dan replace dengan yang baru
        if ($schedule->uploaded_evaluation_file && \Storage::disk('public')->exists($schedule->uploaded_evaluation_file)) {
            \Storage::disk('public')->delete($schedule->uploaded_evaluation_file);
        }

        // Store new file
        $path = $request->file('evaluation_file')->store('evaluation_files', 'public');
        
        $schedule->uploaded_evaluation_file = $path;
        $schedule->evaluation_method = 'upload'; // Set metode ke 'upload' secara eksplisit
        $schedule->evaluated_at = now(); // Tandai sudah dinilai
        
        // Simpan skor manual
        $schedule->manual_rpp_score = $request->input('scores.rpp');
        $schedule->manual_pembelajaran_score = $request->input('scores.pembelajaran');
        $schedule->manual_asesmen_score = $request->input('scores.asesmen');
        
        $schedule->save();

        return redirect()->route('supervisor.schedules.assessment', $schedule)
            ->with('success', 'File hasil supervisi dan skor berhasil diupload');
    }

    /**
     * Mengunduh kembali file evaluasi manual yang pernah diunggah.
     */
    public function downloadEvaluation(Request $request, Schedule $schedule)
    {
        $user = $request->user();
        if ($schedule->supervisor_id !== $user->id) abort(403);

        if (!$schedule->uploaded_evaluation_file || !\Storage::disk('public')->exists($schedule->uploaded_evaluation_file)) {
            return redirect()->back()->withErrors(['file' => 'File tidak ditemukan']);
        }

        return \Storage::disk('public')->download($schedule->uploaded_evaluation_file);
    }

    /**
     * Mengganti mode penilaian (Digital System vs Upload Manual).
     */
    public function updateMethod(Request $request, Schedule $schedule)
    {
        $user = $request->user();
        if ($schedule->supervisor_id !== $user->id) abort(403);

        $request->validate([
            'evaluation_method' => 'required|in:manual,upload',
        ]);

        $schedule->evaluation_method = $request->evaluation_method;
        $schedule->save();

        return response()->json(['success' => true]);
    }

    // ------------------------------------------------------------------
    // IMPORT / EXPORT (bulk)
    // ------------------------------------------------------------------

    /**
     * Export Excel per jadwal (rincian nilai per item — sama seperti PDF).
     */
    public function exportExcel(Request $request, Schedule $schedule)
    {
        $user = $request->user();
        if ($schedule->supervisor_id !== $user->id) {
            abort(403);
        }
        $schedule->load(['school', 'supervisor', 'teacher', 'evaluations']);

        return (new ScheduleEvaluationExport($schedule))
            ->download('penilaian_schedule_'.$schedule->id.'.xlsx');
    }

    /**
     * Export rekap seluruh jadwal milik supervisor ke Excel.
     */
    public function exportAll(Request $request)
    {
        $user = $request->user();
        $schedules = Schedule::with(['school', 'teacher', 'evaluations'])
            ->where('supervisor_id', $user->id)
            ->orderByDesc('date')
            ->get();

        return (new SchedulesExport($schedules))->download('rekap-jadwal-supervisi.xlsx');
    }

    /**
     * Formulir import jadwal (CSV/XLSX).
     */
    public function importForm()
    {
        return view('supervisor.schedules.import');
    }

    /**
     * Proses file import jadwal.
     */
    public function importProcess(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx,xls'],
        ]);

        try {
            $sheets = \Maatwebsite\Excel\Facades\Excel::toArray(
                new \App\Imports\ArrayImport,
                $request->file('file')
            );
            $rows = BulkImportService::assocRows($sheets);
            if ($rows === []) {
                return back()->with('error', 'File kosong atau format kolom tidak sesuai template.');
            }

            $report = (new BulkImportService)->importSchedules($rows, $request->user());

            $message = 'Import selesai: '.count($report['success']).' berhasil, '.count($report['errors']).' gagal.';
            $status = $report['errors'] === [] ? 'success' : 'warning';

            return redirect()->route('supervisor.schedules')
                ->with($status, $message)
                ->with('import_report', $report);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Gagal import jadwal: '.$e->getMessage());
            return back()->with('error', 'Gagal membaca file. Pastikan format CSV/XLSX sesuai template.');
        }
    }

    /**
     * Template CSV import jadwal.
     */
    public function importTemplate()
    {
        return Csv::download('template-import-jadwal.csv', [
            'teacher_email', 'date', 'title', 'class_name', 'school_name',
        ], [
            ['siti@sekolah.id', '2026-05-12', 'Supervisi Semester 2', '6A', ''],
            ['budi@sekolah.id', '13-05-2026', 'Observasi Pembelajaran', '3A', 'SD Negeri 1'],
        ]);
    }

    /**
     * Formulir import skor manual hasil supervisi.
     */
    public function importScoresForm()
    {
        return view('supervisor.schedules.import-scores');
    }

    /**
     * Proses file import skor.
     */
    public function importScoresProcess(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx,xls'],
        ]);

        try {
            $sheets = \Maatwebsite\Excel\Facades\Excel::toArray(
                new \App\Imports\ArrayImport,
                $request->file('file')
            );
            $rows = BulkImportService::assocRows($sheets);
            if ($rows === []) {
                return back()->with('error', 'File kosong atau format kolom tidak sesuai template.');
            }

            $report = (new BulkImportService)->importScores($rows, $request->user());

            $message = 'Import skor selesai: '.count($report['success']).' berhasil, '.count($report['errors']).' gagal.';
            $status = $report['errors'] === [] ? 'success' : 'warning';

            return redirect()->route('supervisor.schedules')
                ->with($status, $message)
                ->with('import_report', $report);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Gagal import skor: '.$e->getMessage());
            return back()->with('error', 'Gagal membaca file. Pastikan format CSV/XLSX sesuai template.');
        }
    }

    /**
     * Template CSV import skor.
     */
    public function importScoresTemplate()
    {
        return Csv::download('template-import-skor.csv', [
            'teacher_email', 'date', 'title', 'rpp_score', 'pembelajaran_score', 'asesmen_score',
        ], [
            ['siti@sekolah.id', '2026-05-12', 'Supervisi Semester 2', '87.5', '90', '85'],
            ['budi@sekolah.id', '13-05-2026', 'Observasi Pembelajaran', '70', '', '80'],
        ]);
    }
}
