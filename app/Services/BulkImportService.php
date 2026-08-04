<?php

namespace App\Services;

use App\Models\School;
use App\Models\Schedule;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Import massal data melalui file CSV/Excel.
 *
 * Setiap metode menerima baris asosiatif (header => nilai) dan mengembalikan
 * laporan per baris: ['success' => [pesan], 'errors' => [pesan]].
 * Satu baris gagal tidak membatalkan baris lain.
 */
class BulkImportService
{
    /** Password default bila kolom password dikosongkan pada import pengguna. */
    public const DEFAULT_PASSWORD = 'Supervisi123!';

    /**
     * Konversi baris numerik hasil Excel::toArray menjadi baris asosiatif
     * dengan kunci = header baris pertama.
     *
     * @param  array  $sheets  output Excel::toArray(new ToArray, $file)
     * @return array<int, array<string, mixed>>
     */
    public static function assocRows(array $sheets): array
    {
        $rows = [];
        foreach ($sheets as $sheet) {
            if (empty($sheet)) {
                continue;
            }
            $header = array_map(
                fn ($h) => strtolower(trim((string) $h)),
                array_values($sheet[0])
            );
            foreach (array_slice($sheet, 1) as $line) {
                $line = array_values($line);
                $assoc = [];
                foreach ($header as $i => $key) {
                    $assoc[$key] = $line[$i] ?? null;
                }
                // Lewati baris yang benar-benar kosong
                if (implode('', array_map('trim', array_map('strval', $assoc))) === '') {
                    continue;
                }
                $rows[] = $assoc;
            }
        }
        return $rows;
    }

    /**
     * Import pengguna (guru/supervisor/admin) — dipakai admin.
     *
     * Kolom: nama, email, password?, nip?, role?, teacher_type?, subject?,
     *        class_name?, school_name?  (role default: teacher;
     *        school_name untuk supervisor boleh multi dipisah '|')
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{success: array<int,string>, errors: array<int,string>}
     */
    public function importUsers(array $rows): array
    {
        $report = ['success' => [], 'errors' => []];
        $seen = [];

        foreach ($rows as $no => $r) {
            $line = $no + 2; // baris file (mulai header di baris 1)
            $name = trim((string) ($r['nama'] ?? ''));
            $email = strtolower(trim((string) ($r['email'] ?? '')));
            $role = strtolower(trim((string) ($r['role'] ?? 'teacher')));
            $nip = trim((string) ($r['nip'] ?? ''));

            try {
                if ($name === '' || $email === '') {
                    throw new \RuntimeException('Kolom "nama" dan "email" wajib diisi.');
                }
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new \RuntimeException("Email tidak valid: {$email}");
                }
                if (!in_array($role, ['teacher', 'supervisor', 'admin'], true)) {
                    throw new \RuntimeException("Role tidak dikenal: {$role} (pakai teacher/supervisor/admin).");
                }
                if (User::where('email', $email)->exists()) {
                    throw new \RuntimeException("Email sudah terdaftar: {$email}");
                }
                if (isset($seen[$email])) {
                    throw new \RuntimeException("Email duplikat dalam file: {$email}");
                }
                $seen[$email] = true;

                $user = new User();
                $user->name = $name;
                $user->email = $email;
                $user->password = Hash::make((string) ($r['password'] ?? '') !== ''
                    ? $r['password']
                    : self::DEFAULT_PASSWORD);
                $user->is_admin = $role === 'admin';
                $user->nip = $nip !== '' ? $nip : null;

                if ($role === 'teacher') {
                    $type = strtolower(trim((string) ($r['teacher_type'] ?? '')));
                    if (!in_array($type, ['subject', 'class'], true)) {
                        throw new \RuntimeException('teacher_type harus "subject" atau "class".');
                    }
                    $user->teacher_type = $type;
                    if ($type === 'subject') {
                        $user->subject = trim((string) ($r['subject'] ?? ''));
                        $user->class_name = null;
                    } else {
                        $user->class_name = trim((string) ($r['class_name'] ?? ''));
                        $user->subject = null;
                    }

                    $schoolName = trim((string) ($r['school_name'] ?? ''));
                    if ($schoolName === '') {
                        throw new \RuntimeException('Guru wajib mengisi "school_name".');
                    }
                    $school = School::whereRaw('LOWER(name) = ?', [mb_strtolower($schoolName)])->first();
                    if (!$school) {
                        throw new \RuntimeException("Sekolah tidak ditemukan: {$schoolName}");
                    }
                    $user->save();
                    $user->schools()->attach($school->id, ['role' => 'teacher']);
                    $report['success'][] = "Baris {$line}: guru {$name} dibuat di {$school->name}.";
                } elseif ($role === 'supervisor') {
                    $schoolNames = array_filter(array_map('trim', explode('|', (string) ($r['school_name'] ?? ''))));
                    if ($schoolNames === []) {
                        throw new \RuntimeException('Supervisor wajib mengisi "school_name" (pisah banyak sekolah dengan |).');
                    }
                    $schools = School::where(function ($q) use ($schoolNames) {
                        foreach ($schoolNames as $name) {
                            $q->orWhereRaw('LOWER(name) = ?', [mb_strtolower($name)]);
                        }
                    })->get();

                    $found = collect($schoolNames)->map(fn ($n) => mb_strtolower($n));
                    $resolved = $schools->map(fn ($s) => mb_strtolower($s->name));
                    $missing = $found->diff($resolved);
                    if ($missing->isNotEmpty()) {
                        throw new \RuntimeException('Sekolah tidak ditemukan: '.$missing->implode(', '));
                    }
                    $user->save();
                    foreach ($schools as $school) {
                        $user->schools()->attach($school->id, ['role' => 'supervisor']);
                    }
                    $report['success'][] = "Baris {$line}: supervisor {$name} dibuat untuk ".$schools->pluck('name')->implode(', ').'.';
                } else {
                    $user->save();
                    $report['success'][] = "Baris {$line}: admin {$name} dibuat.";
                }
            } catch (\Throwable $e) {
                $report['errors'][] = "Baris {$line}: {$e->getMessage()}";
            }
        }

