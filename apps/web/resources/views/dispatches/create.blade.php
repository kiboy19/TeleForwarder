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
                'can_send_photos' => $g->can_send_photos,
                'posting_rules_note' => $g->posting_rules_note,
                'tag_ids' => $g->tags->pluck('id')->all(),
            ])->all(),
            'tags' => $a->tags->map(fn ($t) => ['id' => $t->id, 'name' => $t->name])->all(),
        ])->values()->all();

        $initialScheduledTimes = collect((array) old('scheduled_for_wibs', []))
            ->map(fn ($v) => trim((string) $v))
            ->filter(fn ($v) => $v !== '')
            ->values()
            ->all();
        if ($initialScheduledTimes === []) {
            $singleOldSchedule = trim((string) old('scheduled_for_wib', ''));
            $initialScheduledTimes = [$singleOldSchedule !== '' ? $singleOldSchedule : $defaultWibSchedule];
        }
        $initialSelectedGroupIds = array_values(array_map('intval', (array) old('saved_group_ids', [])));
        $initialSourceMessageId = old('source_message_id') ? (int) old('source_message_id') : null;
    @endphp

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-6">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-slate-900">Buat Pengiriman Promo</h1>
            <p class="text-sm text-slate-600 mt-1">Pilih akun, ambil foto broadcast dari bot toko, pilih tujuan tanpa duplikasi, lalu konfirmasi.</p>
        </div>
        <a href="{{ route('campaigns.create') }}" class="studio-btn-teal text-xs">
            <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>
            <span>Butuh Bagi Beban Multi-Akun?</span>
        </a>
    </div>

    @if ($accounts->isEmpty())
        <div class="studio-card border-amber-200">
            <div class="studio-card-body text-sm text-amber-800 flex items-center gap-2.5">
                <i class="fa-solid fa-triangle-exclamation text-amber-600" aria-hidden="true"></i>
                <span>Belum ada akun Telegram yang berstatus <strong>Siap</strong> (dan tidak sedang dijeda). Silakan siapkan akun di menu <a href="{{ route('accounts.index') }}" class="underline font-semibold">Akun Telegram</a>.</span>
            </div>
        </div>
    @else
        <div x-data="{
            accounts: @js($accountsPayload),
            selectedAccountId: @js(old('telegram_account_id', $accounts->first()->id)),
            loadingMessages: false,
            messagesError: '',
            messages: [],
            selectedMessage: null,
            pendingSourceMessageId: @js($initialSourceMessageId),
            selectedGroupIds: @js($initialSelectedGroupIds),
            selectedTagIds: [],
            excludedGroupIds: [],
            groupMediaFilter: 'all',
            mode: @js(old('mode', 'immediate')),
            defaultWibSchedule: @js($defaultWibSchedule),
            scheduledTimes: @js($initialScheduledTimes),
            staggerTargets: @js(old('stagger_targets', '1') ? true : false),
            maxBulkSchedules: {{ \App\Services\DispatchCreator::MAX_BULK_SCHEDULES }},
            showConfirm: false,
            get activeAccount() {
                return this.accounts.find(a => a.id === this.selectedAccountId) || null;
            },
            get filteredAccountGroups() {
                const groups = this.activeAccount?.groups || [];
                if (this.groupMediaFilter === 'supported') {
                    return groups.filter(g => g.can_send_photos === true);
                }
                return groups;
            },
            get photoSupportedGroupsCount() {
                return (this.activeAccount?.groups || []).filter(g => g.can_send_photos === true).length;
            },
            get selectedRestrictedTargetsCount() {
                return this.deduplicatedTargets.filter(g => g.can_send_photos === false).length;
            },
            get allGroupsSelected() {
                const groups = this.filteredAccountGroups;
                return groups.length > 0 && groups.every(g => this.selectedGroupIds.includes(g.id) && !this.excludedGroupIds.includes(g.id));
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
            get validScheduledTimes() {
                return this.scheduledTimes
                    .map(t => (t || '').trim())
                    .filter(t => t !== '');
            },
            get sortedScheduledTimes() {
                return [...this.validScheduledTimes].sort();
            },
            get hasEmptySchedules() {
                return this.scheduledTimes.some(t => !(t || '').trim());
            },
            get hasDuplicateSchedules() {
                const valid = this.validScheduledTimes;
                return new Set(valid).size !== valid.length;
            },
            get safetyWarnings() {
                if (this.mode !== 'scheduled') return [];
                const slots = this.sortedScheduledTimes;
                const targetCount = this.deduplicatedTargets.length;
                if (slots.length === 0 || targetCount === 0) return [];

                const warnings = [];
                const perDayCounts = {};
                const parsedMs = [];
                let hasDawnSlot = false;

                for (const s of slots) {
                    const m = s.match(/^(\d{4}-\d{2}-\d{2})T(\d{2}):(\d{2})/);
                    if (!m) continue;
                    const dayKey = m[1];
                    const hour = Number(m[2]);
                    const minute = Number(m[3]);
                    perDayCounts[dayKey] = (perDayCounts[dayKey] || 0) + targetCount;
                    if (hour < 7) hasDawnSlot = true;
                    const [y, mo, d] = dayKey.split('-').map(Number);
                    parsedMs.push(Date.UTC(y, mo - 1, d, hour, minute));
                }

                const maxPerDay = Math.max(0, ...Object.values(perDayCounts));
                if (maxPerDay > 100) {
                    warnings.push(`Beban harian mencapai ${maxPerDay} pengiriman/hari pada 1 akun (disarankan maks. 100/hari/akun atau bagi grup lewat menu Kampanye Multi-Akun).`);
                }

                parsedMs.sort((a, b) => a - b);
                for (let i = 1; i < parsedMs.length; i++) {
                    const diffMinutes = (parsedMs[i] - parsedMs[i - 1]) / 60000;
                    if (diffMinutes < 120) {
                        warnings.push('Terdapat jarak antar-jadwal kurang dari 2 jam pada akun ini (disarankan 3–4 jam sekali agar aman dari anti-spam).');
                        break;
                    }
                }

                if (hasDawnSlot) {
                    warnings.push('Terdapat jadwal di jam subuh (00:00–06:59 WIB). Disarankan kirim pada jam aktif manusia (09:00–21:00 WIB).');
                }

                return warnings;
            },
            onAccountChange() {
                this.messages = [];
                this.selectedMessage = null;
                this.pendingSourceMessageId = null;
                this.selectedGroupIds = [];
                this.selectedTagIds = [];
                this.excludedGroupIds = [];
                this.groupMediaFilter = 'all';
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
                    if (this.pendingSourceMessageId !== null) {
                        const found = this.messages.find(m => Number(m.message_id) === Number(this.pendingSourceMessageId));
                        if (found) this.selectedMessage = found;
                        this.pendingSourceMessageId = null;
                    }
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
            toggleGroup(id) {
                if (this.excludedGroupIds.includes(id)) {
                    this.excludedGroupIds = this.excludedGroupIds.filter(x => x !== id);
                    if (!this.selectedGroupIds.includes(id)) this.selectedGroupIds.push(id);
                    return;
                }
                this.toggleItem(this.selectedGroupIds, id);
            },
            toggleSelectAllGroups() {
                const groups = this.filteredAccountGroups;
                const ids = groups.map(g => g.id);
                if (this.allGroupsSelected) {
                    this.selectedGroupIds = this.selectedGroupIds.filter(id => !ids.includes(id));
                    this.selectedTagIds = [];
                    this.excludedGroupIds = [];
                } else {
                    this.selectedGroupIds = Array.from(new Set([...this.selectedGroupIds, ...ids]));
                    this.excludedGroupIds = this.excludedGroupIds.filter(id => !ids.includes(id));
                }
            },
            selectPhotoSupportedGroups() {
                const supportedIds = (this.activeAccount?.groups || [])
                    .filter(g => g.can_send_photos === true)
                    .map(g => g.id);
                this.selectedTagIds = [];
                this.selectedGroupIds = supportedIds;
                this.excludedGroupIds = [];
            },
            clearAllTargets() {
                this.selectedGroupIds = [];
                this.selectedTagIds = [];
                this.excludedGroupIds = [];
            },
            excludeTarget(id) {
                this.selectedGroupIds = this.selectedGroupIds.filter(x => x !== id);
                if (!this.excludedGroupIds.includes(id)) this.excludedGroupIds.push(id);
            },
            shiftWibInput(value, offsetHours) {
                const base = (value || this.defaultWibSchedule || '').trim();
                const match = base.match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/);
                if (!match) return this.defaultWibSchedule;
                const [, y, m, d, hh, mm] = match.map(Number);
                const dt = new Date(Date.UTC(y, m - 1, d, hh, mm) + offsetHours * 3600 * 1000);
                const pad = (n) => String(n).padStart(2, '0');
                return `${dt.getUTCFullYear()}-${pad(dt.getUTCMonth() + 1)}-${pad(dt.getUTCDate())}T${pad(dt.getUTCHours())}:${pad(dt.getUTCMinutes())}`;
            },
            addSchedule(offsetHours = 1) {
                if (this.scheduledTimes.length >= this.maxBulkSchedules) return;
                const nonEmpty = this.validScheduledTimes;
                const base = nonEmpty.length > 0 ? nonEmpty[nonEmpty.length - 1] : this.defaultWibSchedule;
                let candidate = this.shiftWibInput(base, offsetHours);
                while (this.scheduledTimes.includes(candidate)) {
                    candidate = this.shiftWibInput(candidate, offsetHours);
                }
                this.scheduledTimes.push(candidate);
            },
            removeSchedule(idx) {
                if (this.scheduledTimes.length <= 1) return;
                this.scheduledTimes.splice(idx, 1);
            },
            formatWibLabel(slot) {
                return (slot || '').replace('T', ' ') + ' WIB';
            }
        }" x-init="loadMessages()" class="space-y-6">

            {{-- Langkah 1: Pilih Akun --}}
            <div class="studio-card">
                <div class="studio-card-head">
                    <span class="studio-card-title">
                        <span class="w-6 h-6 rounded-full bg-sky-600 text-white text-xs grid place-items-center font-bold">1</span>
                        <i class="fa-brands fa-telegram text-[#229ED9]" aria-hidden="true"></i>
                        <span>Akun Pengirim</span>
                    </span>
                </div>
                <div class="studio-card-body">
                    <select x-model="selectedAccountId" @change="onAccountChange()" class="studio-input md:w-96">
                        <template x-for="acc in accounts" :key="acc.id">
                            <option :value="acc.id" x-text="acc.label + (acc.username ? ' (@' + acc.username + ')' : '')"></option>
                        </template>
                    </select>
                </div>
            </div>

            {{-- Langkah 2: Pilih Pesan Foto + Caption --}}
            <div class="studio-card">
                <div class="studio-card-head">
                    <span class="studio-card-title">
                        <span class="w-6 h-6 rounded-full bg-sky-600 text-white text-xs grid place-items-center font-bold">2</span>
                        <i class="fa-solid fa-robot text-sky-600" aria-hidden="true"></i>
                        <span>Pesan Broadcast Bot Toko</span>
                    </span>
                    <button type="button" @click="loadMessages()" :disabled="loadingMessages" class="studio-btn-outline">
                        <i class="fa-solid fa-arrows-rotate text-sky-600" :class="loadingMessages ? 'fa-spin' : ''" aria-hidden="true"></i>
                        <span x-text="loadingMessages ? 'Memuat...' : 'Muat Ulang Pesan'"></span>
                    </button>
                </div>

                <div class="studio-card-body">
                    <template x-if="messagesError">
                        <div class="rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs p-3 mb-3" x-text="messagesError"></div>
                    </template>

                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                        <div class="max-h-72 overflow-y-auto divide-y divide-[#DCE4F0] border border-[#DCE4F0] rounded-xl">
                            <template x-for="msg in messages" :key="msg.message_id">
                                <button type="button" @click="selectedMessage = msg"
                                        :class="selectedMessage?.message_id === msg.message_id ? 'bg-sky-50 border-l-4 border-sky-600' : 'hover:bg-[#F8FAFD]'"
                                        class="w-full text-left p-3 transition cursor-pointer">
                                    <div class="flex items-center justify-between text-xs mb-1">
                                        <span class="font-mono text-slate-500" x-text="'#' + msg.message_id"></span>
                                        <span :class="msg.can_be_forwarded ? 'bg-teal-100 text-teal-800' : 'bg-rose-100 text-rose-800'"
                                              class="px-2 py-0.5 rounded-full text-[10px] font-semibold"
                                              x-text="msg.can_be_forwarded ? 'Dapat Diteruskan' : 'Diproteksi'"></span>
                                    </div>
                                    <p class="text-xs text-slate-700 line-clamp-2" x-text="msg.caption || '(Foto tanpa caption)'"></p>
                                </button>
                            </template>
                            <div x-show="!loadingMessages && messages.length === 0" class="p-6 text-center text-xs text-slate-400">
                                Belum ada pesan foto di chat bot toko akun ini.
                            </div>
                        </div>

                        <div class="border border-[#DCE4F0] rounded-xl p-4 bg-[#F8FAFD]">
                            <div class="text-xs font-bold text-slate-700 mb-2">
                                <i class="fa-regular fa-image text-sky-600 mr-1" aria-hidden="true"></i> Preview Pesan Terpilih
                            </div>
                            <template x-if="selectedMessage">
                                <div class="space-y-3">
                                    <img :src="'{{ url('/previews') }}/' + activeAccount.id + '/' + selectedMessage.photo_file_id"
                                         alt="Preview Promo" class="max-h-56 rounded-xl border border-[#DCE4F0] object-contain bg-white">
                                    <p class="text-xs text-slate-800 whitespace-pre-line" x-text="selectedMessage.caption || '(Tanpa caption)'"></p>
                                </div>
                            </template>
                            <div x-show="!selectedMessage" class="text-xs text-slate-400 py-8 text-center">
                                Pilih satu pesan foto dari daftar di sebelah kiri untuk melihat preview.
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Langkah 3: Pilih Tujuan & Waktu Kirim --}}
            <div class="studio-card">
                <div class="studio-card-head">
                    <span class="studio-card-title">
                        <span class="w-6 h-6 rounded-full bg-sky-600 text-white text-xs grid place-items-center font-bold">3</span>
                        <i class="fa-solid fa-bullseye text-sky-600" aria-hidden="true"></i>
                        <span>Tujuan &amp; Waktu Pengiriman</span>
                    </span>
                    <span class="px-3 py-1 rounded-full bg-teal-100 text-teal-800 text-xs font-semibold" x-text="deduplicatedTargets.length + ' grup tujuan'"></span>
                </div>

                <div class="studio-card-body">
                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
                        <div>
                            <div class="text-xs font-bold text-slate-700 mb-2">
                                <i class="fa-solid fa-tags text-teal-600 mr-1" aria-hidden="true"></i> Pilih Berdasarkan Tag
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <template x-for="tag in (activeAccount?.tags || [])" :key="tag.id">
                                    <button type="button" @click="toggleItem(selectedTagIds, tag.id)"
                                            :class="selectedTagIds.includes(tag.id) ? 'bg-sky-600 text-white border-sky-600' : 'bg-white text-slate-700 border-[#C3D0E2] hover:bg-[#F8FAFD]'"
                                            class="px-3 py-1 rounded-full border text-xs font-semibold transition cursor-pointer">
                                        #<span x-text="tag.name"></span>
                                    </button>
                                </template>
                            </div>

                            <div class="flex flex-wrap items-center justify-between gap-2 mt-4 mb-2">
                                <div class="text-xs font-bold text-slate-700">Atau Pilih Grup Individual</div>
                                <div class="flex flex-wrap items-center gap-2.5">
                                    <button type="button"
                                            x-show="(activeAccount?.groups || []).length > 0"
                                            @click="groupMediaFilter = groupMediaFilter === 'supported' ? 'all' : 'supported'"
                                            :class="groupMediaFilter === 'supported' ? 'bg-teal-600 text-white border-teal-600' : 'bg-white text-teal-800 border-teal-200 hover:bg-teal-50'"
                                            class="px-2.5 py-0.5 rounded-full border text-[11px] font-semibold cursor-pointer transition">
                                        <i class="fa-regular fa-image mr-0.5" aria-hidden="true"></i>
                                        Filter Foto (<span x-text="photoSupportedGroupsCount"></span>)
                                    </button>
                                    <button type="button"
                                            x-show="photoSupportedGroupsCount > 0"
                                            @click="selectPhotoSupportedGroups()"
                                            class="text-[11px] font-semibold text-teal-700 hover:text-teal-900 cursor-pointer">
                                        Pilih Support Foto
                                    </button>
                                    <label x-show="filteredAccountGroups.length > 0"
                                           class="inline-flex items-center gap-1.5 text-xs font-semibold text-sky-700 hover:text-sky-800 cursor-pointer select-none">
                                        <input type="checkbox"
                                               :checked="allGroupsSelected"
                                               @change="toggleSelectAllGroups()"
                                               class="rounded border-[#C3D0E2] text-sky-600 focus:ring-sky-500">
                                        <span>Pilih Semua (<span x-text="filteredAccountGroups.length"></span>)</span>
                                    </label>
                                </div>
                            </div>
                            <div class="max-h-56 overflow-y-auto space-y-1 border border-[#DCE4F0] rounded-xl p-2 bg-[#F8FAFD]">
                                <template x-for="g in filteredAccountGroups" :key="g.id">
                                    <label class="flex items-start gap-2 text-xs p-2 rounded-lg bg-white border border-transparent hover:border-sky-200 cursor-pointer transition">
                                        <input type="checkbox" :checked="selectedGroupIds.includes(g.id) && !excludedGroupIds.includes(g.id)" @change="toggleGroup(g.id)"
                                               class="mt-0.5 rounded border-[#C3D0E2] text-sky-600 focus:ring-sky-500">
                                        <div class="min-w-0 flex-1">
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                <span class="font-semibold text-slate-800" x-text="g.chat_title + (g.topic_title ? ' / ' + g.topic_title : '')"></span>
                                                <span x-show="g.can_send_photos === true" class="px-1.5 py-0.5 rounded-full bg-teal-100 text-teal-800 text-[10px] font-semibold">
                                                    <i class="fa-regular fa-image" aria-hidden="true"></i> Foto
                                                </span>
                                                <span x-show="g.can_send_photos === false" class="px-1.5 py-0.5 rounded-full bg-rose-100 text-rose-800 text-[10px] font-semibold">
                                                    <i class="fa-solid fa-ban" aria-hidden="true"></i> Foto Dibatasi
                                                </span>
                                                <span x-show="g.can_send_photos === null || g.can_send_photos === undefined" class="px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-500 text-[10px] font-medium">
                                                    Belum Dicek
                                                </span>
                                            </div>
                                            <div x-show="g.posting_rules_note" class="text-[11px] text-amber-700" x-text="g.posting_rules_note"></div>
                                        </div>
                                    </label>
                                </template>
                                <div x-show="filteredAccountGroups.length === 0" class="p-4 text-center text-xs text-slate-400">
                                    Tidak ada grup aktif yang cocok untuk filter ini.
                                </div>
                            </div>
                        </div>

                        <div class="space-y-4">
                            <div class="border border-[#DCE4F0] rounded-xl p-3.5 bg-[#F8FAFD]">
                                <div class="flex items-center justify-between mb-2">
                                    <span class="text-xs font-bold text-slate-700">Daftar Tujuan Akhir (Terdeduplikasi)</span>
                                    <div class="flex items-center gap-2">
                                        <button type="button"
                                                x-show="deduplicatedTargets.length > 0"
                                                @click="clearAllTargets()"
                                                class="text-[11px] font-semibold text-slate-500 hover:text-rose-600 cursor-pointer">
                                            Bersihkan
                                        </button>
                                        <span class="px-2.5 py-0.5 rounded-full bg-teal-100 text-teal-800 text-xs font-semibold" x-text="deduplicatedTargets.length + ' grup'"></span>
                                    </div>
                                </div>
                                <div x-show="selectedRestrictedTargetsCount > 0" x-cloak
                                     class="mb-2 rounded-lg bg-amber-50 border border-amber-200 px-2.5 py-1.5 text-[11px] text-amber-800 flex items-start gap-1.5">
                                    <i class="fa-solid fa-triangle-exclamation text-amber-600 mt-0.5 shrink-0" aria-hidden="true"></i>
                                    <span x-text="'Ada ' + selectedRestrictedTargetsCount + ' grup tujuan berstatus Foto Dibatasi. Pengiriman gambar ke grup tersebut kemungkinan ditolak Telegram.'"></span>
                                </div>
                                <div class="max-h-40 overflow-y-auto space-y-1.5">
                                    <template x-for="t in deduplicatedTargets" :key="t.id">
                                        <div class="flex items-center justify-between bg-white border border-[#DCE4F0] rounded-lg px-2.5 py-1.5 text-xs">
                                            <div>
                                                <div class="font-semibold text-slate-800" x-text="t.chat_title + (t.topic_title ? ' / ' + t.topic_title : '')"></div>
                                                <div x-show="t.posting_rules_note" class="text-[10px] text-amber-700" x-text="t.posting_rules_note"></div>
                                            </div>
                                            <button type="button" @click="excludeTarget(t.id)" class="text-slate-400 hover:text-rose-600 ml-2 cursor-pointer">&times;</button>
                                        </div>
                                    </template>
                                </div>
                            </div>

                            <div class="border border-[#DCE4F0] rounded-xl p-4 bg-white space-y-3">
                                <div class="text-xs font-bold text-slate-700">
                                    <i class="fa-regular fa-clock text-sky-600 mr-1" aria-hidden="true"></i> Waktu Pengiriman
                                </div>
                                <div class="flex flex-wrap gap-4 text-xs">
                                    <label class="inline-flex items-center gap-1.5 cursor-pointer font-medium">
                                        <input type="radio" value="immediate" x-model="mode" class="text-sky-600 focus:ring-sky-500">
                                        <span>Kirim Sekarang</span>
                                    </label>
                                    <label class="inline-flex items-center gap-1.5 cursor-pointer font-medium">
                                        <input type="radio" value="scheduled" x-model="mode" class="text-sky-600 focus:ring-sky-500">
                                        <span>Jadwalkan (WIB)</span>
                                    </label>
                                </div>
                                <div x-show="mode === 'scheduled'" class="space-y-2.5">
                                    <div class="flex items-center justify-between gap-2">
                                        <label class="block text-xs text-slate-600">Tanggal &amp; Jam WIB (min. +2 menit, maks. 365 hari)</label>
                                        <span class="text-[11px] font-mono font-semibold text-slate-500 shrink-0" x-text="validScheduledTimes.length + ' / ' + maxBulkSchedules + ' jadwal'"></span>
                                    </div>

                                    <div class="max-h-52 overflow-y-auto space-y-2 pr-0.5">
                                        <template x-for="(slot, idx) in scheduledTimes" :key="idx">
                                            <div class="flex items-center gap-2">
                                                <span class="w-7 text-[11px] font-mono text-slate-500 shrink-0" x-text="'#' + (idx + 1)"></span>
                                                <input type="datetime-local"
                                                       x-model="scheduledTimes[idx]"
                                                       class="studio-input py-1.5 text-sm font-mono">
                                                <button type="button"
                                                        x-show="scheduledTimes.length > 1"
                                                        @click="removeSchedule(idx)"
                                                        title="Hapus jadwal ini"
                                                        class="studio-btn-danger py-1.5 px-2.5">
                                                    &times;
                                                </button>
                                            </div>
                                        </template>
                                    </div>

                                    <div class="flex flex-wrap items-center gap-2 pt-1">
                                        <button type="button"
                                                @click="addSchedule(1)"
                                                :disabled="scheduledTimes.length >= maxBulkSchedules"
                                                class="studio-btn-outline text-sky-700 border-sky-200 bg-sky-50 hover:bg-sky-100">
                                            <i class="fa-solid fa-plus" aria-hidden="true"></i>
                                            <span>Tambah Jadwal (+1 Jam)</span>
                                        </button>
                                        <button type="button"
                                                @click="addSchedule(24)"
                                                :disabled="scheduledTimes.length >= maxBulkSchedules"
                                                class="studio-btn-outline">
                                            <i class="fa-regular fa-calendar-plus text-teal-600" aria-hidden="true"></i>
                                            <span>Besok (Jam Sama)</span>
                                        </button>
                                    </div>

                                    <p x-show="hasEmptySchedules" class="text-[11px] text-rose-600">
                                        Lengkapi atau hapus baris jadwal yang masih kosong.
                                    </p>
                                    <p x-show="!hasEmptySchedules && hasDuplicateSchedules" class="text-[11px] text-rose-600">
                                        Ada waktu jadwal yang sama/duplikat. Ubah atau hapus salah satunya.
                                    </p>

                                    <label x-show="deduplicatedTargets.length > 1"
                                           class="flex items-start gap-2 pt-2.5 border-t border-[#DCE4F0] text-xs text-slate-700 cursor-pointer">
                                        <input type="checkbox" x-model="staggerTargets"
                                               class="mt-0.5 rounded border-[#C3D0E2] text-teal-600 focus:ring-teal-500">
                                        <span>
                                            <strong>Sebar waktu kirim antar-grup (disarankan)</strong>
                                            <span class="block text-[11px] text-slate-500">Acak urutan grup dan beri jeda {{ config('rajahemat.stagger_default_min_sec', 20) }}–{{ config('rajahemat.stagger_default_max_sec', 45) }} detik per grup agar tidak terbit serentak di detik yang sama.</span>
                                        </span>
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Langkah 4: Ringkasan & Konfirmasi --}}
            <form method="POST" action="{{ route('dispatches.store') }}" class="studio-card border-sky-200">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                <input type="hidden" name="telegram_account_id" :value="selectedAccountId">
                <input type="hidden" name="source_message_id" :value="selectedMessage?.message_id || ''">
                <input type="hidden" name="source_message_date_utc" :value="selectedMessage?.date_utc || ''">
                <input type="hidden" name="source_caption" :value="selectedMessage?.caption || ''">
                <input type="hidden" name="photo_file_id" :value="selectedMessage?.photo_file_id || ''">
                <input type="hidden" name="mode" :value="mode">
                <input type="hidden" name="stagger_targets" :value="mode === 'scheduled' && staggerTargets ? '1' : '0'">
                <template x-for="(slot, idx) in (mode === 'scheduled' ? validScheduledTimes : [])" :key="'sched-' + idx">
                    <input type="hidden" name="scheduled_for_wibs[]" :value="slot">
                </template>
                <template x-for="t in deduplicatedTargets" :key="'h-' + t.id">
                    <input type="hidden" name="saved_group_ids[]" :value="t.id">
                </template>

                <div class="studio-card-head bg-sky-50/70 border-sky-200">
                    <span class="studio-card-title">
                        <span class="w-6 h-6 rounded-full bg-teal-600 text-white text-xs grid place-items-center font-bold">4</span>
                        <i class="fa-solid fa-paper-plane text-teal-600" aria-hidden="true"></i>
                        <span>Ringkasan &amp; Konfirmasi</span>
                    </span>
                </div>

                <div class="studio-card-body">
                    <div class="text-sm text-slate-700 space-y-1.5 mb-4">
                        <div>Akun Pengirim: <strong x-text="activeAccount?.label"></strong></div>
                        <div>Pesan Promo: <strong class="font-mono" x-text="selectedMessage ? ('#' + selectedMessage.message_id) : 'Belum dipilih'"></strong></div>
                        <div>Jumlah Tujuan Final: <strong x-text="deduplicatedTargets.length + ' grup'"></strong></div>
                        <div x-show="mode === 'immediate'">Waktu: <strong>Kirim Sekarang</strong></div>
                        <div x-show="mode === 'scheduled'">
                            <div>
                                Waktu:
                                <strong x-text="validScheduledTimes.length === 1 ? formatWibLabel(sortedScheduledTimes[0]) : (validScheduledTimes.length + ' jadwal terjadwal (total ' + (deduplicatedTargets.length * validScheduledTimes.length) + ' pengiriman)')"></strong>
                                <span x-show="staggerTargets && deduplicatedTargets.length > 1" class="ml-1 text-xs text-teal-700 font-semibold">(disebar acak antar-grup)</span>
                            </div>
                            <div x-show="validScheduledTimes.length > 1" class="flex flex-wrap gap-1.5 mt-1.5">
                                <template x-for="(slot, idx) in sortedScheduledTimes" :key="'sum-' + idx">
                                    <span class="px-2.5 py-0.5 rounded-full bg-[#F8FAFD] border border-[#DCE4F0] text-slate-700 text-xs font-mono font-medium"
                                          x-text="formatWibLabel(slot)"></span>
                                </template>
                            </div>
                        </div>
                    </div>

                    <template x-if="safetyWarnings.length > 0">
                        <div class="mb-4 rounded-xl bg-amber-50 border border-amber-200 p-3.5 text-xs text-amber-900 space-y-1">
                            <div class="font-bold flex items-center gap-1.5">
                                <i class="fa-solid fa-shield-halved text-amber-600" aria-hidden="true"></i>
                                <span>Pengingat Batas Aman Anti-Spam (Opsional):</span>
                            </div>
                            <ul class="list-disc pl-5 space-y-0.5">
                                <template x-for="(w, i) in safetyWarnings" :key="'sw-' + i">
                                    <li x-text="w"></li>
                                </template>
                            </ul>
                        </div>
                    </template>

                    <button type="submit"
                            :disabled="!selectedMessage || !selectedMessage.can_be_forwarded || deduplicatedTargets.length === 0 || (mode === 'scheduled' && (validScheduledTimes.length === 0 || hasDuplicateSchedules || hasEmptySchedules))"
                            class="studio-btn-primary px-6 py-2.5">
                        <i class="fa-solid fa-paper-plane" aria-hidden="true"></i>
                        <span x-text="mode === 'scheduled' && validScheduledTimes.length > 1 ? ('Konfirmasi & Jadwalkan ' + validScheduledTimes.length + ' Pengiriman') : 'Konfirmasi & Jalankan Pengiriman'"></span>
                    </button>
                </div>
            </form>
        </div>
    @endif
@endsection
