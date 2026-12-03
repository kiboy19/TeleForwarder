@extends('layouts.app')

@section('title', "Detail Pengiriman #{$dispatch->id} — Rajahemat")

@section('content')
    <div class="mb-4">
        <a href="{{ route('dispatches.index') }}" class="text-xs text-slate-500 hover:text-slate-700">&larr; Kembali ke Riwayat</a>
    </div>

    <div class="bg-white border border-slate-200 rounded-2xl p-5 shadow-sm mb-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="space-y-1">
                <h1 class="text-xl font-bold text-slate-900">
                    Pengiriman #{{ $dispatch->id }} &middot; {{ $dispatch->account?->label }}
                </h1>
                <div class="text-xs text-slate-500">
                    Mode: <strong>{{ $dispatch->mode === 'scheduled' ? 'Terjadwal' : 'Kirim Sekarang' }}</strong>
                    &middot; Dikonfirmasi: {{ $dispatch->confirmed_at?->setTimezone($tz)->format('d M Y, H:i') }} WIB
                    @if ($dispatch->scheduled_for_utc)
                        &middot; Jadwal: <strong>{{ $dispatch->scheduled_for_utc->setTimezone($tz)->format('d M Y, H:i') }} WIB</strong>
                    @endif
                    @if ($dispatch->parentDispatch)
                        &middot; Retry dari <a href="{{ route('dispatches.show', $dispatch->parentDispatch) }}" class="underline">#{{ $dispatch->parentDispatch->id }}</a>
                    @endif
                </div>
                @if ($dispatch->source_caption_excerpt)
                    <p class="text-sm text-slate-700 pt-2 whitespace-pre-line">{{ $dispatch->source_caption_excerpt }}</p>
                @endif
            </div>

            <div class="flex flex-wrap gap-2">
                @if ($hasCancellable)
                    <form method="POST" action="{{ route('dispatches.cancel-remaining', $dispatch) }}"
                          onsubmit="return confirm('Batalkan semua target Menunggu/Terjadwal yang belum terkirim?')">
                        @csrf
                        <button type="submit" class="px-3 py-2 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-xs font-medium">
                            Batalkan Sisa Belum Terkirim
                        </button>
                    </form>
                @endif

                @if ($hasFailed)
                    <form method="POST" action="{{ route('dispatches.retry-failed', $dispatch) }}"
                          x-data="{ submitting: false }"
                          @submit="if (submitting) { $event.preventDefault(); return; } if (!confirm('Buat pengiriman baru khusus untuk target yang berstatus Gagal?')) { $event.preventDefault(); return; } submitting = true;">
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ $retryIdempotencyKey }}">
                        <button type="submit" :disabled="submitting"
                                class="px-3 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 disabled:opacity-60 text-white text-xs font-medium">
                            <span x-show="!submitting">Coba Ulang Target Gagal</span>
                            <span x-show="submitting" x-cloak>Memproses...</span>
                        </button>
                    </form>
                @endif
            </div>
        </div>

        @if ($hasPreview)
            <div class="mt-4 pt-4 border-t border-slate-100">
                <img src="{{ route('dispatches.preview', $dispatch) }}" alt="Preview Promo"
                     class="max-h-56 rounded-xl border border-slate-200 object-contain">
            </div>
        @endif
    </div>

    {{-- Tabel Rincian Per Tujuan --}}
    <div class="space-y-3">
        @foreach ($dispatch->targets as $target)
            @php
                $badge = match ($target->status) {
                    'pending' => ['Menunggu', 'bg-slate-100 text-slate-700'],
                    'processing' => ['Diproses', 'bg-blue-100 text-blue-800'],
                    'scheduled' => ['Terjadwal', 'bg-sky-100 text-sky-800'],
                    'sent' => ['Terkirim', 'bg-emerald-100 text-emerald-800'],
                    'failed' => ['Gagal', 'bg-rose-100 text-rose-800'],
                    'needs_check' => ['Perlu Dicek', 'bg-amber-100 text-amber-800'],
                    'cancelled' => ['Dibatalkan', 'bg-slate-200 text-slate-600'],
                    default => [$target->status, 'bg-slate-100 text-slate-700'],
                };
            @endphp
            <div class="bg-white border border-slate-200 rounded-2xl p-4 shadow-sm">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div class="font-semibold text-slate-900">
                            {{ $target->target_name_snapshot }}
                            @if ($target->topic_name_snapshot)
                                <span class="text-indigo-700 font-normal text-sm">/ {{ $target->topic_name_snapshot }}</span>
                            @endif
                        </div>
                        <div class="text-xs text-slate-500 mt-0.5">
                            Chat {{ $target->chat_id }}
                            @if ($target->scheduled_for_utc) &middot; Jadwal {{ $target->scheduled_for_utc->setTimezone($tz)->format('d M H:i:s') }} WIB @endif
                            @if ($target->sent_message_id) &middot; Msg Terkirim #{{ $target->sent_message_id }} @endif
                            @if ($target->scheduled_message_id) &middot; Msg Jadwal #{{ $target->scheduled_message_id }} @endif
                            @if ($target->completed_at) &middot; Selesai {{ $target->completed_at->setTimezone($tz)->format('d M H:i') }} WIB @endif
                        </div>
                        @if ($target->error_message)
                            @if ($target->error_code)
                                <div class="mt-2 text-xs text-rose-700 bg-rose-50 border border-rose-200 rounded-lg px-3 py-1.5">
                                    <strong>{{ $target->error_code }}:</strong> {{ $target->error_message }}
                                </div>
                            @else
                                <div class="mt-2 text-xs text-slate-700 bg-slate-50 border border-slate-200 rounded-lg px-3 py-1.5">
                                    <strong>Catatan:</strong> {{ $target->error_message }}
                                </div>
                            @endif
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <span class="px-2.5 py-1 rounded-full text-xs font-medium {{ $badge[1] }}">{{ $badge[0] }}</span>

                        @if ($target->status === 'pending' || $target->isCancellableScheduled())
                            <form method="POST" action="{{ route('targets.cancel', $target) }}">
                                @csrf
                                <button type="submit" class="px-2.5 py-1 rounded-lg bg-rose-50 text-rose-700 hover:bg-rose-100 text-xs">
                                    {{ $target->status === 'needs_check' ? 'Batalkan dari Telegram' : 'Batalkan' }}
                                </button>
                            </form>
                        @endif

                        @if ($target->status === 'needs_check')
                            <form method="POST" action="{{ route('targets.recheck', $target) }}">
                                @csrf
                                <button type="submit" class="px-2.5 py-1 rounded-lg bg-amber-100 text-amber-900 hover:bg-amber-200 text-xs font-medium">
                                    Periksa Ulang Telegram
                                </button>
                            </form>
                        @endif
                    </div>
                </div>

                @if ($target->status === 'needs_check')
                    <form method="POST" action="{{ route('targets.resolve', $target) }}" class="mt-3 pt-3 border-t border-slate-100 flex flex-wrap items-center gap-2 text-xs">
                        @csrf
                        <span class="text-slate-600 font-medium">Resolusi Manual:</span>
                        <select name="resolution" class="rounded border border-slate-300 px-2 py-1">
                            <option value="sent">Tandai Sudah Terkirim</option>
                            <option value="failed">Tandai Gagal (Buka Coba Ulang)</option>
                            <option value="cancelled">Tandai Dibatalkan</option>
                        </select>
                        <input type="text" name="note" placeholder="Catatan opsional hasil cek Telegram..."
                               class="flex-1 min-w-[180px] rounded border border-slate-300 px-2 py-1">
                        <button type="submit" class="px-3 py-1 rounded bg-slate-900 text-white hover:bg-slate-800">
                            Simpan Resolusi
                        </button>
                    </form>
                @endif

                @if ($target->events->isNotEmpty())
                    <details class="mt-3 pt-2 border-t border-slate-100 text-xs text-slate-500">
                        <summary class="cursor-pointer hover:text-slate-700">Kronologi peristiwa ({{ $target->events->count() }})</summary>
                        <ul class="mt-2 space-y-1 pl-3 border-l-2 border-slate-200">
                            @foreach ($target->events as $ev)
                                <li>
                                    <span class="font-mono text-[11px]">{{ $ev->created_at?->setTimezone($tz)->format('H:i:s') }} WIB</span>
                                    &mdash; <strong>{{ $ev->event_type }}</strong>
                                    @if ($ev->from_status || $ev->to_status)
                                        ({{ $ev->from_status ?? '-' }} &rarr; {{ $ev->to_status ?? '-' }})
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </details>
                @endif
            </div>
        @endforeach
    </div>
@endsection
