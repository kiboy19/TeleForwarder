@extends('layouts.app')

@section('title', 'Akun Telegram — Rajahemat')

@section('content')
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-6">
        <div>
            <h1 class="text-2xl font-bold text-slate-900">Akun Telegram Pribadi</h1>
            <p class="text-sm text-slate-600 mt-1">Setiap akun memiliki sesi TDLib terenkripsi dan daftar grup terpisah.</p>
        </div>
    </div>

    {{-- Form Tambah Akun --}}
    <div class="bg-white border border-slate-200 rounded-2xl p-5 mb-6 shadow-sm">
        <h2 class="text-sm font-semibold text-slate-800 mb-3">Hubungkan Akun Baru</h2>
        <form method="POST" action="{{ route('accounts.store') }}" class="grid grid-cols-1 md:grid-cols-3 gap-3">
            @csrf
            <input type="text" name="label" value="{{ old('label') }}" required placeholder="Label akun (mis. Akun Promo Utama)"
                   class="rounded-lg border border-slate-300 px-3 py-2 text-sm focus:outline-none focus:border-emerald-600">
            <input type="text" name="store_bot_username" value="{{ old('store_bot_username') }}" placeholder="Bot toko opsional (default: {{ $defaultStoreBot }})"
                   class="rounded-lg border border-slate-300 px-3 py-2 text-sm focus:outline-none focus:border-emerald-600">
            <button type="submit" class="rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-medium text-sm px-4 py-2">
                Mulai Hubungkan Akun
            </button>
        </form>
    </div>

    {{-- Daftar Kartu Akun --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        @forelse ($accounts as $account)
            @php
                $badge = match ($account->auth_status) {
                    'ready' => ['Siap', 'bg-emerald-100 text-emerald-800'],
                    'disconnected' => ['Terputus Sementara', 'bg-slate-200 text-slate-700'],
                    'revoked' => ['Sesi Dicabut', 'bg-rose-100 text-rose-800'],
                    'error' => ['Gangguan Sesi', 'bg-rose-100 text-rose-800'],
                    default => ['Perlu Login', 'bg-amber-100 text-amber-800'],
                };
            @endphp
            <div class="bg-white border border-slate-200 rounded-2xl p-5 shadow-sm flex flex-col justify-between gap-4">
                <div>
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <h3 class="font-semibold text-lg text-slate-900">{{ $account->label }}</h3>
                            <p class="text-xs text-slate-500 mt-0.5">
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
                        <span class="px-2.5 py-1 rounded-full text-xs font-medium {{ $badge[1] }}">
                            {{ $badge[0] }}
                        </span>
                    </div>

                    @if ($account->cooldown_until && $account->cooldown_until->isFuture())
                        <div class="mt-3 rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-800">
                            Cooldown FloodWait s.d. {{ $account->cooldown_until->setTimezone(config('rajahemat.display_timezone'))->format('H:i') }} WIB
                        </div>
                    @endif

                    @if ($account->is_queue_paused)
                        <div class="mt-3 rounded-lg bg-rose-50 border border-rose-200 px-3 py-2 text-xs text-rose-800">
                            <div class="font-medium">
                                Antrean dijeda ({{ $account->pause_reason ?? 'interupsi' }}) —
                                {{ $account->pending_targets_count }} target kirim
                                @if (($account->pending_joins_count ?? 0) > 0)
                                    &amp; {{ $account->pending_joins_count }} antrean join
                                @endif
                                Menunggu tertunda.
                            </div>
                            <div class="flex flex-wrap gap-2 mt-2">
                                @if ($account->auth_status === 'ready')
                                    <form method="POST" action="{{ route('accounts.resume-queue', $account) }}">
                                        @csrf
                                        <button type="submit" class="px-2.5 py-1 rounded bg-emerald-600 text-white hover:bg-emerald-700">
                                            Lanjutkan Antrean
                                        </button>
                                    </form>
                                @else
                                    <span class="px-2.5 py-1 rounded bg-rose-100 text-rose-700">
                                        Hubungkan akun dulu untuk melanjutkan antrean
                                    </span>
                                @endif
                                <form method="POST" action="{{ route('accounts.cancel-queue', $account) }}"
                                      onsubmit="return confirm('Batalkan semua target Menunggu yang tertunda untuk akun ini?')">
                                    @csrf
                                    <button type="submit" class="px-2.5 py-1 rounded bg-rose-600 text-white hover:bg-rose-700">
                                        Batalkan Antrean Tertunda
                                    </button>
                                </form>
                            </div>
                        </div>
                    @endif

                    <div class="mt-3 text-xs text-slate-600 flex flex-wrap gap-3">
                        <span>Grup aktif: <strong>{{ $account->active_groups_count }}</strong></span>
                        <span>Terjadwal: <strong>{{ $account->scheduled_targets_count }}</strong></span>
                        <span>Bot toko: <strong>{{ $account->effectiveStoreBotUsername() }}</strong>
                            @if ($account->store_bot_chat_id)
                                <span class="text-emerald-700">(terhubung)</span>
                            @else
                                <span class="text-amber-700">(belum di-resolve)</span>
                            @endif
                        </span>
                    </div>

                    @if ($account->auth_status === 'ready')
                        <form method="POST" action="{{ route('accounts.resolve-store-bot', $account) }}" class="mt-3 flex gap-2">
                            @csrf
                            <input type="text" name="store_bot_username" value="{{ $account->effectiveStoreBotUsername() }}"
                                   class="flex-1 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs">
                            <button type="submit" class="px-3 py-1.5 rounded-lg bg-slate-800 text-white text-xs hover:bg-slate-700">
                                Resolve Bot Toko
                            </button>
                        </form>
                    @endif
                </div>

                <div class="pt-3 border-t border-slate-100 flex flex-wrap gap-2 text-xs">
                    <a href="{{ route('groups.index', $account) }}"
                       class="px-3 py-1.5 rounded-lg bg-emerald-50 text-emerald-800 hover:bg-emerald-100 font-medium">
                        Kelola Grup
                    </a>

                    @if ($account->auth_status === 'ready')
                        <form method="POST" action="{{ route('accounts.disconnect', $account) }}">
                            @csrf
                            <button type="submit" class="px-3 py-1.5 rounded-lg bg-slate-100 text-slate-700 hover:bg-slate-200">
                                Putuskan Sementara
                            </button>
                        </form>
                        <form method="POST" action="{{ route('accounts.logout', $account) }}"
                              onsubmit="return confirm('Logout penuh dari Telegram dan hapus berkas sesi? Anda perlu OTP/2FA saat login lagi.')">
                            @csrf
                            <button type="submit" class="px-3 py-1.5 rounded-lg bg-rose-50 text-rose-700 hover:bg-rose-100">
                                Logout &amp; Hapus Sesi
                            </button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('accounts.reconnect', $account) }}">
                            @csrf
                            <button type="submit" class="px-3 py-1.5 rounded-lg bg-amber-100 text-amber-900 hover:bg-amber-200 font-medium">
                                {{ $account->auth_status === 'disconnected' ? 'Hubungkan Kembali' : 'Login Ulang' }}
                            </button>
                        </form>
                    @endif

                    <form method="POST" action="{{ route('accounts.archive', $account) }}"
                          onsubmit="return confirm('{{ $account->scheduled_targets_count > 0 ? 'Peringatan: masih ada '.$account->scheduled_targets_count.' jadwal aktif! ' : '' }}Arsipkan akun ini? Riwayat pengiriman tetap disimpan.')">
                        @csrf
                        <button type="submit" class="px-3 py-1.5 rounded-lg border border-slate-200 text-slate-500 hover:text-slate-700">
                            Arsipkan
                        </button>
                    </form>
                </div>
            </div>
        @empty
            <div class="col-span-full bg-white border border-dashed border-slate-300 rounded-2xl p-8 text-center text-sm text-slate-500">
                Belum ada akun Telegram yang dihubungkan. Tambahkan akun pertama Anda di atas.
            </div>
        @endforelse
    </div>
@endsection
