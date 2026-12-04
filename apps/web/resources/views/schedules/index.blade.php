@extends('layouts.app')

@section('title', 'Jadwal Pengiriman — Rajahemat')

@section('content')
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-6">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-slate-900">Jadwal Pengiriman Aktif</h1>
            <p class="text-sm text-slate-600 mt-1">Promo terjadwal berjalan di antrean server Telegram meskipun dashboard sedang offline. Semua waktu ditampilkan dalam WIB.</p>
        </div>
        <a href="{{ route('campaigns.create') }}" class="studio-btn-teal text-xs">
            <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>
            <span>Jadwalkan Kampanye Baru</span>
        </a>
    </div>

    <div class="space-y-4">
        @forelse ($dispatches as $dispatch)
            <div class="studio-card">
                <div class="studio-card-head">
                    <div>
                        <div class="text-xs text-slate-500 flex flex-wrap items-center gap-1.5">
                            <i class="fa-brands fa-telegram text-[#229ED9]" aria-hidden="true"></i>
                            <span>Akun: <strong class="text-slate-800">{{ $dispatch->account?->label }}</strong></span>
                            <span>&middot;</span>
                            <span class="font-mono">Pesan #{{ $dispatch->source_message_id }}</span>
                        </div>
                        <div class="text-lg font-bold text-sky-700 mt-0.5 flex items-center gap-1.5">
                            <i class="fa-regular fa-calendar-check text-teal-600 text-base" aria-hidden="true"></i>
                            <span>{{ $dispatch->scheduled_for_utc?->setTimezone($tz)->format('d M Y, H:i') }} WIB</span>
                        </div>
                        @if ($dispatch->source_caption_excerpt)
                            <p class="text-xs text-slate-600 mt-1 line-clamp-2 max-w-2xl">{{ $dispatch->source_caption_excerpt }}</p>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <a href="{{ route('dispatches.show', $dispatch) }}" class="studio-btn-outline">
                            <i class="fa-solid fa-eye text-sky-600" aria-hidden="true"></i>
                            <span>Detail</span>
                        </a>
                        <form method="POST" action="{{ route('dispatches.cancel-remaining', $dispatch) }}"
                              onsubmit="return confirm('Batalkan semua target yang belum terkirim pada pengiriman ini?')">
                            @csrf
                            <button type="submit" class="studio-btn-danger">
                                <i class="fa-solid fa-ban" aria-hidden="true"></i>
                                <span>Batalkan Semua yang Belum Terkirim</span>
                            </button>
                        </form>
                    </div>
                </div>

                <div class="divide-y divide-[#DCE4F0]">
                    @foreach ($dispatch->targets as $target)
                        <div class="px-5 py-3 flex flex-wrap items-center justify-between gap-2 text-xs hover:bg-[#F8FAFD] transition">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="font-semibold text-slate-800">
                                    {{ $target->target_name_snapshot }}
                                    @if ($target->topic_name_snapshot)
                                        <span class="text-sky-700 font-medium">/ {{ $target->topic_name_snapshot }}</span>
                                    @endif
                                </span>
                                @if ($target->scheduled_for_utc)
                                    <span class="px-2 py-0.5 rounded-full bg-teal-50 border border-teal-200 text-teal-800 font-mono text-[10px] font-semibold">
                                        <i class="fa-regular fa-clock mr-0.5" aria-hidden="true"></i>{{ $target->scheduled_for_utc->setTimezone($tz)->format('H:i:s') }} WIB
                                    </span>
                                @endif
                                @if (! $target->savedGroup)
                                    <span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[10px] font-semibold">
                                        Grup Dihapus
                                    </span>
                                @elseif (! $target->savedGroup->is_active)
                                    <span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[10px] font-semibold">
                                        Grup Nonaktif
                                    </span>
                                @endif
                            </div>

                            <div class="flex items-center gap-2">
                                <span class="px-2.5 py-0.5 rounded-full bg-sky-100 text-sky-800 font-semibold">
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
                                        <button type="submit" class="studio-btn-danger py-1 px-2.5 text-[11px]">
                                            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                            <span>Batalkan Target</span>
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @empty
            <div class="bg-white border border-dashed border-[#C3D0E2] rounded-2xl p-10 text-center text-sm text-slate-500">
                <i class="fa-regular fa-calendar-check text-3xl text-slate-300 mb-2" aria-hidden="true"></i>
                <div>Tidak ada promo terjadwal yang aktif saat ini.</div>
            </div>
        @endforelse
    </div>
@endsection
