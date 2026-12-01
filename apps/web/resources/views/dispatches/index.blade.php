@extends('layouts.app')

@section('title', 'Riwayat Pengiriman — Rajahemat')

@section('content')
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-slate-900">Riwayat Pengiriman</h1>
        <p class="text-sm text-slate-600 mt-1">Tinjau hasil pengiriman per grup, alasan kegagalan, atau target yang perlu diperiksa (WIB).</p>
    </div>

    <form method="GET" action="{{ route('dispatches.index') }}" class="bg-white border border-slate-200 rounded-2xl p-4 mb-6 shadow-sm grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
        <select name="account_id" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
            <option value="">Semua Akun</option>
            @foreach ($accounts as $acc)
                <option value="{{ $acc->id }}" @selected($filters['accountId'] === $acc->id)>{{ $acc->label }}</option>
            @endforeach
        </select>

        <select name="status" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
            <option value="">Semua Status</option>
            @foreach (['pending' => 'Menunggu', 'processing' => 'Diproses', 'scheduled' => 'Terjadwal', 'sent' => 'Terkirim', 'failed' => 'Gagal', 'needs_check' => 'Perlu Dicek', 'cancelled' => 'Dibatalkan'] as $k => $v)
                <option value="{{ $k }}" @selected($filters['status'] === $k)>{{ $v }}</option>
            @endforeach
        </select>

        <input type="date" name="date_from" value="{{ $filters['dateFrom'] }}" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
        <input type="date" name="date_to" value="{{ $filters['dateTo'] }}" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">

        <button type="submit" class="rounded-lg bg-slate-900 hover:bg-slate-800 text-white text-sm font-medium px-4 py-1.5">
            Filter
        </button>
    </form>

    <div class="space-y-3">
        @forelse ($dispatches as $dispatch)
            @php
                $counts = $dispatch->targets->countBy('status');
            @endphp
            <a href="{{ route('dispatches.show', $dispatch) }}"
               class="block bg-white border border-slate-200 hover:border-emerald-400 rounded-2xl p-4 shadow-sm transition">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <div class="text-sm font-semibold text-slate-900">
                            #{{ $dispatch->id }} &middot; {{ $dispatch->account?->label }}
                            <span class="ml-1 text-xs font-normal text-slate-500">
                                ({{ $dispatch->mode === 'scheduled' ? 'Terjadwal' : 'Kirim Sekarang' }})
                            </span>
                            @if ($dispatch->parent_dispatch_id)
                                <span class="ml-1 px-2 py-0.5 rounded bg-indigo-50 text-indigo-700 text-[10px]">Retry #{{ $dispatch->parent_dispatch_id }}</span>
                            @endif
                        </div>
                        <div class="text-xs text-slate-500 mt-0.5">
                            Dikonfirmasi: {{ $dispatch->confirmed_at?->setTimezone($tz)->format('d M Y H:i') }} WIB
                            @if ($dispatch->scheduled_for_utc)
                                &middot; Jadwal: {{ $dispatch->scheduled_for_utc->setTimezone($tz)->format('d M Y H:i') }} WIB
                            @endif
                        </div>
                        @if ($dispatch->source_caption_excerpt)
                            <p class="text-xs text-slate-600 mt-1 line-clamp-1">{{ $dispatch->source_caption_excerpt }}</p>
                        @endif
                    </div>

                    <div class="flex flex-wrap gap-1.5 text-[11px] font-medium">
                        @if ($counts->get('sent')) <span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800">{{ $counts->get('sent') }} Terkirim</span> @endif
                        @if ($counts->get('scheduled')) <span class="px-2 py-0.5 rounded-full bg-sky-100 text-sky-800">{{ $counts->get('scheduled') }} Terjadwal</span> @endif
                        @if ($counts->get('processing')) <span class="px-2 py-0.5 rounded-full bg-blue-100 text-blue-800">{{ $counts->get('processing') }} Diproses</span> @endif
                        @if ($counts->get('pending')) <span class="px-2 py-0.5 rounded-full bg-slate-100 text-slate-700">{{ $counts->get('pending') }} Menunggu</span> @endif
                        @if ($counts->get('needs_check')) <span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-800">{{ $counts->get('needs_check') }} Perlu Dicek</span> @endif
                        @if ($counts->get('failed')) <span class="px-2 py-0.5 rounded-full bg-rose-100 text-rose-800">{{ $counts->get('failed') }} Gagal</span> @endif
                        @if ($counts->get('cancelled')) <span class="px-2 py-0.5 rounded-full bg-slate-200 text-slate-600">{{ $counts->get('cancelled') }} Dibatalkan</span> @endif
                    </div>
                </div>
            </a>
        @empty
            <div class="bg-white border border-dashed border-slate-300 rounded-2xl p-8 text-center text-sm text-slate-500">
                Belum ada riwayat pengiriman yang cocok dengan filter ini.
            </div>
        @endforelse
    </div>

    <div class="mt-6">
        {{ $dispatches->links() }}
    </div>
@endsection
