@php($report = session('import_report'))
@if (is_array($report) && (isset($report['success']) || isset($report['errors'])))
  @php($okCount = count($report['success'] ?? []))
  @php($errCount = count($report['errors'] ?? []))
  <div class="rounded-xl border {{ $errCount ? 'border-amber-200 bg-amber-50' : 'border-emerald-200 bg-emerald-50' }} p-5 shadow-sm">
    <div class="flex flex-wrap items-center gap-2 text-sm font-semibold {{ $errCount ? 'text-amber-700' : 'text-emerald-700' }}">
      <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5">
        @if ($errCount)
          <path d="M10.3 4.3 2.7 18a1.5 1.5 0 0 0 1.3 2.2h16a1.5 1.5 0 0 0 1.3-2.2L13.7 4.3a1.5 1.5 0 0 0-2.6 0z"></path><path d="M12 9.5v4.5"></path><circle cx="12" cy="16.5" r="0.7" fill="currentColor" stroke="none"></circle>
        @else
          <circle cx="12" cy="12" r="9"></circle><path d="m9 12.5 2.2 2.2 4.3-4.3"></path>
        @endif
      </svg>
      <span>Laporan Import: {{ $okCount }} berhasil, {{ $errCount }} gagal</span>
    </div>

    @if ($errCount)
      <div class="mt-4">
        <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-amber-600">Baris gagal (perbaiki & ulangi)</p>
        <ul class="max-h-56 space-y-1.5 overflow-y-auto rounded-lg bg-white/70 p-3 text-sm text-slate-700">
          @foreach ($report['errors'] as $error)
            <li class="flex items-start gap-2">
              <span class="mt-0.5 h-1.5 w-1.5 shrink-0 rounded-full bg-rose-400"></span>
              {{ $error }}
            </li>
          @endforeach
        </ul>
      </div>
    @endif

    @if ($okCount)
      <details class="mt-4">
        <summary class="cursor-pointer text-xs font-semibold uppercase tracking-wide text-slate-500">Lihat baris yang berhasil ({{ $okCount }})</summary>
        <ul class="mt-2 max-h-40 space-y-1 overflow-y-auto rounded-lg bg-white/70 p-3 text-sm text-slate-600">
          @foreach ($report['success'] as $msg)
            <li>{{ $msg }}</li>
          @endforeach
        </ul>
      </details>
    @endif
  </div>
@endif