        return $report;
    }

    /**
     * Import jadwal supervisi — dipakai supervisor.
     *
     * Kolom: teacher_email, date (Y-m-d atau d-m-Y), title, class_name?,
     *        school_name? (opsional — harus sekolah yang diawasi).
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  User  $supervisor
     * @return array{success: array<int,string>, errors: array<int,string>}
     */
    public function importSchedules(array $rows, User $supervisor): array
    {
        $report = ['success' => [], 'errors' => []];

        $supervisedSchoolIds = $supervisor->schools()
            ->where('school_user.role', 'supervisor')->pluck('schools.id');

        foreach ($rows as $no => $r) {
            $line = $no + 2;
            $email = strtolower(trim((string) ($r['teacher_email'] ?? '')));
            $dateRaw = trim((string) ($r['date'] ?? ''));
            $title = trim((string) ($r['title'] ?? ''));
            $className = trim((string) ($r['class_name'] ?? ''));
            $schoolName = trim((string) ($r['school_name'] ?? ''));

            try {
                if ($email === '' || $dateRaw === '' || $title === '') {
                    throw new \RuntimeException('Kolom teacher_email, date, dan title wajib diisi.');
                }

                // Parse tanggal: Y-m-d atau d-m-Y (ketat — cek round-trip)
                $date = \DateTime::createFromFormat('Y-m-d', $dateRaw);
                if ($date && $date->format('Y-m-d') !== $dateRaw) {
                    $date = null;
                }
                if (!$date) {
                    $date = \DateTime::createFromFormat('d-m-Y', $dateRaw);
                    if ($date && $date->format('d-m-Y') !== $dateRaw) {
                        $date = null;
                    }
                }
                if (!$date) {
                    throw new \RuntimeException("Format tanggal tidak dikenal: {$dateRaw} (pakai YYYY-MM-DD atau DD-MM-YYYY).");
                }

                $teacher = User::where('email', $email)->first();
                if (!$teacher) {
                    throw new \RuntimeException("Guru tidak terdaftar: {$email}");
                }

                // Sekolah tujuan: yang diisi (harus diawasi) atau sekolah guru yang juga diawasi supervisor
                $schoolId = null;
                if ($schoolName !== '') {
                    $school = School::whereRaw('LOWER(name) = ?', [mb_strtolower($schoolName)])->first();
                    if (!$school) {
                        throw new \RuntimeException("Sekolah tidak ditemukan: {$schoolName}");
                    }
                    if (!$supervisedSchoolIds->contains($school->id)) {
                        throw new \RuntimeException("Anda tidak mengawasi sekolah: {$schoolName}");
                    }
                    $schoolId = $school->id;
                } else {
                    $candidate = $teacher->schools()
                        ->where('school_user.role', 'teacher')
                        ->whereIn('schools.id', $supervisedSchoolIds)
                        ->first();
                    if (!$candidate) {
                        throw new \RuntimeException("Guru {$email} tidak berada di sekolah yang Anda awasi.");
                    }
                    $schoolId = $candidate->id;
                }

                // Guru harus guru di sekolah tujuan
                if (!$teacher->schools()->where('school_user.role', 'teacher')->where('schools.id', $schoolId)->exists()) {
                    throw new \RuntimeException("Guru {$email} bukan guru di sekolah tersebut.");
                }

                // Anti duplikat (unique constraint: supervisor_id, date, title)
                $dup = Schedule::where('supervisor_id', $supervisor->id)
                    ->where('date', $date->format('Y-m-d'))
                    ->where('title', $title)
                    ->exists();
                if ($dup) {
                    throw new \RuntimeException("Jadwal duplikat pada tanggal {$date->format('Y-m-d')} judul \"{$title}\".");
                }

                $schedule = new Schedule();
                $schedule->uuid = (string) Str::uuid();
                $schedule->school_id = $schoolId;
                $schedule->supervisor_id = $supervisor->id;
                $schedule->teacher_id = $teacher->id;
                $schedule->date = $date->format('Y-m-d');
                $schedule->title = $title;
                $schedule->class_name = $className !== '' ? $className : null;
                $schedule->save();

                $report['success'][] = "Baris {$line}: jadwal \"{$title}\" ({$date->format('Y-m-d')}) untuk {$teacher->name} dibuat.";
            } catch (\Throwable $e) {
                $report['errors'][] = "Baris {$line}: {$e->getMessage()}";
            }
        }

        return $report;
    }

    /**
     * Import skor manual hasil supervisi — dipakai supervisor.
     *
     * Kolom: teacher_email, date, title, rpp_score?, pembelajaran_score?,
     *        asesmen_score? (0–100, boleh kosong). Jadwal dicari berdasarkan
     *        (supervisor, teacher_email, date, title).
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  User  $supervisor
     * @return array{success: array<int,string>, errors: array<int,string>}
     */
    public function importScores(array $rows, User $supervisor): array
    {
        $report = ['success' => [], 'errors' => []];

        foreach ($rows as $no => $r) {
            $line = $no + 2;
            $email = strtolower(trim((string) ($r['teacher_email'] ?? '')));
            $dateRaw = trim((string) ($r['date'] ?? ''));
            $title = trim((string) ($r['title'] ?? ''));

            try {
                if ($email === '' || $dateRaw === '' || $title === '') {
                    throw new \RuntimeException('Kolom teacher_email, date, dan title wajib diisi.');
                }
                $date = \DateTime::createFromFormat('Y-m-d', $dateRaw);
                if ($date && $date->format('Y-m-d') !== $dateRaw) {
                    $date = null;
                }
                if (!$date) {
                    $date = \DateTime::createFromFormat('d-m-Y', $dateRaw);
                    if ($date && $date->format('d-m-Y') !== $dateRaw) {
                        $date = null;
                    }
                }
                if (!$date) {
                    throw new \RuntimeException("Format tanggal tidak dikenal: {$dateRaw}");
                }

                $teacher = User::where('email', $email)->first();
                if (!$teacher) {
                    throw new \RuntimeException("Guru tidak terdaftar: {$email}");
                }

                $schedule = Schedule::where('supervisor_id', $supervisor->id)
                    ->where('teacher_id', $teacher->id)
                    ->where('date', $date->format('Y-m-d'))
                    ->where('title', $title)
                    ->first();
                if (!$schedule) {
                    throw new \RuntimeException("Jadwal tidak ditemukan untuk {$email} / {$dateRaw} / \"{$title}\".");
                }

                $scores = [];
                foreach (['rpp', 'pembelajaran', 'asesmen'] as $type) {
                    $raw = trim((string) ($r[$type.'_score'] ?? ''));
                    if ($raw === '') {
                        $scores[$type] = null;
                        continue;
                    }
                    $val = (float) str_replace(',', '.', $raw);
                    if ($val < 0 || $val > 100) {
                        throw new \RuntimeException("Skor {$type} harus 0–100 (diterima: {$raw}).");
                    }
                    $scores[$type] = $val;
                }

                if ($scores['rpp'] === null && $scores['pembelajaran'] === null && $scores['asesmen'] === null) {
                    throw new \RuntimeException('Minimal satu skor (rpp/pembelajaran/asesmen_score) diisi.');
                }

                $schedule->manual_rpp_score = $scores['rpp'];
                $schedule->manual_pembelajaran_score = $scores['pembelajaran'];
                $schedule->manual_asesmen_score = $scores['asesmen'];
                $schedule->evaluation_method = 'manual';
                $schedule->save();

                $report['success'][] = "Baris {$line}: skor jadwal \"{$title}\" ({$teacher->name}) diperbarui.";
            } catch (\Throwable $e) {
                $report['errors'][] = "Baris {$line}: {$e->getMessage()}";
            }
        }

        return $report;
    }
}
