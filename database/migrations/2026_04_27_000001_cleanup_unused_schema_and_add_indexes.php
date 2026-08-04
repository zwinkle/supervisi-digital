<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bersihkan skema yang tidak terpakai dan tambahkan index untuk query yang sering dijalankan.
     *
     * - Drop tabel `notes` & `activity_logs` (0 baris, tidak ada kode yang menggunakannya).
     * - Drop kolom mati: users.google_email (redundan dengan email), schedules.description
     *   (tidak pernah diisi/dipakai), submissions.asesmen_file_id & administrasi_file_id
     *   (digantikan oleh submission_documents).
     * - Tambahkan index pada kolom FK yang dipakai di query (PostgreSQL tidak membuat
     *   index otomatis untuk foreign key, berbeda dengan MySQL).
     */
    public function up(): void
    {
        // 1. Hapus tabel yang tidak terpakai
        Schema::dropIfExists('notes');
        Schema::dropIfExists('activity_logs');

        // 2. Hapus kolom mati (google_email sengaja dipertahankan — dipakai GoogleController & UI)
        Schema::table('schedules', function (Blueprint $table) {
            $table->dropColumn('description');
        });

        Schema::table('submissions', function (Blueprint $table) {
            $table->dropColumn(['asesmen_file_id', 'administrasi_file_id']);
        });

        // 3. Index untuk query yang sering dijalankan
        Schema::table('schedules', function (Blueprint $table) {
            $table->index('teacher_id'); // dashboard guru: WHERE teacher_id = ?
        });

        Schema::table('files', function (Blueprint $table) {
            $table->index('schedule_id'); // daftar berkas per jadwal
            $table->index('owner_user_id');
        });

        Schema::table('submissions', function (Blueprint $table) {
            $table->index('teacher_id'); // riwayat submisi per guru
        });

        Schema::table('submission_documents', function (Blueprint $table) {
            $table->index('submission_id'); // daftar dokumen per submisi
        });

        Schema::table('invitations', function (Blueprint $table) {
            $table->index('used_at'); // daftar undangan aktif/terpakai (whereNull/whereNotNull)
        });
    }

    public function down(): void
    {
        // 1. Kembalikan index
        Schema::table('invitations', function (Blueprint $table) {
            $table->dropIndex(['used_at']);
        });

        Schema::table('submission_documents', function (Blueprint $table) {
            $table->dropIndex(['submission_id']);
        });

        Schema::table('submissions', function (Blueprint $table) {
            $table->dropIndex(['teacher_id']);
        });

        Schema::table('files', function (Blueprint $table) {
            $table->dropIndex(['owner_user_id']);
            $table->dropIndex(['schedule_id']);
        });

        Schema::table('schedules', function (Blueprint $table) {
            $table->dropIndex(['teacher_id']);
        });

        // 2. Kembalikan kolom mati
        Schema::table('submissions', function (Blueprint $table) {
            $table->foreignId('asesmen_file_id')->nullable()->after('video_file_id');
            $table->foreignId('administrasi_file_id')->nullable()->after('asesmen_file_id');
        });

        Schema::table('schedules', function (Blueprint $table) {
            $table->text('description')->nullable()->after('title');
        });

        // 3. Kembalikan tabel yang di-drop (struktur kosong)
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('school_id')->nullable()->constrained('schools')->nullOnDelete();
            $table->foreignId('schedule_id')->nullable()->constrained('schedules')->nullOnDelete();
            $table->string('action');
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->index(['school_id', 'schedule_id']);
        });

        Schema::create('notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_id')->constrained('schedules')->cascadeOnDelete();
            $table->foreignId('supervisor_id')->constrained('users')->cascadeOnDelete();
            $table->text('content');
            $table->text('follow_up')->nullable();
            $table->timestamps();
        });
    }
};
