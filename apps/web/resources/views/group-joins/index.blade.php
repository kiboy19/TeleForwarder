@extends('layouts.app')

@section('title', 'Join Grup Otomatis — Rajahemat')

@section('content')
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-slate-900">Join Grup Otomatis</h1>
        <p class="text-sm text-slate-600 mt-1">
            Tempelkan daftar link grup Telegram (1 link per baris) untuk di-join secara otomatis oleh satu atau beberapa akun dengan jeda anti-ban aman.
        </p>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {{-- Form Buat Batch Join --}}
        <div class="lg:col-span-2 bg-white border border-slate-200 rounded-2xl p-6 shadow-sm"
             x-data="{
                selectedAccounts: @js(old('account_ids', $selectableAccounts->pluck('id')->all())),
                allAccountIds: @js($selectableAccounts->pluck('id')->all()),
                rawLinks: @js(old('links', '')),
                submitting: false,
                maxLinks: {{ $maxLinks }},
                get lineCount() {
                    return this.rawLinks.split(/\r?\n/).map(s => s.trim()).filter(s => s.length > 0).length;
                },
                selectAll() {
                    this.selectedAccounts = [...this.allAccountIds];
                },
                clearAll() {
                    this.selectedAccounts = [];
                }
             }">
            <h2 class="text-base font-semibold text-slate-900 mb-4">Buat Antrean Join Baru</h2>

            @if ($selectableAccounts->isEmpty())
                <div class="rounded-xl bg-amber-50 border border-amber-200 text-amber-800 p-4 text-sm">
                    Belum ada akun Telegram berstatus <strong>Siap</strong> (atau semua akun sedang dijeda).
                    Buka menu <a href="{{ route('accounts.index') }}" class="underline font-medium">Akun Telegram</a> untuk menghubungkan akun terlebih dahulu.
                </div>
            @else
                <form method="POST" action="{{ route('group-joins.store') }}" class="space-y-5"
                      @submit="if (submitting) { $event.preventDefault(); return; } submitting = true;">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">

                    <div>
                        <div class="flex items-center justify-between mb-2">
                            <label class="text-sm font-medium text-slate-800">1. Pilih Akun Telegram</label>
                            <div class="flex gap-2 text-xs">
                                <button type="button" @click="selectAll()" class="text-emerald-700 hover:underline">Pilih Semua</button>
                                <span class="text-slate-300">|</span>
                                <button type="button" @click="clearAll()" class="text-slate-500 hover:underline">Hapus Pilihan</button>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            @foreach ($selectableAccounts as $acc)
                                <label class="flex items-center gap-2.5 p-3 rounded-xl border border-slate-200 hover:border-emerald-400 cursor-pointer text-sm">
                                    <input type="checkbox" name="account_ids[]" value="{{ $acc->id }}"
                                           x-model="selectedAccounts"
                                           class="rounded border-slate-300 text-emerald-600 focus:ring-emerald-500">
                                    <div class="min-w-0">
                                        <div class="font-medium text-slate-900 truncate">{{ $acc->label }}</div>
                                        <div class="text-xs text-slate-500 truncate">
                                            {{ $acc->username ? '@'.$acc->username : ($acc->phone_number_masked ?: 'Siap') }}
                                        </div>
                                    </div>
                                </label>
                            @endforeach
                        </div>
                    </div>

                    <div>
                        <div class="flex items-center justify-between mb-2">
                            <label for="links" class="text-sm font-medium text-slate-800">
                                2. Daftar Link Grup Telegram (1 link per baris)
                            </label>
                            <span class="text-xs font-medium"
                                  :class="lineCount > maxLinks ? 'text-rose-600' : 'text-slate-500'"
                                  x-text="lineCount + ' / maks ' + maxLinks + ' link'"></span>
                        </div>

                        <textarea id="links" name="links" rows="9" required
                                  x-model="rawLinks"
                                  placeholder="https://t.me/namagrup_lpm&#10;@namagrup_jualbeli&#10;https://t.me/+AbCdEf123456&#10;https://t.me/joinchat/XyZ987654"
                                  class="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm font-mono focus:border-emerald-500 focus:ring-emerald-500"></textarea>
                        <p class="text-xs text-slate-500 mt-1.5">
                            Mendukung link publik (<code>https://t.me/username</code>, <code>@username</code>) dan link undangan privat (<code>https://t.me/+...</code>, <code>https://t.me/joinchat/...</code>). Link duplikat otomatis dibersihkan.
                        </p>
                    </div>

                    <div class="rounded-xl bg-slate-50 border border-slate-200 p-3.5 text-xs text-slate-600 space-y-1">
                        <div><strong>Perlindungan Anti-Ban Aktif:</strong> Tiap akun menjalankan join satu per satu dengan jeda acak <strong>{{ $pacingMin }}–{{ $pacingMax }} detik</strong> antar grup, dan tidak bentrok dengan antrean forward promo.</div>
                        <div><strong>Catatan:</strong> Grup yang berhasil di-join <strong>tidak otomatis</strong> masuk ke menu <em>Grup Tersimpan</em>. Anda tetap bisa memilih grup mana yang ingin dijadikan target promosi di menu <em>Grup Tersimpan</em>.</div>
                    </div>

                    <button type="submit"
                            :disabled="submitting || selectedAccounts.length === 0 || lineCount === 0"
                            class="w-full py-2.5 px-4 rounded-xl bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white text-sm font-semibold">
                        <span x-show="!submitting">Mulai Join Otomatis</span>
                        <span x-show="submitting" x-cloak>Menyimpan Antrean...</span>
                    </button>
                </form>
            @endif
        </div>

        {{-- Riwayat Batch Join --}}
        <div class="bg-white border border-slate-200 rounded-2xl p-5 shadow-sm">
            <h2 class="text-base font-semibold text-slate-900 mb-3">Riwayat Batch Join</h2>

            <div class="space-y-3">
                @forelse ($batches as $batch)
                    @php
                        $counts = $batch->items->countBy('status');
                    @endphp
                    <a href="{{ route('group-joins.show', $batch) }}"
                       class="block p-3.5 rounded-xl border border-slate-200 hover:border-emerald-400 transition">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-sm font-semibold text-slate-900">Batch #{{ $batch->id }}</span>
                            <span class="text-[11px] text-slate-500">
                                {{ $batch->created_at?->setTimezone($tz)->format('d M H:i') }} WIB
                            </span>
                        </div>
                        <div class="text-xs text-slate-600 mt-0.5">
                            {{ $batch->total_links }} link &times; {{ $batch->total_accounts }} akun
                        </div>
                        <div class="flex flex-wrap gap-1 mt-2 text-[10px] font-medium">
                            @if ($counts->get('joined')) <span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800">{{ $counts->get('joined') }} Join</span> @endif
                            @if ($counts->get('already_member')) <span class="px-2 py-0.5 rounded-full bg-sky-100 text-sky-800">{{ $counts->get('already_member') }} Sudah Masuk</span> @endif
                            @if ($counts->get('join_request_sent')) <span class="px-2 py-0.5 rounded-full bg-indigo-100 text-indigo-800">{{ $counts->get('join_request_sent') }} Minta Izin</span> @endif
                            @if ($counts->get('processing')) <span class="px-2 py-0.5 rounded-full bg-blue-100 text-blue-800">{{ $counts->get('processing') }} Proses</span> @endif
                            @if ($counts->get('pending')) <span class="px-2 py-0.5 rounded-full bg-slate-100 text-slate-700">{{ $counts->get('pending') }} Menunggu</span> @endif
                            @if ($counts->get('failed')) <span class="px-2 py-0.5 rounded-full bg-rose-100 text-rose-800">{{ $counts->get('failed') }} Gagal</span> @endif
                            @if ($counts->get('cancelled')) <span class="px-2 py-0.5 rounded-full bg-slate-200 text-slate-600">{{ $counts->get('cancelled') }} Batal</span> @endif
                        </div>
                    </a>
                @empty
                    <p class="text-xs text-slate-400 text-center py-6">Belum ada riwayat batch join grup.</p>
                @endforelse
            </div>

            <div class="mt-4">
                {{ $batches->links() }}
            </div>
        </div>
    </div>
@endsection
