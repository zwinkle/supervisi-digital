<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

class GoogleController extends Controller
{
    /**
     * Memulai proses login/integrasi akun Google.
     * User akan diarahkan ke halaman izin Google untuk meminta akses profil dan email.
     */
    public function redirect(): RedirectResponse
    {
        // Jika user melakukan "Perbarui Izin" dari halaman profil,
        // kita ingin memastikan mereka kembali ke profile setelah auth.
        if (Auth::check()) {
            session()->put('url.intended', route('profile.index'));
        }

        $scopes = Config::get('services.google.scopes', []);
        $redirectUrl = Config::get('services.google.redirect');
        Log::debug('Google OAuth redirect URL', ['redirect' => $redirectUrl, 'scopes' => $scopes]);
        
        // Meminta akses 'offline' untuk mendapatkan Refresh Token
        // 'prompt' => 'consent' memaksa user menyetujui ulang agar refresh token rilis kembali
        return Socialite::driver('google')
            ->redirectUrl($redirectUrl)
            ->scopes($scopes)
            ->with(['prompt' => 'consent', 'access_type' => 'offline', 'include_granted_scopes' => 'true'])
            ->redirect();
    }

    /**
     * Menangani respon balik (callback) dari Google.
     * Method ini menangani tiga skenario: Login biasa, registrasi user baru, atau menghubungkan akun Google (Linking).
     */
    public function callback(): RedirectResponse
    {
        try {
            // Ambil data user dari Google (stateless karena kita maintain session sendiri)
            $googleUser = Socialite::driver('google')->stateless()->user();

            $expiresIn = $googleUser->expiresIn ?? null;
            $expiresAt = $expiresIn ? now()->addSeconds($expiresIn) : null;

            // KASUS 1: User Sedang Login (Menautkan Akun / Linking)
            // Jika user sudah login di aplikasi dan menekan tombol "Hubungkan Google", maka kita tautkan akunnya.
            if (Auth::check()) {
                $current = Auth::user();
                // Validasi: Email akun sekolah harus sama dengan email Google
                if (strcasecmp($googleUser->getEmail(), $current->email) !== 0) {
                    Log::warning('Google Link Failed: Email Mismatch', [
                        'user_id' => $current->id,
                        'user_email' => $current->email,
                        'google_email' => $googleUser->getEmail()
                    ]);
                    return redirect()->route('profile.index')
                        ->with('error', 'Tautkan akun Google yang sama dengan email terdaftar ('.$current->email.'). Email Google: '.$googleUser->getEmail());
                }
                
                // Cek apakah google_id ini sudah dipakai user lain (User A pakai Gmail X, User B coba pakai Gmail X juga)
                $existingUser = User::where('google_id', $googleUser->getId())
                    ->where('id', '!=', $current->id)
                    ->exists();
                    
                if ($existingUser) {
                    Log::warning('Google Link Failed: Google ID Collision', [
                        'user_id' => $current->id,
                        'google_id' => $googleUser->getId(),
                        'google_email' => $googleUser->getEmail()
                    ]);
                    return redirect()->route('profile.index')
                        ->with('error', 'Akun Google ini sudah ditautkan dengan pengguna lain. Silakan masuk menggunakan akun Google tersebut atau hubungi admin.');
                }

                // Update token ke akun saat ini.
                // Kita simpan refresh token jika Google memberikannya (biasanya hanya saat prompt consent).
                if (empty($current->name)) {
                    $current->name = $googleUser->getName() ?: $current->name;
                }
                $current->avatar = $googleUser->getAvatar() ?: $current->avatar;
                $current->google_id = $googleUser->getId();
                $current->google_access_token = $googleUser->token;
                
                if ($googleUser->refreshToken) {
                    $current->google_refresh_token = $googleUser->refreshToken;
                }
                $current->google_token_expires_at = $expiresAt;
                $current->google_email = $googleUser->getEmail() ?: $current->google_email;
                $current->save();
                
                return redirect()->route('profile.index')->with('success', 'Akun Google berhasil ditautkan.');
            }

            // KASUS 2: User Belum Login (Login via Google)
            // 1. Coba cari user berdasarkan Google ID mereka (paling akurat)
            $user = User::where('google_id', $googleUser->getId())->first();

            // 2. Jika tidak ketemu ID, cari berdasarkan Email (antisipasi user lama atau hasil invite admin)
            if (!$user) {
                $user = User::where('email', $googleUser->getEmail())->first();

                if ($user) {
                    // Ketemu via Email -> Artinya user sudah didaftarkan admin/diinvite sebelumnya.
                    // Hubungkan akun ini dengan Google ID sekarang agar login berikutnya lebih cepat.
                    $user->google_id = $googleUser->getId();
                } else {
                    // 3. Tidak ketemu ID maupun Email -> Cek apakah email ini punya undangan yang masih aktif.
                    // Sistem ini invite-only: user baru hanya boleh dibuat jika ada undangan tertunda untuk email tersebut.
                    $invite = \App\Models\Invitation::where('email', $googleUser->getEmail())
                        ->whereNull('used_at')
                        ->where(function ($q) {
                            $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                        })
                        ->latest()
                        ->first();

                    if (!$invite) {
                        Log::warning('Google login blocked: email tanpa undangan', ['email' => $googleUser->getEmail()]);
                        return redirect()->route('login')
                            ->withErrors(['email' => 'Akun Google ini belum terdaftar. Silakan hubungi admin untuk mendapatkan undangan.']);
                    }

                    // 4. Email terundang -> Register otomatis user baru sekaligus "mengonsumsi" undangan
                    // (menempelkan sekolah & metadata guru sesuai isi undangan).
                    $user = new User();
                    $user->email = $googleUser->getEmail();
                    $user->google_id = $googleUser->getId();
                    $user->is_admin = $invite->role === 'admin';

                    if ($invite->role === 'teacher') {
                        if (Schema::hasColumn('users', 'teacher_type')) {
                            $user->teacher_type = $invite->teacher_type;
                        }
                        if ($invite->teacher_type === 'subject') {
                            $user->subject = $invite->teacher_subject;
                        } elseif ($invite->teacher_type === 'class') {
                            $user->class_name = $invite->teacher_class;
                        }
                    }
                }
            }
            
            // Update data user (Profile & Tokens)
            if (empty($user->name)) {
                $user->name = $googleUser->getName() ?: $user->name;
            }
            $user->avatar = $googleUser->getAvatar() ?: $user->avatar;
            $user->google_access_token = $googleUser->token;
            
            if ($googleUser->refreshToken) {
                $user->google_refresh_token = $googleUser->refreshToken;
            }
            $user->google_token_expires_at = $expiresAt;
            $user->google_email = $googleUser->getEmail() ?: $user->google_email;
            
            // Set password random jika user baru tidak punya password (karena login via Google terus)
            if (empty($user->password)) {
                $user->password = Hash::make(Str::random(40));
            }
            
            $user->save();

            // Jika user baru lahir dari undangan, lampirkan sekolah sesuai undangan
            // dan tandai undangan sudah terpakai (update bersyarat, anti race condition).
            if (!empty($invite)) {
                foreach ((array) $invite->school_ids as $sid) {
                    if ($invite->role === 'supervisor') {
                        $user->schools()->syncWithoutDetaching([$sid => ['role' => 'supervisor']]);
                    } elseif ($invite->role === 'teacher') {
                        $user->schools()->attach((int) $sid, ['role' => 'teacher']);
                        break; // Guru hanya terikat pada satu sekolah induk
                    }
                }
                \App\Models\Invitation::where('id', $invite->id)
                    ->whereNull('used_at')
                    ->update(['used_at' => now()]);
            }

            // Login user ke sesi Laravel
            Auth::login($user, true);

            // Cek apakah data profil user sudah lengkap (NIP, Jenis Guru, Sekolah)
            // Ini penting untuk user baru agar data mereka valid sebelum menggunakan sistem.
            $hasTeacher = $user->schools()->wherePivot('role', 'teacher')->exists();
            $hasSupervisor = $user->schools()->wherePivot('role', 'supervisor')->exists();
            
            // Aturan: Jika dia Guru (walaupun juga Supervisor), dia wajib melengkapi data guru
            $requiresTeacherMeta = !$hasSupervisor || $hasTeacher;
            $resolvedTeacherType = $user->resolved_teacher_type;
            
            // Cek apakah data guru lengkap (Subject/Class)
            $missingTeacherMeta = $requiresTeacherMeta && (
                empty($resolvedTeacherType) ||
                ($resolvedTeacherType === 'subject' && empty($user->subject)) ||
                ($resolvedTeacherType === 'class' && empty($user->class_name))
            );

            $needsProfile = empty($user->nip) || $missingTeacherMeta;
            if ($needsProfile) {
                return redirect()->route('profile.complete.show')
                    ->with('info', 'Lengkapi profil Anda terlebih dahulu.');
            }

            return redirect()->intended('/');
        } catch (\Throwable $e) {
            Log::error('Google OAuth callback error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return redirect('/')->with('error', 'Login Google gagal. Coba lagi.');
        }
    }
}
