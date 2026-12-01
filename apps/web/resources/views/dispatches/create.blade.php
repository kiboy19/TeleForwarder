@extends('layouts.app')

@section('title', 'Buat Pengiriman Promo — Rajahemat')

@section('content')
    @php
        $accountsPayload = $accounts->map(fn ($a) => [
            'id' => $a->id,
            'label' => $a->label,
            'username' => $a->username,
            'store_bot_chat_id' => $a->store_bot_chat_id,
            'groups' => $a->savedGroups->map(fn ($g) => [
                'id' => $g->id,
                'chat_id' => $g->chat_id,
                'topic_id' => $g->topic_id,
                'chat_title' => $g->chat_title,
                'topic_title' => $g->topic_title,
                'posting_rules_note' => $g->posting_rules_note,
                'tag_ids' => $g->tags->pluck('id')->all(),
            ])->all(),
            'tags' => $a->tags->map(fn ($t) => ['id' => $t->id, 'name' => $t->name])->all(),
        ])->values()->all();
    @endphp

    <div class="mb-6">
        <h1 class="text-2xl font-bold text-slate-900">Buat Pengiriman Promo</h1>
        <p class="text-sm text-slate-600 mt-1">Pilih akun, ambil foto broadcast dari bot toko, pilih tujuan tanpa duplikasi, lalu konfirmasi.</p>
    </div>

    @if ($accounts->isEmpty())
        <div class="bg-white border border-amber-200 rounded-2xl p-6 text-sm text-amber-800">
            Belum ada akun Telegram yang berstatus <strong>Siap</strong> (dan tidak sedang dijeda). Silakan siapkan akun di menu <a href="{{ route('accounts.index') }}" class="underline font-medium">Akun Telegram</a>.
        </div>
    @else
        <div x-data="{
            accounts: @js($accountsPayload),
            selectedAccountId: @js(old('telegram_account_id', $accounts->first()->id)),
            loadingMessages: false,
            messagesError: '',
            messages: [],
            selectedMessage: null,
            selectedGroupIds: [],
            selectedTagIds: [],
            excludedGroupIds: [],
            mode: @js(old('mode', 'immediate')),
            scheduledForWib: @js(old('scheduled_for_wib', $defaultWibSchedule)),
            showConfirm: false,
            get activeAccount() {
                return this.accounts.find(a => a.id === this.selectedAccountId) || null;
            },
            get deduplicatedTargets() {
                if (!this.activeAccount) return [];
                const seen = new Set();
                const out = [];
                for (const g of this.activeAccount.groups) {
                    const viaDirect = this.selectedGroupIds.includes(g.id);
                    const viaTag = g.tag_ids.some(tid => this.selectedTagIds.includes(tid));
                    if ((!viaDirect && !viaTag) || this.excludedGroupIds.includes(g.id)) continue;
                    const key = g.chat_id + ':' + (g.topic_id || 0);
                    if (seen.has(key)) continue;
                    seen.add(key);
                    out.push(g);
                }
                return out;
            },
            onAccountChange() {
                this.messages = [];
                this.selectedMessage = null;
                this.selectedGroupIds = [];
                this.selectedTagIds = [];
                this.excludedGroupIds = [];
                this.showConfirm = false;
                this.loadMessages();
            },
            async loadMessages() {
                if (!this.activeAccount) return;
                this.loadingMessages = true;
                this.messagesError = '';
                try {
                    const url = '{{ url('/dispatches/accounts') }}/' + this.activeAccount.id + '/messages';
                    const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
                    const data = await res.json();
                    if (!res.ok) throw new Error(data.error || 'Gagal memuat pesan bot toko');
                    this.messages = data.messages || [];
                } catch (e) {
                    this.messagesError = e.message;
                } finally {
                    this.loadingMessages = false;
                }
            },
            toggleItem(list, id) {
                const idx = list.indexOf(id);
                if (idx >= 0) list.splice(idx, 1);
                else list.push(id);
            },
            excludeTarget(id) {
                if (!this.excludedGroupIds.includes(id)) this.excludedGroupIds.push(id);
            }
        }" x-init="loadMessages()" class="space-y-6">
            {{-- Langkah 1: Pilih Akun --}}
            <div class="bg-white border border-slate-200 rounded-2xl p-5 shadow-sm">
                <div class="text-xs font-semibold uppercase tracking-wide text-emerald-700 mb-2">Langkah 1 — Akun Pengirim</div>
                <select x-model="selectedAccountId" @change="onAccountChange()"
                        class="w-full md:w-96 rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    <template x-for="acc in accounts" :key="acc.id">
                        <option :value="acc.id" x-text="acc.label + (acc.username ? ' (@' + acc.username + ')' : '')"></option>
                    </template>
                </select>
            </div>

            {{-- Langkah 2: Pilih Pesan Foto + Caption --}}
            <div class="bg-white border border-slate-200 rounded-2xl p-5 shadow-sm">
                <div class="flex items-center justify-between mb-3">
                    <div class="text-xs font-semibold uppercase tracking-wide text-emerald-700">Langkah 2 — Pesan Broadcast Bot Toko</div>
                    <button type="button" @click="loadMessages()" :disabled="loadingMessages"
                            class="px-3 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-xs font-medium">
                        <span x-text="loadingMessages ? 'Memuat...' : 'Muat Ulang Pesan'"></span>
                    </button>
                </div>

                <template x-if="messagesError">
                    <div class="rounded-lg bg-rose-50 border border-rose-200 text-rose-700 text-xs p-3 mb-3" x-text="messagesError"></div>
                </template>

                <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    <div class="max-h-72 overflow-y-auto divide-y divide-slate-100 border border-slate-100 rounded-xl">
                        <template x-for="msg in messages" :key="msg.message_id">
                            <button type="button" @click="selectedMessage = msg"
                                    :class="selectedMessage?.message_id === msg.message_id ? 'bg-emerald-50 border-l-4 border-emerald-600' : 'hover:bg-slate-50'"
                                    class="w-full text-left p-3 transition">
                                <div class="flex items-center justify-between text-xs mb-1">
                                    <span class="font-mono text-slate-500" x-text="'#' + msg.message_id"></span>
                                    <span :class="msg.can_be_forwarded ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800'"
                                          class="px-2 py-0.5 rounded-full text-[10px] font-medium"
                                          x-text="msg.can_be_forwarded ? 'Dapat Diteruskan' : 'Diproteksi'"></span>
                                </div>
                                <p class="text-xs text-slate-700 line-clamp-2" x-text="msg.caption || '(Foto tanpa caption)'"></p>
                            </button>
                        </template>
                        <div x-show="!loadingMessages && messages.length === 0" class="p-6 text-center text-xs text-slate-400">
                            Belum ada pesan foto di chat bot toko akun ini.
                        </div>
                    </div>

                    <div class="border border-slate-200 rounded-xl p-4 bg-slate-50">
                        <div class="text-xs font-semibold text-slate-600 mb-2">Preview Pesan Terpilih</div>
                        <template x-if="selectedMessage">
                            <div class="space-y-3">
                                <img :src="'{{ url('/previews') }}/' + activeAccount.id + '/' + selectedMessage.photo_file_id"
                                     alt="Preview Promo" class="max-h-56 rounded-lg border border-slate-200 object-contain bg-white">
                                <p class="text-xs text-slate-800 whitespace-pre-line" x-text="selectedMessage.caption || '(Tanpa caption)'"></p>
                            </div>
                        </template>
                        <div x-show="!selectedMessage" class="text-xs text-slate-400 py-8 text-center">
                            Pilih satu pesan foto dari daftar di sebelah kiri untuk melihat preview.
                        </div>
                    </div>
                </div>
            </div>

            {{-- Langkah 3: Pilih Tujuan & Waktu Kirim --}}
            <div class="bg-white border border-slate-200 rounded-2xl p-5 shadow-sm space-y-4">
                <div class="text-xs font-semibold uppercase tracking-wide text-emerald-700">Langkah 3 — Tujuan &amp; Waktu Pengiriman</div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <div class="text-xs font-medium text-slate-700 mb-2">Pilih Berdasarkan Tag</div>
                        <div class="flex flex-wrap gap-2">
                            <template x-for="tag in (activeAccount?.tags || [])" :key="tag.id">
                                <button type="button" @click="toggleItem(selectedTagIds, tag.id)"
                                        :class="selectedTagIds.includes(tag.id) ? 'bg-emerald-600 text-white border-emerald-600' : 'bg-white text-slate-700 border-slate-300'"
                                        class="px-3 py-1 rounded-full border text-xs font-medium">
                                    #<span x-text="tag.name"></span>
                                </button>
                            </template>
                        </div>

                        <div class="text-xs font-medium text-slate-700 mt-4 mb-2">Atau Pilih Grup Individual</div>
                        <div class="max-h-52 overflow-y-auto space-y-1 border border-slate-100 rounded-xl p-2">
                            <template x-for="g in (activeAccount?.groups || [])" :key="g.id">
                                <label class="flex items-start gap-2 text-xs p-1.5 rounded hover:bg-slate-50 cursor-pointer">
                                    <input type="checkbox" :checked="selectedGroupIds.includes(g.id)" @change="toggleItem(selectedGroupIds, g.id); excludedGroupIds = excludedGroupIds.filter(x => x !== g.id)">
                                    <div>
                                        <div class="font-medium text-slate-800" x-text="g.chat_title + (g.topic_title ? ' / ' + g.topic_title : '')"></div>
                                        <div x-show="g.posting_rules_note" class="text-[11px] text-amber-700" x-text="g.posting_rules_note"></div>
                                    </div>
                                </label>
                            </template>
                        </div>
                    </div>

                    <div class="space-y-4">
                        <div class="border border-slate-200 rounded-xl p-3 bg-slate-50">
                            <div class="flex items-center justify-between mb-2">
                                <span class="text-xs font-semibold text-slate-700">Daftar Tujuan Akhir (Terdeduplikasi)</span>
                                <span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 text-xs font-semibold" x-text="deduplicatedTargets.length + ' grup'"></span>
                            </div>
                            <div class="max-h-40 overflow-y-auto space-y-1">
                                <template x-for="t in deduplicatedTargets" :key="t.id">
                                    <div class="flex items-center justify-between bg-white border border-slate-200 rounded-lg px-2.5 py-1.5 text-xs">
                                        <div>
                                            <div class="font-medium text-slate-800" x-text="t.chat_title + (t.topic_title ? ' / ' + t.topic_title : '')"></div>
                                            <div x-show="t.posting_rules_note" class="text-[10px] text-amber-700" x-text="t.posting_rules_note"></div>
                                        </div>
                                        <button type="button" @click="excludeTarget(t.id)" class="text-slate-400 hover:text-rose-600 ml-2">&times;</button>
                                    </div>
                                </template>
                            </div>
                        </div>

                        <div class="border border-slate-200 rounded-xl p-3 space-y-3">
                            <div class="text-xs font-semibold text-slate-700">Waktu Pengiriman</div>
                            <div class="flex gap-4 text-xs">
                                <label class="inline-flex items-center gap-1.5 cursor-pointer">
                                    <input type="radio" value="immediate" x-model="mode">
                                    <span>Kirim Sekarang</span>
                                </label>
                                <label class="inline-flex items-center gap-1.5 cursor-pointer">
                                    <input type="radio" value="scheduled" x-model="mode">
                                    <span>Jadwalkan Sekali Kirim (WIB)</span>
                                </label>
                            </div>
                            <div x-show="mode === 'scheduled'">
                                <label class="block text-xs text-slate-600 mb-1">Tanggal &amp; Jam WIB (min. +2 menit, maks. 365 hari)</label>
                                <input type="datetime-local" x-model="scheduledForWib"
                                       class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Langkah 4: Ringkasan & Konfirmasi --}}
            <form method="POST" action="{{ route('dispatches.store') }}" class="bg-white border border-emerald-200 rounded-2xl p-5 shadow-sm">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                <input type="hidden" name="telegram_account_id" :value="selectedAccountId">
                <input type="hidden" name="source_message_id" :value="selectedMessage?.message_id || ''">
                <input type="hidden" name="source_message_date_utc" :value="selectedMessage?.date_utc || ''">
                <input type="hidden" name="source_caption" :value="selectedMessage?.caption || ''">
                <input type="hidden" name="photo_file_id" :value="selectedMessage?.photo_file_id || ''">
                <input type="hidden" name="mode" :value="mode">
                <input type="hidden" name="scheduled_for_wib" :value="mode === 'scheduled' ? scheduledForWib : ''">
                <template x-for="t in deduplicatedTargets" :key="'h-' + t.id">
                    <input type="hidden" name="saved_group_ids[]" :value="t.id">
                </template>

                <div class="text-xs font-semibold uppercase tracking-wide text-emerald-700 mb-2">Langkah 4 — Ringkasan &amp; Konfirmasi</div>
                <div class="text-sm text-slate-700 space-y-1 mb-4">
                    <div>Akun Pengirim: <strong x-text="activeAccount?.label"></strong></div>
                    <div>Pesan Promo: <strong x-text="selectedMessage ? ('#' + selectedMessage.message_id) : 'Belum dipilih'"></strong></div>
                    <div>Jumlah Tujuan Final: <strong x-text="deduplicatedTargets.length + ' grup'"></strong></div>
                    <div>Waktu: <strong x-text="mode === 'scheduled' ? (scheduledForWib + ' WIB') : 'Kirim Sekarang'"></strong></div>
                </div>

                <button type="submit"
                        :disabled="!selectedMessage || !selectedMessage.can_be_forwarded || deduplicatedTargets.length === 0"
                        class="px-5 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 disabled:bg-slate-300 text-white text-sm font-semibold transition">
                    Konfirmasi &amp; Jalankan Pengiriman
                </button>
            </form>
        </div>
    @endif
@endsection
