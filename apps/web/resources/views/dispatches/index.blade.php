@extends('layouts.app')

@section('title', 'Riwayat Pengiriman — Rajahemat')

@section('content')
    <div class="mb-6">
        <h1 class="text-2xl font-bold tracking-tight text-slate-900">Riwayat Pengiriman</h1>
        <p class="text-sm text-slate-600 mt-1">Tinjau hasil pengiriman per grup, alasan kegagalan, atau target yang perlu diperiksa (WIB).</p>
    </div>

    <div class="studio-card mb-6">
        <div class="studio-card-head">
            <span class="studio-card-title">
                <i class="fa-solid fa-filter text-sky-600" aria-hidden="true"></i>
                <span>Filter Riwayat</span>
            </span>
        </div>
        <div class="studio-card-body">
            <form method="GET" action="{{ route('dispatches.index') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                <select name="account_id" class="studio-input py-1.5 text-sm">
                    <option value="">Semua Akun</option>
                    @foreach ($accounts as $acc)
                        <option value="{{ $acc->id }}" @selected($filters['accountId'] === $acc->id)>{{ $acc->label }}</option>
                    @endforeach
                </select>

                <select name="status" class="studio-input py-1.5 text-sm">
                    <option value="">Semua Status</option>
                    @foreach (['pending' => 'Menunggu', 'processing' => 'Diproses', 'scheduled' => 'Terjadwal', 'sent' => 'Terkirim', 'failed' => 'Gagal', 'needs_check' => 'Perlu Dicek', 'cancelled' => 'Dibatalkan'] as $k => $v)
                        <option value="{{ $k }}" @selected($filters['status'] === $k)>{{ $v }}</option>
                    @endforeach
                </select>

                <input type="date" name="date_from" value="{{ $filters['dateFrom'] }}" class="studio-input py-1.5 text-sm font-mono">
                <input type="date" name="date_to" value="{{ $filters['dateTo'] }}" class="studio-input py-1.5 text-sm font-mono">

                <button type="submit" class="studio-btn-primary">
                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                    <span>Filter</span>
                </button>
            </form>
        </div>
    </div>

    <div class="space-y-3">
        @forelse ($dispatches as $dispatch)
            @php
                $counts = $dispatch->targets->countBy('status');
                $hasAlert = ($counts->get('needs_check', 0) > 0) || ($counts->get('failed', 0) > 0);
            @endphp
            <a href="{{ route('dispatches.show', $dispatch) }}"
               class="block studio-card hover:border-sky-400 transition {{ $hasAlert ? 'border-amber-300' : '' }}">
                <div class="px-5 py-4 flex flex-wrap items-center justify-between gap-3">
                    <div class="min-w-0">
                        <div class="text-sm font-bold text-slate-900 flex flex-wrap items-center gap-1.5">
                            <span class="font-mono text-sky-700">#{{ $dispatch->id }}</span>
                            <span>&middot; {{ $dispatch->account?->label }}</span>
                            <span class="px-2 py-0.5 rounded-full bg-[#F8FAFD] border border-[#DCE4F0] text-[11px] font-medium text-slate-600">
                                <i class="fa-solid {{ $dispatch->mode === 'scheduled' ? 'fa-calendar-check text-sky-600' : 'fa-bolt text-teal-600' }} mr-1" aria-hidden="true"></i>
                                ({{ $dispatch->mode === 'scheduled' ? 'Terjadwal' : 'Kirim Sekarang' }})
                            </span>
                            @if ($dispatch->parent_dispatch_id)
                                <span class="px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-700 text-[10px] font-semibold">Retry #{{ $dispatch->parent_dispatch_id }}</span>
                            @endif
                        </div>
                        <div class="text-xs text-slate-500 mt-1 font-mono">
                            Dikonfirmasi: {{ $dispatch->confirmed_at?->setTimezone($tz)->format('d M Y H:i') }} WIB
                            @if ($dispatch->scheduled_for_utc)
                                &middot; Jadwal: {{ $dispatch->scheduled_for_utc->setTimezone($tz)->format('d M Y H:i') }} WIB
                            @endif
                        </div>
                        @if ($dispatch->source_caption_excerpt)
                            <p class="text-xs text-slate-600 mt-1 line-clamp-1">{{ $dispatch->source_caption_excerpt }}</p>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center gap-1.5 text-[11px] font-semibold">
                        @if ($counts->get('sent')) <span class="px-2.5 py-0.5 rounded-full bg-teal-100 text-teal-800">{{ $counts->get('sent') }} Terkirim</span> @endif
                        @if ($counts->get('scheduled')) <span class="px-2.5 py-0.5 rounded-full bg-sky-100 text-sky-800">{{ $counts->get('scheduled') }} Terjadwal</span> @endif
                        @if ($counts->get('processing')) <span class="px-2.5 py-0.5 rounded-full bg-blue-100 text-blue-800">{{ $counts->get('processing') }} Diproses</span> @endif
                        @if ($counts->get('pending')) <span class="px-2.5 py-0.5 rounded-full bg-slate-200 text-slate-700">{{ $counts->get('pending') }} Menunggu</span> @endif
                        @if ($counts->get('needs_check')) <span class="px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800">{{ $counts->get('needs_check') }} Perlu Dicek</span> @endif
                        @if ($counts->get('failed')) <span class="px-2.5 py-0.5 rounded-full bg-rose-100 text-rose-800">{{ $counts->get('failed') }} Gagal</span> @endif
                        @if ($counts->get('cancelled')) <span class="px-2.5 py-0.5 rounded-full bg-slate-200 text-slate-600">{{ $counts->get('cancelled') }} Dibatalkan</span> @endif
                        <i class="fa-solid fa-chevron-right text-slate-400 ml-1" aria-hidden="true"></i>
                    </div>
                </div>
            </a>
        @empty
            <div class="bg-white border border-dashed border-[#C3D0E2] rounded-2xl p-10 text-center text-sm text-slate-500">
                <i class="fa-solid fa-clock-rotate-left text-3xl text-slate-300 mb-2" aria-hidden="true"></i>
                <div>Belum ada riwayat pengiriman yang cocok dengan filter ini.</div>
            </div>
        @endforelse
    </div>

    <div class="mt-6">
        {{ $dispatches->links() }}
    </div>
@endsection
