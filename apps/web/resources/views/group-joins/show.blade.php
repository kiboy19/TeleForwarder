@extends('layouts.app')

@section('title', "Detail Batch Join #{$batch->id} — Rajahemat")

@section('content')
    <div class="mb-4 flex items-center justify-between gap-2">
        <a href="{{ route('group-joins.index') }}" class="inline-flex items-center gap-1.5 text-xs font-semibold text-sky-700 hover:text-sky-800">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
            <span>Kembali ke Join Grup</span>
        </a>
        <a href="{{ route('group-joins.show', $batch) }}" class="studio-btn-outline">
            <i class="fa-solid fa-arrows-rotate text-sky-600" aria-hidden="true"></i>
            <span>Muat Ulang Status</span>
        </a>
    </div>

    <div class="studio-card mb-6">
        <div class="studio-card-head">
            <div>
                <h1 class="text-lg sm:text-xl font-bold text-slate-900">
                    <i class="fa-solid fa-user-plus text-sky-600 mr-1.5" aria-hidden="true"></i>Batch Join #{{ $batch->id }}
                </h1>
                <div class="text-xs text-slate-500 mt-0.5">
                    Dibuat: {{ $batch->created_at?->setTimezone($tz)->format('d M Y, H:i') }} WIB
                    &middot; {{ $batch->total_links }} link unik &times; {{ $batch->total_accounts }} akun
                </div>
            </div>

            @if ($hasPending)
                <form method="POST" action="{{ route('group-joins.cancel-pending', $batch) }}"
                      onsubmit="return confirm('Batalkan semua antrean join yang masih berstatus Menunggu pada batch ini?')">
                    @csrf
                    <button type="submit" class="studio-btn-danger">
                        <i class="fa-solid fa-ban" aria-hidden="true"></i>
                        <span>Batalkan Sisa Menunggu</span>
                    </button>
                </form>
            @endif
        </div>
        <div class="studio-card-body py-3.5">
            <div class="flex flex-wrap gap-1.5 text-xs font-semibold">
                @if ($counts->get('joined')) <span class="px-2.5 py-1 rounded-full bg-teal-100 text-teal-800">{{ $counts->get('joined') }} Berhasil Join</span> @endif
                @if ($counts->get('already_member')) <span class="px-2.5 py-1 rounded-full bg-sky-100 text-sky-800">{{ $counts->get('already_member') }} Sudah Bergabung</span> @endif
                @if ($counts->get('join_request_sent')) <span class="px-2.5 py-1 rounded-full bg-indigo-100 text-indigo-800">{{ $counts->get('join_request_sent') }} Menunggu Persetujuan</span> @endif
                @if ($counts->get('processing')) <span class="px-2.5 py-1 rounded-full bg-blue-100 text-blue-800">{{ $counts->get('processing') }} Memproses</span> @endif
                @if ($counts->get('pending')) <span class="px-2.5 py-1 rounded-full bg-slate-200 text-slate-700">{{ $counts->get('pending') }} Menunggu</span> @endif
                @if ($counts->get('failed')) <span class="px-2.5 py-1 rounded-full bg-rose-100 text-rose-800">{{ $counts->get('failed') }} Gagal</span> @endif
                @if ($counts->get('cancelled')) <span class="px-2.5 py-1 rounded-full bg-slate-200 text-slate-600">{{ $counts->get('cancelled') }} Dibatalkan</span> @endif
            </div>
        </div>
    </div>

    <div class="studio-card">
        <div class="divide-y divide-[#DCE4F0]">
            @foreach ($batch->items as $item)
                @php
                    $badge = match ($item->status) {
                        'pending' => ['Menunggu', 'bg-slate-200 text-slate-700'],
                        'processing' => ['Memproses', 'bg-blue-100 text-blue-800'],
                        'joined' => ['Berhasil Join', 'bg-teal-100 text-teal-800'],
                        'already_member' => ['Sudah Bergabung', 'bg-sky-100 text-sky-800'],
                        'join_request_sent' => ['Menunggu Persetujuan Admin', 'bg-indigo-100 text-indigo-800'],
                        'failed' => ['Gagal', 'bg-rose-100 text-rose-800'],
                        'cancelled' => ['Dibatalkan', 'bg-slate-200 text-slate-600'],
                        default => [$item->status, 'bg-slate-100 text-slate-700'],
                    };
                @endphp
                <div class="p-4 hover:bg-[#F8FAFD] transition">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="px-2.5 py-0.5 rounded-full bg-sky-100 text-sky-900 text-xs font-semibold">
                                    <i class="fa-brands fa-telegram mr-1" aria-hidden="true"></i>{{ $item->account?->label ?? 'Akun' }}
                                </span>
                                <span class="font-mono text-xs text-slate-800 break-all">{{ $item->normalized_link }}</span>
                            </div>
                            <div class="text-xs text-slate-500 mt-1">
                                @if ($item->resolved_chat_title)
                                    Grup: <strong class="text-slate-700">{{ $item->resolved_chat_title }}</strong>
                                @endif
                                @if ($item->resolved_chat_id)
                                    &middot; <span class="font-mono">Chat ID {{ $item->resolved_chat_id }}</span>
                                @endif
                                @if ($item->completed_at)
                                    &middot; Selesai {{ $item->completed_at->setTimezone($tz)->format('d M H:i:s') }} WIB
                                @endif
                            </div>
                            @if ($item->error_message)
                                <div class="mt-2 text-xs text-rose-800 bg-rose-50 border border-rose-200 rounded-xl px-3 py-1.5">
                                    <i class="fa-solid fa-circle-exclamation text-rose-600 mr-1" aria-hidden="true"></i>
                                    @if ($item->error_code) <strong>{{ $item->error_code }}:</strong> @endif {{ $item->error_message }}
                                </div>
                            @endif
                        </div>

                        <span class="px-2.5 py-1 rounded-full text-xs font-semibold shrink-0 {{ $badge[1] }}">
                            {{ $badge[0] }}
                        </span>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
@endsection
