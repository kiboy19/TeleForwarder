@extends('layouts.app')

@section('title', 'Jadwal Pengiriman — Rajahemat')

@section('content')
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-slate-900">Jadwal Pengiriman Aktif</h1>
        <p class="text-sm text-slate-600 mt-1">Promo terjadwal berjalan di antrean server Telegram meskipun dashboard sedang offline. Semua waktu ditampilkan dalam WIB.</p>
    </div>

    <div class="space-y-4">
        @forelse ($dispatches as $dispatch)
            <div class="bg-white border border-slate-200 rounded-2xl p-5 shadow-sm">
                <div class="flex flex-wrap items-start justify-between gap-3 pb-3 border-b border-slate-100">
                    <div>
                        <div class="text-xs text-slate-500">
                            Akun: <strong>{{ $dispatch->account?->label }}</strong>
                            &middot; Pesan #{{ $dispatch->source_message_id }}
                        </div>
                        <div class="text-lg font-bold text-emerald-700 mt-0.5">
                            {{ $dispatch->scheduled_for_utc?->setTimezone($tz)->format('d M Y, H:i') }} WIB
                        </div>
                        @if ($dispatch->source_caption_excerpt)
                            <p class="text-xs text-slate-600 mt-1 line-clamp-2">{{ $dispatch->source_caption_excerpt }}</p>
                        @endif
                    </div>

                    <div class="flex items-center gap-2">
                        <a href="{{ route('dispatches.show', $dispatch) }}"
                           class="px-3 py-1.5 rounded-lg border border-slate-200 text-xs text-slate-700 hover:bg-slate-50">
                            Detail
                        </a>
                        <form method="POST" action="{{ route('dispatches.cancel-remaining', $dispatch) }}"
                              onsubmit="return confirm('Batalkan semua target yang belum terkirim pada pengiriman ini?')">
                            @csrf
                            <button type="submit" class="px-3 py-1.5 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-xs font-medium">
                                Batalkan Semua yang Belum Terkirim
                            </button>
                        </form>
                    </div>
                </div>

                <div class="mt-3 divide-y divide-slate-100">
                    @foreach ($dispatch->targets as $target)
                        <div class="py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs">
                            <div>
                                <span class="font-medium text-slate-800">
                                    {{ $target->target_name_snapshot }}
                                    @if ($target->topic_name_snapshot)
                                        <span class="text-indigo-700">/ {{ $target->topic_name_snapshot }}</span>
                                    @endif
                                </span>
                                @if ($target->scheduled_for_utc)
                                    <span class="ml-2 px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-700 font-mono text-[10px]">
                                        {{ $target->scheduled_for_utc->setTimezone($tz)->format('H:i:s') }} WIB
                                    </span>
                                @endif
                                @if (! $target->savedGroup)
                                    <span class="ml-2 px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[10px] font-medium">
                                        Grup Dihapus
                                    </span>
                                @elseif (! $target->savedGroup->is_active)
                                    <span class="ml-2 px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[10px] font-medium">
                                        Grup Nonaktif
                                    </span>
                                @endif
                            </div>

                            <div class="flex items-center gap-2">
                                <span class="px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-700 font-medium">
                                    {{ match ($target->status) {
                                        'pending' => 'Menunggu',
                                        'processing' => 'Diproses',
                                        'scheduled' => 'Terjadwal',
                                        'sent' => 'Terkirim',
                                        'failed' => 'Gagal',
                                        'needs_check' => 'Perlu Dicek',
                                        'cancelled' => 'Dibatalkan',
                                        default => $target->status,
                                    } }}
                                </span>

                                @if (in_array($target->status, ['pending', 'scheduled'], true))
                                    <form method="POST" action="{{ route('targets.cancel', $target) }}">
                                        @csrf
                                        <button type="submit" class="px-2.5 py-1 rounded bg-rose-50 text-rose-700 hover:bg-rose-100">
                                            Batalkan Target
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @empty
            <div class="bg-white border border-dashed border-slate-300 rounded-2xl p-8 text-center text-sm text-slate-500">
                Tidak ada promo terjadwal yang aktif saat ini.
            </div>
        @endforelse
    </div>
@endsection
