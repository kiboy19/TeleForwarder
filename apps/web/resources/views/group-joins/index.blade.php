@extends('layouts.app')

@section('title', 'Join Grup Otomatis — Rajahemat')

@section('content')
    <div class="mb-6">
        <h1 class="text-2xl font-bold tracking-tight text-slate-900">Join Grup Otomatis</h1>
        <p class="text-sm text-slate-600 mt-1">
            Tempelkan daftar link grup Telegram (1 link per baris) untuk di-join secara otomatis oleh satu atau beberapa akun dengan jeda anti-ban aman.
        </p>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
        {{-- Form Buat Batch Join --}}
        <div class="lg:col-span-8 studio-card"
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
            <div class="studio-card-head">
                <h2 class="studio-card-title">
                    <i class="fa-solid fa-user-plus text-sky-600" aria-hidden="true"></i>
                    <span>Buat Antrean Join Baru</span>
                </h2>
                <span class="text-xs font-semibold"
                      :class="lineCount > maxLinks ? 'text-rose-600' : 'text-slate-500'"
                      x-text="lineCount + ' / maks ' + maxLinks + ' link'"></span>
            </div>

            <div class="studio-card-body">
                @if ($selectableAccounts->isEmpty())
                    <div class="rounded-xl bg-amber-50 border border-amber-200 text-amber-800 p-4 text-sm flex items-start gap-2.5">
                        <i class="fa-solid fa-triangle-exclamation text-amber-600 mt-0.5 shrink-0" aria-hidden="true"></i>
                        <div>
                            Belum ada akun Telegram berstatus <strong>Siap</strong> (atau semua akun sedang dijeda).
                            Buka menu <a href="{{ route('accounts.index') }}" class="underline font-semibold">Akun Telegram</a> untuk menghubungkan akun terlebih dahulu.
                        </div>
                    </div>
                @else
                    <form method="POST" action="{{ route('group-joins.store') }}" class="space-y-5"
                          @submit="if (submitting) { $event.preventDefault(); return; } submitting = true;">
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">

                        <div>
                            <div class="flex items-center justify-between mb-2">
                                <label class="text-xs font-bold text-slate-800">
                                    <i class="fa-solid fa-users text-sky-600 mr-1" aria-hidden="true"></i> 1. Pilih Akun Telegram
                                </label>
                                <div class="flex gap-2 text-xs">
                                    <button type="button" @click="selectAll()" class="text-sky-700 font-semibold hover:underline cursor-pointer">Pilih Semua</button>
                                    <span class="text-slate-300">|</span>
                                    <button type="button" @click="clearAll()" class="text-slate-500 hover:underline cursor-pointer">Hapus Pilihan</button>
                                </div>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                @foreach ($selectableAccounts as $acc)
                                    <label class="flex items-center gap-2.5 p-3 rounded-xl border border-[#DCE4F0] bg-[#F8FAFD] hover:border-sky-400 cursor-pointer text-sm transition">
                                        <input type="checkbox" name="account_ids[]" value="{{ $acc->id }}"
                                               x-model="selectedAccounts"
                                               class="rounded border-[#C3D0E2] text-sky-600 focus:ring-sky-500">
                                        <div class="min-w-0">
                                            <div class="font-semibold text-slate-900 truncate">{{ $acc->label }}</div>
                                            <div class="text-xs text-slate-500 font-mono truncate">
                                                {{ $acc->username ? '@'.$acc->username : ($acc->phone_number_masked ?: 'Siap') }}
                                            </div>
                                        </div>
                                    </label>
                                @endforeach
                            </div>
                        </div>

                        <div>
                            <div class="flex items-center justify-between mb-2">
                                <label for="links" class="text-xs font-bold text-slate-800">
                                    <i class="fa-solid fa-link text-sky-600 mr-1" aria-hidden="true"></i> 2. Daftar Link Grup Telegram (1 link per baris)
                                </label>
                                <span class="text-xs font-semibold"
                                      :class="lineCount > maxLinks ? 'text-rose-600' : 'text-slate-500'"
                                      x-text="lineCount + ' / maks ' + maxLinks + ' link'"></span>
                            </div>

                            <textarea id="links" name="links" rows="9" required
                                      x-model="rawLinks"
                                      placeholder="https://t.me/namagrup_lpm&#10;@namagrup_jualbeli&#10;https://t.me/+AbCdEf123456&#10;https://t.me/joinchat/XyZ987654"
                                      class="studio-input font-mono text-xs sm:text-sm"></textarea>
                            <p class="text-xs text-slate-500 mt-1.5">
                                Mendukung link publik (<code class="font-mono">https://t.me/username</code>, <code class="font-mono">@username</code>) dan link undangan privat (<code class="font-mono">https://t.me/+...</code>, <code class="font-mono">https://t.me/joinchat/...</code>). Link duplikat otomatis dibersihkan.
                            </p>
                        </div>

                        <div class="rounded-xl bg-[#F8FAFD] border border-[#DCE4F0] p-3.5 text-xs text-slate-600 space-y-1">
                            <div><i class="fa-solid fa-shield-halved text-teal-600 mr-1" aria-hidden="true"></i><strong>Perlindungan Anti-Ban Aktif:</strong> Tiap akun menjalankan join satu per satu dengan jeda acak <strong>{{ $pacingMin }}–{{ $pacingMax }} detik</strong> antar grup, dan tidak bentrok dengan antrean forward promo.</div>
                            <div><strong>Catatan:</strong> Grup yang berhasil di-join <strong>tidak otomatis</strong> masuk ke menu <em>Grup Tersimpan</em>. Anda tetap bisa memilih grup mana yang ingin dijadikan target promosi di menu <em>Grup Tersimpan</em>.</div>
                        </div>

                        <button type="submit"
                                :disabled="submitting || selectedAccounts.length === 0 || lineCount === 0"
                                class="studio-btn-primary w-full py-2.5">
                            <i class="fa-solid fa-play" aria-hidden="true"></i>
                            <span x-show="!submitting">Mulai Join Otomatis</span>
                            <span x-show="submitting" x-cloak>Menyimpan Antrean...</span>
                        </button>
                    </form>
                @endif
            </div>
        </div>

        {{-- Riwayat Batch Join --}}
        <div class="lg:col-span-4 studio-card">
            <div class="studio-card-head">
                <h2 class="studio-card-title">
                    <i class="fa-solid fa-list-check text-teal-600" aria-hidden="true"></i>
                    <span>Riwayat Batch Join</span>
                </h2>
            </div>

            <div class="studio-card-body">
                <div class="space-y-3">
                    @forelse ($batches as $batch)
                        @php
                            $counts = $batch->items->countBy('status');
                        @endphp
                        <a href="{{ route('group-joins.show', $batch) }}"
                           class="block p-3.5 rounded-xl border border-[#DCE4F0] bg-[#F8FAFD] hover:border-sky-400 hover:bg-white transition">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-sm font-bold text-slate-900">Batch #{{ $batch->id }}</span>
                                <span class="text-[11px] font-mono text-slate-500">
                                    {{ $batch->created_at?->setTimezone($tz)->format('d M H:i') }} WIB
                                </span>
                            </div>
                            <div class="text-xs text-slate-600 mt-0.5">
                                {{ $batch->total_links }} link &times; {{ $batch->total_accounts }} akun
                            </div>
                            <div class="flex flex-wrap gap-1 mt-2 text-[10px] font-semibold">
                                @if ($counts->get('joined')) <span class="px-2 py-0.5 rounded-full bg-teal-100 text-teal-800">{{ $counts->get('joined') }} Join</span> @endif
                                @if ($counts->get('already_member')) <span class="px-2 py-0.5 rounded-full bg-sky-100 text-sky-800">{{ $counts->get('already_member') }} Sudah Masuk</span> @endif
                                @if ($counts->get('join_request_sent')) <span class="px-2 py-0.5 rounded-full bg-indigo-100 text-indigo-800">{{ $counts->get('join_request_sent') }} Minta Izin</span> @endif
                                @if ($counts->get('processing')) <span class="px-2 py-0.5 rounded-full bg-blue-100 text-blue-800">{{ $counts->get('processing') }} Proses</span> @endif
                                @if ($counts->get('pending')) <span class="px-2 py-0.5 rounded-full bg-slate-200 text-slate-700">{{ $counts->get('pending') }} Menunggu</span> @endif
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
    </div>
@endsection
