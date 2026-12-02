@extends('layouts.app')

@section('title', "Detail Batch Join #{$batch->id} — Rajahemat")

@section('content')
    <div class="mb-4 flex items-center justify-between gap-2">
        <a href="{{ route('group-joins.index') }}" class="text-xs text-slate-500 hover:text-slate-700">&larr; Kembali ke Join Grup</a>
        <a href="{{ route('group-joins.show', $batch) }}" class="px-3 py-1.5 rounded-lg bg-white border border-slate-300 hover:bg-slate-50 text-xs font-medium text-slate-700">
            Muat Ulang Status
        </a>
    </div>

    <div class="bg-white border border-slate-200 rounded-2xl p-5 shadow-sm mb-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <h1 class="text-xl font-bold text-slate-900">Batch Join #{{ $batch->id }}</h1>
                <div class="text-xs text-slate-500 mt-1">
                    Dibuat: {{ $batch->created_at?->setTimezone($tz)->format('d M Y, H:i') }} WIB
                    &middot; {{ $batch->total_links }} link unik &times; {{ $batch->total_accounts }} akun
                </div>

                <div class="flex flex-wrap gap-1.5 mt-3 text-xs font-medium">
                    @if ($counts->get('joined')) <span class="px-2.5 py-1 rounded-full bg-emerald-100 text-emerald-800">{{ $counts->get('joined') }} Berhasil Join</span> @endif
                    @if ($counts->get('already_member')) <span class="px-2.5 py-1 rounded-full bg-sky-100 text-sky-800">{{ $counts->get('already_member') }} Sudah Bergabung</span> @endif
                    @if ($counts->get('join_request_sent')) <span class="px-2.5 py-1 rounded-full bg-indigo-100 text-indigo-800">{{ $counts->get('join_request_sent') }} Menunggu Persetujuan</span> @endif
                    @if ($counts->get('processing')) <span class="px-2.5 py-1 rounded-full bg-blue-100 text-blue-800">{{ $counts->get('processing') }} Memproses</span> @endif
                    @if ($counts->get('pending')) <span class="px-2.5 py-1 rounded-full bg-slate-100 text-slate-700">{{ $counts->get('pending') }} Menunggu</span> @endif
                    @if ($counts->get('failed')) <span class="px-2.5 py-1 rounded-full bg-rose-100 text-rose-800">{{ $counts->get('failed') }} Gagal</span> @endif
                    @if ($counts->get('cancelled')) <span class="px-2.5 py-1 rounded-full bg-slate-200 text-slate-600">{{ $counts->get('cancelled') }} Dibatalkan</span> @endif
                </div>
            </div>

            @if ($hasPending)
                <form method="POST" action="{{ route('group-joins.cancel-pending', $batch) }}"
                      onsubmit="return confirm('Batalkan semua antrean join yang masih berstatus Menunggu pada batch ini?')">
                    @csrf
                    <button type="submit" class="px-3.5 py-2 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-xs font-medium">
                        Batalkan Sisa Menunggu
                    </button>
                </form>
            @endif
        </div>
    </div>

    <div class="space-y-3">
        @foreach ($batch->items as $item)
            @php
                $badge = match ($item->status) {
                    'pending' => ['Menunggu', 'bg-slate-100 text-slate-700'],
                    'processing' => ['Memproses', 'bg-blue-100 text-blue-800'],
                    'joined' => ['Berhasil Join', 'bg-emerald-100 text-emerald-800'],
                    'already_member' => ['Sudah Bergabung', 'bg-sky-100 text-sky-800'],
                    'join_request_sent' => ['Menunggu Persetujuan Admin', 'bg-indigo-100 text-indigo-800'],
                    'failed' => ['Gagal', 'bg-rose-100 text-rose-800'],
                    'cancelled' => ['Dibatalkan', 'bg-slate-200 text-slate-600'],
                    default => [$item->status, 'bg-slate-100 text-slate-700'],
                };
            @endphp
            <div class="bg-white border border-slate-200 rounded-2xl p-4 shadow-sm">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="px-2 py-0.5 rounded bg-slate-100 text-slate-700 text-xs font-semibold">
                                {{ $item->account?->label ?? 'Akun' }}
                            </span>
                            <span class="font-mono text-xs text-slate-800 break-all">{{ $item->normalized_link }}</span>
                        </div>
                        <div class="text-xs text-slate-500 mt-1">
                            @if ($item->resolved_chat_title)
                                Grup: <strong class="text-slate-700">{{ $item->resolved_chat_title }}</strong>
                            @endif
                            @if ($item->resolved_chat_id)
                                &middot; Chat ID {{ $item->resolved_chat_id }}
                            @endif
                            @if ($item->completed_at)
                                &middot; Selesai {{ $item->completed_at->setTimezone($tz)->format('d M H:i:s') }} WIB
                            @endif
                        </div>
                        @if ($item->error_message)
                            <div class="mt-2 text-xs text-rose-700 bg-rose-50 border border-rose-200 rounded-lg px-3 py-1.5">
                                @if ($item->error_code) <strong>{{ $item->error_code }}:</strong> @endif {{ $item->error_message }}
                            </div>
                        @endif
                    </div>

                    <span class="px-2.5 py-1 rounded-full text-xs font-medium shrink-0 {{ $badge[1] }}">
                        {{ $badge[0] }}
                    </span>
                </div>
            </div>
        @endforeach
    </div>
@endsection
