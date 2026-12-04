@extends('layouts.app')

@section('title', "Detail Pengiriman #{$dispatch->id} — Rajahemat")

@section('content')
    <div class="mb-4">
        <a href="{{ route('dispatches.index') }}" class="inline-flex items-center gap-1.5 text-xs font-semibold text-sky-700 hover:text-sky-800">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
            <span>Kembali ke Riwayat</span>
        </a>
    </div>

    <div class="studio-card mb-6">
        <div class="studio-card-head">
            <div>
                <h1 class="text-lg sm:text-xl font-bold text-slate-900">
                    <i class="fa-brands fa-telegram text-[#229ED9] mr-1.5" aria-hidden="true"></i>Pengiriman #{{ $dispatch->id }} &middot; {{ $dispatch->account?->label }}
                </h1>
                <div class="text-xs text-slate-500 mt-1">
                    Mode: <strong class="text-slate-700">{{ $dispatch->mode === 'scheduled' ? 'Terjadwal' : 'Kirim Sekarang' }}</strong>
                    &middot; Dikonfirmasi: {{ $dispatch->confirmed_at?->setTimezone($tz)->format('d M Y, H:i') }} WIB
                    @if ($dispatch->scheduled_for_utc)
                        &middot; Jadwal: <strong class="text-sky-700">{{ $dispatch->scheduled_for_utc->setTimezone($tz)->format('d M Y, H:i') }} WIB</strong>
                    @endif
                    @if ($dispatch->parentDispatch)
                        &middot; Retry dari <a href="{{ route('dispatches.show', $dispatch->parentDispatch) }}" class="underline font-semibold text-sky-700">#{{ $dispatch->parentDispatch->id }}</a>
                    @endif
                </div>
            </div>

            <div class="flex flex-wrap gap-2">
                @if ($hasCancellable)
                    <form method="POST" action="{{ route('dispatches.cancel-remaining', $dispatch) }}"
                          onsubmit="return confirm('Batalkan semua target Menunggu/Terjadwal yang belum terkirim?')">
                        @csrf
                        <button type="submit" class="studio-btn-danger">
                            <i class="fa-solid fa-ban" aria-hidden="true"></i>
                            <span>Batalkan Sisa Belum Terkirim</span>
                        </button>
                    </form>
                @endif

                @if ($hasFailed)
                    <form method="POST" action="{{ route('dispatches.retry-failed', $dispatch) }}"
                          x-data="{ submitting: false }"
                          @submit="if (submitting) { $event.preventDefault(); return; } if (!confirm('Buat pengiriman baru khusus untuk target yang berstatus Gagal?')) { $event.preventDefault(); return; } submitting = true;">
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ $retryIdempotencyKey }}">
                        <button type="submit" :disabled="submitting" class="studio-btn-teal text-xs">
                            <i class="fa-solid fa-rotate-right" aria-hidden="true"></i>
                            <span x-show="!submitting">Coba Ulang Target Gagal</span>
                            <span x-show="submitting" x-cloak>Memproses...</span>
                        </button>
                    </form>
                @endif
            </div>
        </div>

        @if ($dispatch->source_caption_excerpt || $hasPreview)
            <div class="studio-card-body space-y-4">
                @if ($dispatch->source_caption_excerpt)
                    <p class="text-sm text-slate-700 whitespace-pre-line">{{ $dispatch->source_caption_excerpt }}</p>
                @endif

                @if ($hasPreview)
                    <div class="pt-3 border-t border-[#DCE4F0]">
                        <img src="{{ route('dispatches.preview', $dispatch) }}" alt="Preview Promo"
                             class="max-h-56 rounded-xl border border-[#DCE4F0] object-contain">
                    </div>
                @endif
            </div>
        @endif
    </div>

    {{-- Rincian Per Tujuan --}}
    <div class="space-y-3">
        @foreach ($dispatch->targets as $target)
            @php
                $badge = match ($target->status) {
                    'pending' => ['Menunggu', 'bg-slate-200 text-slate-700'],
                    'processing' => ['Diproses', 'bg-blue-100 text-blue-800'],
                    'scheduled' => ['Terjadwal', 'bg-sky-100 text-sky-800'],
                    'sent' => ['Terkirim', 'bg-teal-100 text-teal-800'],
                    'failed' => ['Gagal', 'bg-rose-100 text-rose-800'],
                    'needs_check' => ['Perlu Dicek', 'bg-amber-100 text-amber-800'],
                    'cancelled' => ['Dibatalkan', 'bg-slate-200 text-slate-600'],
                    default => [$target->status, 'bg-slate-100 text-slate-700'],
                };
            @endphp
            <div class="studio-card {{ $target->status === 'needs_check' ? 'border-amber-300' : ($target->status === 'failed' ? 'border-rose-200' : '') }}">
                <div class="studio-card-body">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <div class="font-bold text-slate-900">
                                {{ $target->target_name_snapshot }}
                                @if ($target->topic_name_snapshot)
                                    <span class="text-sky-700 font-medium text-sm">/ {{ $target->topic_name_snapshot }}</span>
                                @endif
                            </div>
                            <div class="text-xs font-mono text-slate-500 mt-0.5">
                                Chat {{ $target->chat_id }}
                                @if ($target->scheduled_for_utc) &middot; Jadwal {{ $target->scheduled_for_utc->setTimezone($tz)->format('d M H:i:s') }} WIB @endif
                                @if ($target->sent_message_id) &middot; Msg Terkirim #{{ $target->sent_message_id }} @endif
                                @if ($target->scheduled_message_id) &middot; Msg Jadwal #{{ $target->scheduled_message_id }} @endif
                                @if ($target->completed_at) &middot; Selesai {{ $target->completed_at->setTimezone($tz)->format('d M H:i') }} WIB @endif
                            </div>
                            @if ($target->error_message)
                                @if ($target->error_code)
                                    <div class="mt-2.5 text-xs text-rose-800 bg-rose-50 border border-rose-200 rounded-xl px-3 py-2 flex items-start gap-2">
                                        <i class="fa-solid fa-circle-exclamation text-rose-600 mt-0.5 shrink-0" aria-hidden="true"></i>
                                        <div><strong class="font-mono">{{ $target->error_code }}:</strong> {{ $target->error_message }}</div>
                                    </div>
                                @else
                                    <div class="mt-2.5 text-xs text-slate-700 bg-[#F8FAFD] border border-[#DCE4F0] rounded-xl px-3 py-2">
                                        <strong>Catatan:</strong> {{ $target->error_message }}
                                    </div>
                                @endif
                            @endif
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <span class="px-2.5 py-1 rounded-full text-xs font-semibold {{ $badge[1] }}">{{ $badge[0] }}</span>

                            @if ($target->status === 'pending' || $target->isCancellableScheduled())
                                <form method="POST" action="{{ route('targets.cancel', $target) }}">
                                    @csrf
                                    <button type="submit" class="studio-btn-danger py-1 px-3">
                                        <i class="fa-solid fa-ban" aria-hidden="true"></i>
                                        <span>{{ $target->status === 'needs_check' ? 'Batalkan dari Telegram' : 'Batalkan' }}</span>
                                    </button>
                                </form>
                            @endif

                            @if ($target->status === 'needs_check')
                                <form method="POST" action="{{ route('targets.recheck', $target) }}">
                                    @csrf
                                    <button type="submit" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-amber-100 text-amber-900 hover:bg-amber-200 text-xs font-semibold cursor-pointer">
                                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                                        <span>Periksa Ulang Telegram</span>
                                    </button>
                                </form>
                            @endif
                        </div>
                    </div>

                    @if ($target->status === 'needs_check')
                        <form method="POST" action="{{ route('targets.resolve', $target) }}" class="mt-3 pt-3 border-t border-[#DCE4F0] flex flex-wrap items-center gap-2 text-xs">
                            @csrf
                            <span class="text-slate-700 font-bold">
                                <i class="fa-solid fa-gavel text-sky-600 mr-1" aria-hidden="true"></i>Resolusi Manual:
                            </span>
                            <select name="resolution" class="studio-input w-auto py-1 text-xs">
                                <option value="sent">Tandai Sudah Terkirim</option>
                                <option value="failed">Tandai Gagal (Buka Coba Ulang)</option>
                                <option value="cancelled">Tandai Dibatalkan</option>
                            </select>
                            <input type="text" name="note" placeholder="Catatan opsional hasil cek Telegram..."
                                   class="studio-input flex-1 min-w-[180px] py-1 text-xs">
                            <button type="submit" class="studio-btn-primary py-1.5 px-3.5 text-xs">
                                <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>
                                <span>Simpan Resolusi</span>
                            </button>
                        </form>
                    @endif

                    @if ($target->events->isNotEmpty())
                        <details class="mt-3 pt-2.5 border-t border-[#DCE4F0] text-xs text-slate-500">
                            <summary class="cursor-pointer hover:text-sky-700 font-medium">
                                <i class="fa-solid fa-timeline text-sky-600 mr-1" aria-hidden="true"></i>Kronologi peristiwa ({{ $target->events->count() }})
                            </summary>
                            <ul class="mt-2 space-y-1 pl-3 border-l-2 border-[#DCE4F0]">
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
            </div>
        @endforeach
    </div>
@endsection
