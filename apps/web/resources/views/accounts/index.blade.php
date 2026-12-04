@extends('layouts.app')

@section('title', 'Akun Telegram — Rajahemat')

@section('content')
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-6">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-slate-900">Akun Telegram Pribadi</h1>
            <p class="text-sm text-slate-600 mt-1">Setiap akun memiliki sesi TDLib terenkripsi dan daftar grup terpisah.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('campaigns.create') }}" class="studio-btn-teal">
                <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>
                <span>Kampanye Multi-Akun</span>
            </a>
            <a href="{{ route('dispatches.create') }}" class="studio-btn-primary">
                <i class="fa-solid fa-paper-plane" aria-hidden="true"></i>
                <span>Buat Pengiriman</span>
            </a>
        </div>
    </div>

    {{-- Form Tambah Akun --}}
    <div class="studio-card mb-6">
        <div class="studio-card-head">
            <h2 class="studio-card-title">
                <i class="fa-solid fa-user-plus text-sky-600" aria-hidden="true"></i>
                <span>Hubungkan Akun Baru</span>
            </h2>
            <span class="text-xs text-slate-500">Bot default: <strong class="font-mono text-slate-700">{{ $defaultStoreBot }}</strong></span>
        </div>
        <div class="studio-card-body">
            <form method="POST" action="{{ route('accounts.store') }}" class="grid grid-cols-1 md:grid-cols-3 gap-3">
                @csrf
                <input type="text" name="label" value="{{ old('label') }}" required placeholder="Label akun (mis. Akun Promo Utama)"
                       class="studio-input">
                <input type="text" name="store_bot_username" value="{{ old('store_bot_username') }}" placeholder="Bot toko opsional (default: {{ $defaultStoreBot }})"
                       class="studio-input">
                <button type="submit" class="studio-btn-primary">
                    <i class="fa-brands fa-telegram" aria-hidden="true"></i>
                    <span>Mulai Hubungkan Akun</span>
                </button>
            </form>
        </div>
    </div>

    {{-- Daftar Kartu Akun (3-Column Bento Grid) --}}
    <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
        @forelse ($accounts as $account)
            @php
                $badge = match ($account->auth_status) {
                    'ready' => ['Siap', 'bg-teal-100 text-teal-800', 'fa-circle-check'],
                    'disconnected' => ['Terputus Sementara', 'bg-slate-200 text-slate-700', 'fa-plug-circle-xmark'],
                    'revoked' => ['Sesi Dicabut', 'bg-rose-100 text-rose-800', 'fa-ban'],
                    'error' => ['Gangguan Sesi', 'bg-rose-100 text-rose-800', 'fa-triangle-exclamation'],
                    default => ['Perlu Login', 'bg-amber-100 text-amber-800', 'fa-key'],
                };
            @endphp
            <div class="studio-card flex flex-col justify-between {{ $account->is_queue_paused ? 'border-amber-300' : '' }}">
                <div>
                    <div class="studio-card-head {{ $account->is_queue_paused ? 'bg-amber-50/80 border-amber-200' : '' }}">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <span class="w-8 h-8 rounded-full {{ $account->auth_status === 'ready' ? 'bg-sky-100 text-sky-700' : 'bg-slate-200 text-slate-600' }} grid place-items-center shrink-0">
                                <i class="fa-brands fa-telegram text-base" aria-hidden="true"></i>
                            </span>
                            <div class="min-w-0">
                                <h3 class="font-bold text-slate-900 truncate">{{ $account->label }}</h3>
                                <p class="text-[11px] text-slate-500 font-mono truncate">
                                    @if ($account->username)
                                        {{ '@' . ltrim($account->username, '@') }} &middot;
                                    @endif
                                    @if ($account->telegram_user_id)
                                        ID {{ $account->telegram_user_id }}
                                    @else
                                        Belum terverifikasi
                                    @endif
                                    @if ($account->phone_number_masked)
                                        &middot; {{ $account->phone_number_masked }}
                                    @endif
                                </p>
                            </div>
                        </div>
                        <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-semibold shrink-0 {{ $badge[1] }}">
                            <i class="fa-solid {{ $badge[2] }}" aria-hidden="true"></i>
                            {{ $badge[0] }}
                        </span>
                    </div>

                    <div class="studio-card-body space-y-3.5">
                        @if ($account->cooldown_until && $account->cooldown_until->isFuture())
                            <div class="rounded-xl bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-800 flex items-center gap-2">
                                <i class="fa-solid fa-hourglass-half text-amber-600 shrink-0" aria-hidden="true"></i>
                                <span>Cooldown FloodWait s.d. {{ $account->cooldown_until->setTimezone(config('rajahemat.display_timezone'))->format('H:i') }} WIB</span>
                            </div>
                        @endif

                        @if ($account->is_queue_paused)
                            <div class="rounded-xl bg-rose-50 border border-rose-200 px-3 py-2.5 text-xs text-rose-800 space-y-2">
                                <div class="font-semibold flex items-start gap-2">
                                    <i class="fa-solid fa-circle-pause text-rose-600 mt-0.5 shrink-0" aria-hidden="true"></i>
                                    <span>
                                        Antrean dijeda ({{ $account->pause_reason ?? 'interupsi' }}) —
                                        {{ $account->pending_targets_count }} target kirim
                                        @if (($account->pending_joins_count ?? 0) > 0)
                                            &amp; {{ $account->pending_joins_count }} antrean join
                                        @endif
                                        Menunggu tertunda.
                                    </span>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    @if ($account->auth_status === 'ready')
                                        <form method="POST" action="{{ route('accounts.resume-queue', $account) }}">
                                            @csrf
                                            <button type="submit" class="inline-flex items-center gap-1 px-3 py-1 rounded-full bg-teal-600 text-white hover:bg-teal-700 font-semibold cursor-pointer">
                                                <i class="fa-solid fa-play" aria-hidden="true"></i> Lanjutkan Antrean
                                            </button>
                                        </form>
                                    @else
                                        <span class="px-2.5 py-1 rounded-full bg-rose-100 text-rose-700">
                                            Hubungkan akun dulu untuk melanjutkan antrean
                                        </span>
                                    @endif
                                    <form method="POST" action="{{ route('accounts.cancel-queue', $account) }}"
                                          onsubmit="return confirm('Batalkan semua target Menunggu yang tertunda untuk akun ini?')">
                                        @csrf
                                        <button type="submit" class="inline-flex items-center gap-1 px-3 py-1 rounded-full bg-rose-600 text-white hover:bg-rose-700 font-semibold cursor-pointer">
                                            <i class="fa-solid fa-ban" aria-hidden="true"></i> Batalkan Antrean Tertunda
                                        </button>
                                    </form>
                                </div>
                            </div>
                        @endif

                        {{-- Mini Bento Metrics --}}
                        <div class="grid grid-cols-2 gap-2.5 text-center">
                            <div class="rounded-xl bg-[#F8FAFD] border border-[#DCE4F0] py-2.5 px-3">
                                <div class="text-lg font-bold text-slate-900 leading-tight">{{ $account->active_groups_count }}</div>
                                <div class="text-[11px] text-slate-500 mt-0.5"><i class="fa-solid fa-layer-group text-sky-600 mr-1" aria-hidden="true"></i>Grup aktif</div>
                            </div>
                            <div class="rounded-xl bg-[#F8FAFD] border border-[#DCE4F0] py-2.5 px-3">
                                <div class="text-lg font-bold text-sky-700 leading-tight">{{ $account->scheduled_targets_count }}</div>
                                <div class="text-[11px] text-slate-500 mt-0.5"><i class="fa-regular fa-calendar-check text-teal-600 mr-1" aria-hidden="true"></i>Terjadwal</div>
                            </div>
                        </div>

                        <div class="text-xs text-slate-600 flex items-center justify-between gap-2 bg-[#F8FAFD] rounded-xl px-3 py-2 border border-[#DCE4F0]">
                            <span class="truncate">
                                <i class="fa-solid fa-robot text-sky-600 mr-1" aria-hidden="true"></i>
                                Bot toko: <strong class="font-mono text-slate-800">{{ $account->effectiveStoreBotUsername() }}</strong>
                            </span>
                            @if ($account->store_bot_chat_id)
                                <span class="text-teal-700 font-semibold shrink-0">(terhubung)</span>
                            @else
                                <span class="text-amber-700 font-semibold shrink-0">(belum di-resolve)</span>
                            @endif
                        </div>

                        @if ($account->auth_status === 'ready')
                            <form method="POST" action="{{ route('accounts.resolve-store-bot', $account) }}" class="flex gap-2">
                                @csrf
                                <input type="text" name="store_bot_username" value="{{ $account->effectiveStoreBotUsername() }}"
                                       class="studio-input py-1.5 text-xs font-mono">
                                <button type="submit" class="studio-btn-outline shrink-0">
                                    <i class="fa-solid fa-arrows-rotate text-sky-600" aria-hidden="true"></i>
                                    <span>Resolve Bot Toko</span>
                                </button>
                            </form>
                        @endif
                    </div>
                </div>

                <div class="px-5 py-3.5 bg-[#F8FAFD] border-t border-[#DCE4F0] flex flex-wrap items-center gap-2 text-xs">
                    <a href="{{ route('groups.index', $account) }}" class="studio-btn-primary text-xs py-1.5 px-3.5">
                        <i class="fa-solid fa-folder-open" aria-hidden="true"></i>
                        <span>Kelola Grup</span>
                    </a>

                    @if ($account->auth_status === 'ready')
                        <form method="POST" action="{{ route('accounts.disconnect', $account) }}">
                            @csrf
                            <button type="submit" class="studio-btn-outline">
                                <i class="fa-solid fa-plug-circle-xmark text-slate-500" aria-hidden="true"></i>
                                <span>Putuskan Sementara</span>
                            </button>
                        </form>
                        <form method="POST" action="{{ route('accounts.logout', $account) }}"
                              onsubmit="return confirm('Logout penuh dari Telegram dan hapus berkas sesi? Anda perlu OTP/2FA saat login lagi.')">
                            @csrf
                            <button type="submit" class="studio-btn-danger">
                                <i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>
                                <span>Logout &amp; Hapus Sesi</span>
                            </button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('accounts.reconnect', $account) }}">
                            @csrf
                            <button type="submit" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full bg-amber-100 text-amber-900 hover:bg-amber-200 font-semibold cursor-pointer">
                                <i class="fa-solid fa-rotate" aria-hidden="true"></i>
                                <span>{{ $account->auth_status === 'disconnected' ? 'Hubungkan Kembali' : 'Login Ulang' }}</span>
                            </button>
                        </form>
                    @endif

                    <form method="POST" action="{{ route('accounts.archive', $account) }}"
                          onsubmit="return confirm('{{ $account->scheduled_targets_count > 0 ? 'Peringatan: masih ada '.$account->scheduled_targets_count.' jadwal aktif! ' : '' }}Arsipkan akun ini? Riwayat pengiriman tetap disimpan.')">
                        @csrf
                        <button type="submit" class="studio-btn-outline text-slate-500">
                            <i class="fa-solid fa-box-archive" aria-hidden="true"></i>
                            <span>Arsipkan</span>
                        </button>
                    </form>
                </div>
            </div>
        @empty
            <div class="col-span-full bg-white border border-dashed border-[#C3D0E2] rounded-2xl p-10 text-center text-sm text-slate-500">
                <i class="fa-brands fa-telegram text-3xl text-sky-400 mb-2" aria-hidden="true"></i>
                <div>Belum ada akun Telegram yang dihubungkan. Tambahkan akun pertama Anda di atas.</div>
            </div>
        @endforelse
    </div>
@endsection
