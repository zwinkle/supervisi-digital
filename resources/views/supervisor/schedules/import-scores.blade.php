@extends('layouts.app', ['title' => 'Import Skor Supervisi'])

@section('content')
<div class="mx-auto max-w-3xl space-y-10">
  <div class="flex items-start justify-between gap-4">
    <div class="space-y-3">
      <p class="text-xs font-medium uppercase tracking-[0.3em] text-slate-400">Jadwal Supervisi</p>
      <div class="space-y-1">
        <h1 class="text-3xl font-semibold text-slate-900">Import Skor (Bulk)</h1>
        <p class="text-sm text-slate-500">Isi skor manual (0–100) untuk banyak jadwal sekaligus dari file CSV/Excel. Jadwal dicari berdasarkan guru, tanggal, dan judul.</p>
      </div>
    </div>
    <x-back-button :href="route('supervisor.schedules')" label="Kembali" />
  </div>

  @if ($errors->any())
    <div class="rounded-xl border border-rose-200 bg-rose-50 p-5 text-sm text-rose-600 shadow-sm shadow-rose-100/60">
      <p class="font-semibold text-rose-500">Silakan perbaiki kesalahan berikut:</p>
      <ul class="mt-3 list-inside list-disc space-y-1">
        @foreach ($errors->all() as $error)
          <li>{{ $error }}</li>
        @endforeach
      </ul>
    </div>
  @endif

  <div class="space-y-6 rounded-xl border border-slate-200 bg-white p-6 shadow-md shadow-slate-200/40">
    <div>
      <h2 class="text-lg font-semibold text-slate-900">Format Kolom File</h2>
      <p class="mt-1 text-sm text-slate-500">Baris pertama adalah judul kolom (header).</p>
    </div>

    <div class="overflow-x-auto rounded-lg border border-slate-200">
      <table class="min-w-full divide-y divide-slate-200 text-sm">
        <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
          <tr>
            <th class="px-3 py-2">Kolom</th>
            <th class="px-3 py-2">Wajib?</th>
            <th class="px-3 py-2">Keterangan</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100 text-slate-600">
          <tr><td class="px-3 py-2 font-mono text-xs">teacher_email</td><td class="px-3 py-2">Ya</td><td class="px-3 py-2">Email guru pada jadwal</td></tr>
          <tr><td class="px-3 py-2 font-mono text-xs">date</td><td class="px-3 py-2">Ya</td><td class="px-3 py-2">Tanggal jadwal — <code class="rounded bg-slate-100 px-1">YYYY-MM-DD</code> atau <code class="rounded bg-slate-100 px-1">DD-MM-YYYY</code></td></tr>
          <tr><td class="px-3 py-2 font-mono text-xs">title</td><td class="px-3 py-2">Ya</td><td class="px-3 py-2">Judul jadwal</td></tr>
          <tr><td class="px-3 py-2 font-mono text-xs">rpp_score</td><td class="px-3 py-2">Opsional</td><td class="px-3 py-2">Skor RPP 0–100</td></tr>
          <tr><td class="px-3 py-2 font-mono text-xs">pembelajaran_score</td><td class="px-3 py-2">Opsional</td><td class="px-3 py-2">Skor pembelajaran 0–100</td></tr>
          <tr><td class="px-3 py-2 font-mono text-xs">asesmen_score</td><td class="px-3 py-2">Opsional</td><td class="px-3 py-2">Skor asesmen 0–100</td></tr>
        </tbody>
      </table>
    </div>

    <a href="{{ route('supervisor.schedules.import-scores-template') }}" class="inline-flex h-11 items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-600 shadow-md shadow-slate-200/60 transition-all duration-300 ease-in-out hover:border-indigo-200 hover:text-indigo-600">
      @include('layouts.partials.icon', ['name' => 'download', 'classes' => 'h-4 w-4 text-indigo-500'])
      Unduh Template CSV
    </a>
  </div>

  <form action="{{ route('supervisor.schedules.import-scores.process') }}" method="post" enctype="multipart/form-data" class="space-y-6 rounded-xl border border-slate-200 bg-white p-6 shadow-md shadow-slate-200/40">
    @csrf
    <div class="space-y-2">
      <label class="text-xs font-semibold uppercase tracking-wide text-slate-400">File CSV / Excel</label>
      <input type="file" name="file" accept=".csv,.txt,.xlsx,.xls" class="block w-full cursor-pointer rounded-xl border border-dashed border-slate-300 bg-slate-50 px-4 py-8 text-sm text-slate-500 file:mr-4 file:rounded-lg file:border-0 file:bg-indigo-600 file:px-4 file:py-2 file:text-sm file:font-semibold file:text-white hover:file:bg-indigo-500" required>
    </div>
    <button type="submit" class="inline-flex h-11 items-center gap-2 rounded-xl bg-indigo-600 hover:bg-indigo-500 px-5 py-2.5 text-sm font-semibold text-white shadow-md shadow-slate-200/60 transition-all duration-300 ease-in-out hover:opacity-90">
      @include('layouts.partials.icon', ['name' => 'upload', 'classes' => 'h-4 w-4 text-white'])
      Proses Import
    </button>
  </form>

  <div class="rounded-xl border border-sky-200 bg-sky-50 p-5 text-sm text-sky-700">
    <p class="font-semibold">Catatan</p>
    <ul class="mt-2 list-inside list-disc space-y-1 text-sky-600">
      <li>Import skor memakai metode penilaian <strong>manual</strong> — nilai instrumen (RPP/Pembelajaran/Asesmen per item) tidak terpengaruh.</li>
      <li>Kolom yang dikosongkan tidak mengubah skor lama.</li>
      <li>Predikat (Kurang/Cukup/Baik/Sangat Baik) dihitung otomatis dari skor.</li>
    </ul>
  </div>
</div>
@endsection
