@extends('layouts.app')

@section('title', 'Kampanye Multi-Akun — Rajahemat')

@section('content')
    @php
        $accountsPayload = $accounts->map(fn ($a) => [
            'id' => $a->id,
            'label' => $a->label,
            'username' => $a->username,
            'store_bot_chat_id' => $a->store_bot_chat_id,
            'groups_count' => $a->savedGroups->count(),
        ])->values()->all();
    @endphp

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-6">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-slate-900">Kampanye Multi-Akun</h1>
            <p class="text-sm text-slate-600 mt-1">
                Lihat seluruh grup bersama lintas akun, bagi &amp; acak tujuan secara adil antar akun, dan susun jadwal otomatis di jam aktif manusia agar aman dari anti-spam Telegram.
            </p>
        </div>
        <a href="{{ route('dispatches.create') }}" class="studio-btn-outline text-xs">
            <i class="fa-solid fa-paper-plane text-sky-600" aria-hidden="true"></i>
            <span>Kirim Cepat 1 Akun</span>
        </a>
    </div>

    @if ($accounts->isEmpty())
        <div class="studio-card border-amber-200">
            <div class="studio-card-body text-sm text-amber-800 flex items-center gap-2.5">
                <i class="fa-solid fa-triangle-exclamation text-amber-600" aria-hidden="true"></i>
                <span>Belum ada akun Telegram berstatus <strong>Siap</strong> dengan Bot Toko terhubung. Siapkan akun terlebih dahulu di menu
                <a href="{{ route('accounts.index') }}" class="underline font-semibold">Akun Telegram</a>.</span>
            </div>
        </div>
    @elseif (count($sharedGroups) === 0)
        <div class="studio-card border-amber-200">
            <div class="studio-card-body text-sm text-amber-800 flex items-center gap-2.5">
                <i class="fa-solid fa-triangle-exclamation text-amber-600" aria-hidden="true"></i>
                <span>Belum ada grup aktif tersimpan pada akun-akun yang siap. Tambahkan grup terlebih dahulu di menu
                <a href="{{ route('groups.landing') }}" class="underline font-semibold">Grup Tersimpan</a>.</span>
            </div>
        </div>
    @else
        <div x-data="{
            accounts: @js($accountsPayload),
            sharedGroups: @js($sharedGroups),
            selectedAccountIds: @js(collect($accountsPayload)->pluck('id')->all()),
            referenceAccountId: @js($accountsPayload[0]['id'] ?? ''),
            loadingRefMessages: false,
            refMessagesError: '',
            refMessages: [],
            referenceMessage: null,
            matchingOthers: false,
            accountMessages: {},

            groupFilter: 'all',
            groupSearch: '',
            selectedGroupKeys: [],

            startDateWib: @js($todayWib),
            days: 1,
            activeStartWib: '09:00',
            activeEndWib: '21:00',
            intervalMinHours: 3,
            intervalMaxHours: 4,
            maxGroupsPerAcc: '',
            staggerMinSec: {{ $staggerDefaultMinSec }},
            staggerMaxSec: {{ $staggerDefaultMaxSec }},

            loadingPreview: false,
            previewError: '',
            preview: null,
            previewStale: false,
            submitting: false,

            csrf() {
                return document.querySelector('meta[name=csrf-token]')?.content || '';
            },
            get selectedAccounts() {
                return this.accounts.filter(a => this.selectedAccountIds.includes(a.id));
            },
            get availableGroups() {
                return this.sharedGroups
                    .map(g => {
                        const activeMembers = g.members.filter(m => this.selectedAccountIds.includes(m.account_id));
                        const hasRestricted = activeMembers.some(m => m.can_send_photos === false);
                        const allSupported = activeMembers.length > 0 && activeMembers.every(m => m.can_send_photos === true);
                        const hasSupported = activeMembers.some(m => m.can_send_photos === true);
                        const photoStatus = hasRestricted
                            ? 'restricted'
                            : (allSupported ? 'supported' : (hasSupported ? 'partial' : 'unknown'));
                        return { ...g, activeMembers, photoStatus };
                    })
                    .filter(g => g.activeMembers.length > 0);
            },
            get sharedOnlyCount() {
                return this.availableGroups.filter(g => g.activeMembers.length >= 2).length;
            },
            get photoSupportedCount() {
                return this.availableGroups.filter(g => g.photoStatus === 'supported').length;
            },
            get selectedRestrictedGroupsCount() {
                const selectedSet = new Set(this.effectiveSelectedGroupKeys);
                return this.availableGroups.filter(g => selectedSet.has(g.group_key) && g.photoStatus === 'restricted').length;
            },
            get filteredGroups() {
                const q = this.groupSearch.trim().toLowerCase();
                return this.availableGroups.filter(g => {
                    if (this.groupFilter === 'shared' && g.activeMembers.length < 2) return false;
                    if (this.groupFilter === 'photo_ok' && g.photoStatus !== 'supported') return false;
                    if (q !== '') {
                        const title = (g.chat_title + ' ' + (g.topic_title || '')).toLowerCase();
                        if (!title.includes(q)) return false;
                    }
                    return true;
                });
            },
            get allFilteredSelected() {
                const list = this.filteredGroups;
                return list.length > 0 && list.every(g => this.selectedGroupKeys.includes(g.group_key));
            },
            get effectiveSelectedGroupKeys() {
                const validKeys = new Set(this.availableGroups.map(g => g.group_key));
                return this.selectedGroupKeys.filter(k => validKeys.has(k));
            },
            get missingMessageAccountLabels() {
                if (!this.preview) return [];
                const usedAccIds = new Set();
                for (const s of (this.preview.sessions || [])) {
                    for (const d of (s.dispatches || [])) usedAccIds.add(d.telegram_account_id);
                }
                const missing = [];
                for (const accId of usedAccIds) {
                    const entry = this.accountMessages[accId];
                    if (!entry || !entry.selected || !entry.selected.can_be_forwarded) {
                        const acc = this.accounts.find(a => a.id === accId);
                        missing.push(acc ? acc.label : accId);
                    }
                }
                return missing;
            },
            get submitPlanJson() {
                if (!this.preview || this.missingMessageAccountLabels.length > 0) return '[]';
                const out = [];
                for (const s of (this.preview.sessions || [])) {
                    for (const d of (s.dispatches || [])) {
                        const msg = this.accountMessages[d.telegram_account_id]?.selected;
                        if (!msg) continue;
                        out.push({
                            telegram_account_id: d.telegram_account_id,
                            source_message_id: Number(msg.message_id),
                            source_message_date_utc: msg.date_utc ? Number(msg.date_utc) : null,
                            source_caption: msg.caption || '',
                            photo_file_id: msg.photo_file_id ? Number(msg.photo_file_id) : null,
                            targets: d.targets.map(t => ({
                                saved_group_id: Number(t.saved_group_id),
                                scheduled_for_utc: Number(t.scheduled_for_utc),
                            })),
                        });
                    }
                }
                return JSON.stringify(out);
            },
            markStale() {
                if (this.preview) this.previewStale = true;
            },
            toggleAccount(accId) {
                const idx = this.selectedAccountIds.indexOf(accId);
                if (idx >= 0) this.selectedAccountIds.splice(idx, 1);
                else this.selectedAccountIds.push(accId);

                if (!this.selectedAccountIds.includes(this.referenceAccountId) && this.selectedAccountIds.length > 0) {
                    this.referenceAccountId = this.selectedAccountIds[0];
                    this.loadReferenceMessages();
                } else if (idx < 0 && this.referenceMessage) {
                    this.matchOtherAccounts();
                }
                this.markStale();
            },
            toggleGroupKey(key) {
                const idx = this.selectedGroupKeys.indexOf(key);
                if (idx >= 0) this.selectedGroupKeys.splice(idx, 1);
                else this.selectedGroupKeys.push(key);
                this.markStale();
            },
            toggleSelectAllFiltered() {
                const keys = this.filteredGroups.map(g => g.group_key);
                if (this.allFilteredSelected) {
                    this.selectedGroupKeys = this.selectedGroupKeys.filter(k => !keys.includes(k));
                } else {
                    const set = new Set([...this.selectedGroupKeys, ...keys]);
                    this.selectedGroupKeys = Array.from(set);
                }
                this.markStale();
            },
            clearGroups() {
                this.selectedGroupKeys = [];
                this.markStale();
            },
            async loadReferenceMessages() {
                if (!this.referenceAccountId) return;
                this.loadingRefMessages = true;
                this.refMessagesError = '';
                this.refMessages = [];
                this.referenceMessage = null;
                this.accountMessages = {};
                try {
                    const url = '{{ url('/dispatches/accounts') }}/' + this.referenceAccountId + '/messages';
                    const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
                    const data = await res.json();
                    if (!res.ok) throw new Error(data.error || 'Gagal memuat pesan bot toko');
                    this.refMessages = data.messages || [];
                } catch (e) {
                    this.refMessagesError = e.message;
                } finally {
                    this.loadingRefMessages = false;
                }
            },
            async selectReferenceMessage(msg) {
                this.referenceMessage = msg;
                this.accountMessages[this.referenceAccountId] = {
                    match_type: 'reference',
                    selected: msg,
                    messages: this.refMessages,
                    error: null,
                };
                await this.matchOtherAccounts();
            },
            async matchOtherAccounts() {
                if (!this.referenceMessage) return;
                const otherIds = this.selectedAccountIds.filter(id => id !== this.referenceAccountId);
                if (otherIds.length === 0) return;

                this.matchingOthers = true;
                try {
                    const res = await fetch('{{ route('campaigns.match-messages') }}', {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': this.csrf(),
                        },
                        body: JSON.stringify({
                            account_ids: otherIds,
                            reference_caption: this.referenceMessage.caption || '',
                        }),
                    });
                    const data = await res.json();
                    if (!res.ok) throw new Error(data.message || 'Gagal mencocokkan pesan ke akun lain');
                    for (const row of (data.results || [])) {
                        this.accountMessages[row.account_id] = {
                            match_type: row.match_type,
                            selected: row.matched_message || null,
                            messages: row.messages || [],
                            error: row.error || null,
                        };
                    }
                } catch (e) {
                    this.refMessagesError = e.message;
                } finally {
                    this.matchingOthers = false;
                }
            },
            chooseAccountMessage(accId, messageId) {
                const entry = this.accountMessages[accId];
                if (!entry) return;
                const found = (entry.messages || []).find(m => Number(m.message_id) === Number(messageId)) || null;
                entry.selected = found;
                if (found && entry.match_type === 'unmatched') {
                    entry.match_type = 'manual';
                }
            },
            async generatePreview(reroll = false) {
                if (this.selectedAccountIds.length === 0 || this.effectiveSelectedGroupKeys.length === 0) return;
                this.loadingPreview = true;
                this.previewError = '';
                try {
                    const payload = {
                        account_ids: this.selectedAccountIds,
                        group_keys: this.effectiveSelectedGroupKeys,
                        start_date_wib: this.startDateWib,
                        days: Number(this.days),
                        active_start_wib: this.activeStartWib,
                        active_end_wib: this.activeEndWib,
                        interval_min_hours: Number(this.intervalMinHours),
                        interval_max_hours: Number(this.intervalMaxHours),
                        max_groups_per_account_per_session: this.maxGroupsPerAcc === '' ? null : Number(this.maxGroupsPerAcc),
                        stagger_min_sec: Number(this.staggerMinSec),
                        stagger_max_sec: Number(this.staggerMaxSec),
                    };
                    if (reroll) {
                        payload.seed = Math.floor(Math.random() * 2000000000) + 1;
                    }
                    const res = await fetch('{{ route('campaigns.preview') }}', {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': this.csrf(),
                        },
                        body: JSON.stringify(payload),
                    });
                    const data = await res.json();
                    if (!res.ok) {
                        const firstErr = data.errors ? Object.values(data.errors).flat()[0] : (data.message || 'Gagal membuat preview jadwal');
                        throw new Error(firstErr);
                    }
                    this.preview = data;
                    this.previewStale = false;
                } catch (e) {
                    this.previewError = e.message;
                } finally {
                    this.loadingPreview = false;
                }
            },
            init() {
                this.selectedGroupKeys = this.availableGroups.map(g => g.group_key);
                this.loadReferenceMessages();
            }
        }" class="space-y-6">

            {{-- Langkah 1: Pilih Akun Peserta & Cocokkan Pesan Promo --}}
            <div class="studio-card">
                <div class="studio-card-head">
                    <span class="studio-card-title">
                        <span class="w-6 h-6 rounded-full bg-sky-600 text-white text-xs grid place-items-center font-bold">1</span>
                        <i class="fa-solid fa-users-gear text-sky-600" aria-hidden="true"></i>
                        <span>Akun Peserta &amp; Pesan Promo Bot Toko</span>
                    </span>
                    <span class="px-2.5 py-0.5 rounded-full bg-sky-100 text-sky-800 text-xs font-semibold" x-text="selectedAccountIds.length + ' / ' + accounts.length + ' akun aktif dipilih'"></span>
                </div>

                <div class="studio-card-body space-y-4">
                    <div class="flex flex-wrap gap-2">
                        <template x-for="acc in accounts" :key="acc.id">
                            <label :class="selectedAccountIds.includes(acc.id) ? 'bg-sky-50 border-sky-400 text-sky-900' : 'bg-white border-[#DCE4F0] text-slate-600'"
                                   class="inline-flex items-center gap-2 px-3.5 py-2 rounded-full border text-xs font-semibold cursor-pointer select-none transition">
                                <input type="checkbox"
                                       :checked="selectedAccountIds.includes(acc.id)"
                                       @change="toggleAccount(acc.id)"
                                       class="rounded border-[#C3D0E2] text-sky-600 focus:ring-sky-500">
                                <i class="fa-brands fa-telegram text-[#229ED9]" aria-hidden="true"></i>
                                <span x-text="acc.label"></span>
                                <span class="text-[11px] opacity-75" x-text="'(' + acc.groups_count + ' grup)'"></span>
                            </label>
                        </template>
                    </div>

                    <div class="pt-3 border-t border-[#DCE4F0] space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex flex-wrap items-center gap-2 text-xs">
                                <span class="font-bold text-slate-700">Pesan Acuan dari Akun:</span>
                                <select x-model="referenceAccountId" @change="loadReferenceMessages()"
                                        class="studio-input w-auto py-1 text-xs">
                                    <template x-for="acc in selectedAccounts" :key="'ref-' + acc.id">
                                        <option :value="acc.id" x-text="acc.label"></option>
                                    </template>
                                </select>
                            </div>
                            <button type="button" @click="loadReferenceMessages()" :disabled="loadingRefMessages" class="studio-btn-outline">
                                <i class="fa-solid fa-arrows-rotate text-sky-600" :class="loadingRefMessages ? 'fa-spin' : ''" aria-hidden="true"></i>
                                <span x-text="loadingRefMessages ? 'Memuat...' : 'Muat Ulang Pesan'"></span>
                            </button>
                        </div>

                        <template x-if="refMessagesError">
                            <div class="rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs p-3" x-text="refMessagesError"></div>
                        </template>

                        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                            <div class="max-h-64 overflow-y-auto divide-y divide-[#DCE4F0] border border-[#DCE4F0] rounded-xl">
                                <template x-for="msg in refMessages" :key="msg.message_id">
                                    <button type="button" @click="selectReferenceMessage(msg)"
                                            :class="referenceMessage?.message_id === msg.message_id ? 'bg-sky-50 border-l-4 border-sky-600' : 'hover:bg-[#F8FAFD]'"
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
                                <div x-show="!loadingRefMessages && refMessages.length === 0" class="p-6 text-center text-xs text-slate-400">
                                    Belum ada pesan foto di chat bot toko akun acuan.
                                </div>
                            </div>

                            <div class="border border-[#DCE4F0] rounded-xl p-3.5 bg-[#F8FAFD] space-y-2.5">
                                <div class="flex items-center justify-between">
                                    <span class="text-xs font-bold text-slate-700">
                                        <i class="fa-solid fa-code-branch text-teal-600 mr-1" aria-hidden="true"></i> Pemetaan Pesan Per Akun
                                    </span>
                                    <span x-show="matchingOthers" class="text-[11px] text-sky-700 font-medium">Mencocokkan ke akun lain...</span>
                                </div>

                                <div x-show="!referenceMessage" class="text-xs text-slate-400 py-8 text-center">
                                    Pilih 1 pesan foto di kiri — sistem akan otomatis mencocokkan pesan yang sama pada bot toko akun lain (atau bisa diganti manual untuk variasi promo).
                                </div>

                                <div x-show="referenceMessage" class="space-y-2 max-h-56 overflow-y-auto">
                                    <template x-for="acc in selectedAccounts" :key="'map-' + acc.id">
                                        <div class="bg-white border border-[#DCE4F0] rounded-xl p-2.5 text-xs space-y-1.5">
                                            <div class="flex items-center justify-between gap-2">
                                                <strong class="text-slate-800" x-text="acc.label"></strong>
                                                <template x-if="acc.id === referenceAccountId">
                                                    <span class="px-2.5 py-0.5 rounded-full bg-teal-100 text-teal-800 text-[10px] font-semibold font-mono"
                                                          x-text="'Acuan #' + (referenceMessage?.message_id || '')"></span>
                                                </template>
                                                <template x-if="acc.id !== referenceAccountId">
                                                    <span :class="{
                                                            'bg-teal-100 text-teal-800': accountMessages[acc.id]?.selected,
                                                            'bg-amber-100 text-amber-800': !accountMessages[acc.id]?.selected && !accountMessages[acc.id]?.error,
                                                            'bg-rose-100 text-rose-800': accountMessages[acc.id]?.error
                                                          }"
                                                          class="px-2.5 py-0.5 rounded-full text-[10px] font-semibold"
                                                          x-text="accountMessages[acc.id]?.error
                                                            ? 'Gagal Memuat'
                                                            : (accountMessages[acc.id]?.selected
                                                                ? ((accountMessages[acc.id]?.match_type === 'manual' ? 'Manual' : 'Cocok Otomatis') + ' #' + accountMessages[acc.id].selected.message_id)
                                                                : 'Pilih Manual')"></span>
                                                </template>
                                            </div>

                                            <template x-if="accountMessages[acc.id]?.error">
                                                <div class="text-[11px] text-rose-600" x-text="accountMessages[acc.id].error"></div>
                                            </template>

                                            <template x-if="acc.id !== referenceAccountId && (accountMessages[acc.id]?.messages || []).length > 0">
                                                <select @change="chooseAccountMessage(acc.id, $event.target.value)"
                                                        x-effect="$el.value = accountMessages[acc.id]?.selected?.message_id ? String(accountMessages[acc.id].selected.message_id) : ''"
                                                        class="studio-input py-1 text-[11px]">
                                                    <option value="">-- Pilih pesan promo untuk akun ini --</option>
                                                    <template x-for="m in (accountMessages[acc.id]?.messages || []).filter(x => x.can_be_forwarded)" :key="acc.id + '-' + m.message_id">
                                                        <option :value="String(m.message_id)"
                                                                x-text="'#' + m.message_id + ' — ' + ((m.caption || '(Foto tanpa caption)').slice(0, 65))"></option>
                                                    </template>
                                                </select>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Langkah 2 & 3 Side-by-Side Full-Width Bento --}}
            <div class="grid grid-cols-1 xl:grid-cols-12 gap-6 items-start">
                {{-- Langkah 2: Matriks Grup Bersama Lintas Akun --}}
                <div class="xl:col-span-7 studio-card">
                    <div class="studio-card-head">
                        <div>
                            <span class="studio-card-title">
                                <span class="w-6 h-6 rounded-full bg-sky-600 text-white text-xs grid place-items-center font-bold">2</span>
                                <i class="fa-solid fa-people-arrows text-sky-600" aria-hidden="true"></i>
                                <span>Daftar Grup Bersama Lintas Akun</span>
                            </span>
                        </div>
                        <span class="px-3 py-1 rounded-full bg-teal-100 text-teal-800 text-xs font-semibold"
                              x-text="effectiveSelectedGroupKeys.length + ' grup dipilih'"></span>
                    </div>

                    <div class="studio-card-body space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2.5">
                            <div class="flex flex-wrap items-center gap-2">
                                <button type="button" @click="groupFilter = 'all'"
                                        :class="groupFilter === 'all' ? 'bg-sky-600 text-white border-sky-600' : 'bg-white text-slate-700 border-[#C3D0E2]'"
                                        class="px-3 py-1 rounded-full border text-xs font-semibold cursor-pointer transition">
                                    Semua Grup (<span x-text="availableGroups.length"></span>)
                                </button>
                                <button type="button" @click="groupFilter = 'shared'"
                                        :class="groupFilter === 'shared' ? 'bg-teal-600 text-white border-teal-600' : 'bg-white text-slate-700 border-[#C3D0E2]'"
                                        class="px-3 py-1 rounded-full border text-xs font-semibold cursor-pointer transition">
                                    Grup Bersama ≥2 Akun (<span x-text="sharedOnlyCount"></span>)
                                </button>
                                <button type="button" @click="groupFilter = 'photo_ok'"
                                        :class="groupFilter === 'photo_ok' ? 'bg-teal-600 text-white border-teal-600' : 'bg-white text-teal-800 border-teal-200'"
                                        class="px-3 py-1 rounded-full border text-xs font-semibold cursor-pointer transition">
                                    <i class="fa-regular fa-image mr-0.5" aria-hidden="true"></i>
                                    Support Foto (<span x-text="photoSupportedCount"></span>)
                                </button>
                                <input type="text" x-model="groupSearch" placeholder="Cari nama grup / topik..."
                                       class="studio-input py-1 text-xs w-48">
                            </div>

                            <div class="flex items-center gap-3">
                                <label class="inline-flex items-center gap-1.5 text-xs font-semibold text-sky-700 cursor-pointer select-none">
                                    <input type="checkbox" :checked="allFilteredSelected" @change="toggleSelectAllFiltered()"
                                           class="rounded border-[#C3D0E2] text-sky-600 focus:ring-sky-500">
                                    <span>Pilih Semua (<span x-text="filteredGroups.length"></span>)</span>
                                </label>
                                <button type="button" x-show="effectiveSelectedGroupKeys.length > 0" @click="clearGroups()"
                                        class="text-xs font-medium text-slate-500 hover:text-rose-600 cursor-pointer">
                                    Bersihkan
                                </button>
                            </div>
                        </div>

                        <div x-show="selectedRestrictedGroupsCount > 0" x-cloak
                             class="rounded-xl bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-800 flex items-start gap-2">
                            <i class="fa-solid fa-triangle-exclamation text-amber-600 mt-0.5 shrink-0" aria-hidden="true"></i>
                            <span x-text="'Ada ' + selectedRestrictedGroupsCount + ' grup terpilih yang terdeteksi Foto Dibatasi pada salah satu akun. Pengiriman foto ke grup tersebut berpotensi ditolak Telegram.'"></span>
                        </div>

                        <div class="max-h-80 overflow-y-auto divide-y divide-[#DCE4F0] border border-[#DCE4F0] rounded-xl">
                            <template x-for="g in filteredGroups" :key="g.group_key">
                                <label class="flex flex-wrap items-center justify-between gap-2 px-3 py-2.5 text-xs hover:bg-[#F8FAFD] cursor-pointer transition">
                                    <div class="flex items-center gap-2 min-w-0">
                                        <input type="checkbox"
                                               :checked="selectedGroupKeys.includes(g.group_key)"
                                               @change="toggleGroupKey(g.group_key)"
                                               class="rounded border-[#C3D0E2] text-sky-600 focus:ring-sky-500 shrink-0">
                                        <span class="font-semibold text-slate-800 truncate"
                                              x-text="g.chat_title + (g.topic_title ? ' / ' + g.topic_title : '')"></span>
                                        <span x-show="g.photoStatus === 'supported'"
                                              class="px-1.5 py-0.5 rounded-full bg-teal-100 text-teal-800 text-[10px] font-semibold shrink-0">
                                            <i class="fa-regular fa-image" aria-hidden="true"></i> Foto
                                        </span>
                                        <span x-show="g.photoStatus === 'restricted'"
                                              class="px-1.5 py-0.5 rounded-full bg-rose-100 text-rose-800 text-[10px] font-semibold shrink-0">
                                            <i class="fa-solid fa-ban" aria-hidden="true"></i> Foto Dibatasi
                                        </span>
                                        <span x-show="g.photoStatus === 'unknown' || g.photoStatus === 'partial'"
                                              class="px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-500 text-[10px] font-medium shrink-0">
                                            Belum Dicek
                                        </span>
                                    </div>
                                    <div class="flex flex-wrap items-center gap-1">
                                        <template x-for="m in g.activeMembers" :key="g.group_key + '-' + m.account_id">
                                            <span class="px-2.5 py-0.5 rounded-full bg-sky-100 text-sky-800 text-[10px] font-semibold"
                                                  x-text="m.account_label"></span>
                                        </template>
                                    </div>
                                </label>
                            </template>
                            <div x-show="filteredGroups.length === 0" class="p-6 text-center text-xs text-slate-400">
                                Tidak ada grup yang cocok dengan filter saat ini.
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Langkah 3: Pengaturan Jadwal Jam Aktif Manusia --}}
                <div class="xl:col-span-5 studio-card">
                    <div class="studio-card-head">
                        <span class="studio-card-title">
                            <span class="w-6 h-6 rounded-full bg-sky-600 text-white text-xs grid place-items-center font-bold">3</span>
                            <i class="fa-solid fa-sliders text-teal-600" aria-hidden="true"></i>
                            <span>Jadwal Jam Aktif &amp; Distribusi Acak</span>
                        </span>
                    </div>

                    <div class="studio-card-body space-y-4">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                            <div>
                                <label class="block text-slate-600 font-semibold mb-1">Tanggal Mulai (WIB)</label>
                                <input type="date" x-model="startDateWib" @change="markStale()" class="studio-input py-1.5 font-mono">
                            </div>
                            <div>
                                <label class="block text-slate-600 font-semibold mb-1">Jumlah Hari (1–7)</label>
                                <input type="number" min="1" max="7" x-model.number="days" @change="markStale()" class="studio-input py-1.5 font-mono">
                            </div>
                            <div>
                                <label class="block text-slate-600 font-semibold mb-1">Jam Aktif Mulai (WIB)</label>
                                <input type="time" x-model="activeStartWib" @change="markStale()" class="studio-input py-1.5 font-mono">
                            </div>
                            <div>
                                <label class="block text-slate-600 font-semibold mb-1">Jam Aktif Selesai (WIB)</label>
                                <input type="time" x-model="activeEndWib" @change="markStale()" class="studio-input py-1.5 font-mono">
                            </div>
                            <div>
                                <label class="block text-slate-600 font-semibold mb-1">Interval Sesi Min (Jam)</label>
                                <input type="number" min="1" max="12" x-model.number="intervalMinHours" @change="markStale()" class="studio-input py-1.5 font-mono">
                            </div>
                            <div>
                                <label class="block text-slate-600 font-semibold mb-1">Interval Sesi Maks (Jam)</label>
                                <input type="number" min="1" max="12" x-model.number="intervalMaxHours" @change="markStale()" class="studio-input py-1.5 font-mono">
                            </div>
                            <div>
                                <label class="block text-slate-600 font-semibold mb-1">Sebar Antar-Grup (Detik)</label>
                                <div class="flex items-center gap-1.5">
                                    <input type="number" min="0" max="300" x-model.number="staggerMinSec" @change="markStale()" class="studio-input py-1.5 font-mono">
                                    <span class="text-slate-400">–</span>
                                    <input type="number" min="0" max="300" x-model.number="staggerMaxSec" @change="markStale()" class="studio-input py-1.5 font-mono">
                                </div>
                            </div>
                            <div>
                                <label class="block text-slate-600 font-semibold mb-1">Maks. Grup/Akun/Sesi (Opsional)</label>
                                <input type="number" min="1" max="100" x-model="maxGroupsPerAcc" @change="markStale()"
                                       placeholder="Kosong = bagi rata" class="studio-input py-1.5">
                            </div>
                        </div>

                        <div class="rounded-xl bg-[#F8FAFD] border border-[#DCE4F0] p-3 text-xs text-slate-600 flex items-start gap-2">
                            <i class="fa-solid fa-shield-halved text-teal-600 mt-0.5 shrink-0" aria-hidden="true"></i>
                            <span>Setiap grup hanya dikirim oleh maksimal 1 akun per sesi dan digilir acak pada sesi berikutnya.</span>
                        </div>

                        <button type="button"
                                @click="generatePreview(false)"
                                :disabled="loadingPreview || selectedAccountIds.length === 0 || effectiveSelectedGroupKeys.length === 0"
                                class="studio-btn-primary w-full py-2.5">
                            <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>
                            <span x-text="loadingPreview ? 'Menyusun Jadwal...' : 'Buat Preview Jadwal Acak'"></span>
                        </button>

                        <template x-if="previewError">
                            <div class="rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs p-3" x-text="previewError"></div>
                        </template>
                    </div>
                </div>
            </div>

            {{-- Langkah 4: Preview Rencana Jadwal & Konfirmasi --}}
            <div class="studio-card border-teal-200">
                <div class="studio-card-head bg-teal-50/60 border-teal-200">
                    <span class="studio-card-title">
                        <span class="w-6 h-6 rounded-full bg-teal-600 text-white text-xs grid place-items-center font-bold">4</span>
                        <i class="fa-solid fa-calendar-week text-teal-600" aria-hidden="true"></i>
                        <span>Preview Rencana Jadwal &amp; Konfirmasi</span>
                    </span>
                    <button type="button"
                            x-show="preview"
                            @click="generatePreview(true)"
                            :disabled="loadingPreview"
                            class="studio-btn-outline">
                        <i class="fa-solid fa-shuffle text-sky-600" aria-hidden="true"></i>
                        <span>Acak Ulang</span>
                    </button>
                </div>

                <div class="studio-card-body space-y-4">
                    <div x-show="!preview" class="text-xs text-slate-400 py-4 text-center">
                        Klik <strong>Buat Preview Jadwal Acak</strong> di Langkah 3 untuk melihat pembagian grup dan jam terbit tiap akun sebelum dijalankan.
                    </div>

                    <template x-if="preview">
                        <div class="space-y-4">
                            <div x-show="previewStale" class="rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-xs p-3 flex items-center gap-2">
                                <i class="fa-solid fa-triangle-exclamation text-amber-600" aria-hidden="true"></i>
                                <span>Pengaturan akun/grup/waktu berubah sejak preview terakhir. Klik <strong>Buat Preview Jadwal Acak</strong> untuk memperbarui rencana.</span>
                            </div>

                            <div class="grid grid-cols-1 md:grid-cols-3 gap-3 text-xs">
                                <div class="rounded-xl bg-[#F8FAFD] border border-[#DCE4F0] p-3.5">
                                    <div class="text-slate-500">Total Sesi &amp; Pengiriman</div>
                                    <div class="text-base font-bold text-slate-900 mt-0.5"
                                         x-text="preview.summary.total_sessions + ' sesi · ' + preview.summary.total_targets + ' target'"></div>
                                </div>
                                <div class="md:col-span-2 rounded-xl bg-[#F8FAFD] border border-[#DCE4F0] p-3.5">
                                    <div class="text-slate-500 mb-1.5">Pembagian Beban Per Akun</div>
                                    <div class="flex flex-wrap gap-2">
                                        <template x-for="pa in preview.summary.per_account" :key="'pa-' + pa.account_id">
                                            <span class="px-3 py-1 rounded-full bg-white border border-[#DCE4F0] text-slate-800 font-semibold"
                                                  x-text="pa.account_label + ': ' + pa.sessions_count + ' sesi / ' + pa.targets_count + ' grup'"></span>
                                        </template>
                                    </div>
                                </div>
                            </div>

                            <template x-if="(preview.warnings || []).length > 0">
                                <div class="rounded-xl bg-amber-50 border border-amber-200 p-3.5 text-xs text-amber-900 space-y-1">
                                    <div class="font-bold flex items-center gap-1.5">
                                        <i class="fa-solid fa-shield-halved text-amber-600" aria-hidden="true"></i>
                                        <span>Pengingat Batas Aman Anti-Spam:</span>
                                    </div>
                                    <ul class="list-disc pl-5 space-y-0.5">
                                        <template x-for="(w, i) in preview.warnings" :key="'cw-' + i">
                                            <li x-text="w"></li>
                                        </template>
                                    </ul>
                                </div>
                            </template>

                            <template x-if="missingMessageAccountLabels.length > 0">
                                <div class="rounded-xl bg-rose-50 border border-rose-200 p-3 text-xs text-rose-800 flex items-center gap-2">
                                    <i class="fa-solid fa-circle-exclamation text-rose-600" aria-hidden="true"></i>
                                    <span>
                                        Pesan promo belum dipilih/dicocokkan untuk akun:
                                        <strong x-text="missingMessageAccountLabels.join(', ')"></strong>.
                                        Silakan pilih pesan di Langkah 1 terlebih dahulu.
                                    </span>
                                </div>
                            </template>

                            <div class="max-h-96 overflow-y-auto grid grid-cols-1 md:grid-cols-2 gap-3 pr-1">
                                <template x-for="s in preview.sessions" :key="'sess-' + s.session_number">
                                    <div class="border border-[#DCE4F0] rounded-xl overflow-hidden bg-white">
                                        <div class="bg-[#F8FAFD] border-b border-[#DCE4F0] px-3.5 py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs">
                                            <div class="font-bold text-slate-900"
                                                 x-text="'Sesi #' + s.session_number + ' · ' + s.date_wib_label + ' (~' + s.base_wib_label + ' WIB)'"></div>
                                            <span class="px-2.5 py-0.5 rounded-full bg-teal-100 text-teal-800 font-semibold"
                                                  x-text="s.total_targets + ' grup'"></span>
                                        </div>

                                        <div class="p-3 space-y-2">
                                            <template x-for="d in s.dispatches" :key="s.session_number + '-' + d.telegram_account_id">
                                                <div class="bg-[#F8FAFD] border border-[#DCE4F0] rounded-xl p-2.5 text-xs space-y-1.5">
                                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                                        <span class="font-bold text-slate-800"
                                                              x-text="d.account_label + ' (' + d.targets.length + ' grup)'"></span>
                                                        <span class="font-mono text-[11px] text-sky-700 font-semibold"
                                                              x-text="d.start_wib_label + ' – ' + d.end_wib_label + ' WIB'"></span>
                                                    </div>
                                                    <div class="flex flex-wrap gap-1">
                                                        <template x-for="t in d.targets" :key="t.saved_group_id + '-' + t.scheduled_for_utc">
                                                            <span class="px-2 py-0.5 rounded-full bg-white border border-[#DCE4F0] text-[11px] text-slate-700"
                                                                  x-text="t.scheduled_for_wib_label + ' · ' + t.chat_title + (t.topic_title ? ' / ' + t.topic_title : '')"></span>
                                                        </template>
                                                    </div>
                                                </div>
                                            </template>
                                        </div>
                                    </div>
                                </template>
                            </div>

                            <form method="POST" action="{{ route('campaigns.store') }}"
                                  @submit="if (submitting) { $event.preventDefault(); return; } submitting = true;">
                                @csrf
                                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                                <input type="hidden" name="plan_json" :value="submitPlanJson">

                                <button type="submit"
                                        :disabled="submitting || previewStale || missingMessageAccountLabels.length > 0 || !preview"
                                        class="studio-btn-teal px-6 py-2.5">
                                    <i class="fa-solid fa-rocket" aria-hidden="true"></i>
                                    <span x-show="!submitting" x-text="'Konfirmasi & Jadwalkan Kampanye (' + preview.summary.total_targets + ' Target)'"></span>
                                    <span x-show="submitting" x-cloak>Menjadwalkan Kampanye...</span>
                                </button>
                            </form>
                        </div>
                    </template>
                </div>
            </div>
        </div>
    @endif
@endsection
