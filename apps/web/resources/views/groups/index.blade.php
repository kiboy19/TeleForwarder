@extends('layouts.app')

@section('title', 'Grup Tersimpan — Rajahemat')

@section('content')
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-6">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-slate-900">Grup Tersimpan</h1>
            <p class="text-sm text-slate-600 mt-1">Kelola grup tujuan, topik forum, tag, dan catatan aturan posting untuk akun <strong>{{ $account->label }}</strong>.</p>
        </div>

        <form method="GET" action="" x-data class="min-w-[220px]">
            <label class="text-xs font-semibold text-slate-500 block mb-1">
                <i class="fa-solid fa-repeat text-sky-600 mr-1" aria-hidden="true"></i> Ganti Akun
            </label>
            <select @change="window.location = $event.target.value" class="studio-input py-2">
                @foreach ($accounts as $acc)
                    <option value="{{ route('groups.index', $acc) }}" @selected($acc->id === $account->id)>
                        {{ $acc->label }} ({{ $acc->auth_status }})
                    </option>
                @endforeach
            </select>
        </form>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
        {{-- Kolom Kiri: Tambah dari Telegram + Tag --}}
        <div class="lg:col-span-4 space-y-6">
            <div class="studio-card"
                 x-data="{
                    loading: false,
                    loaded: false,
                    error: '',
                    query: '',
                    mediaFilter: 'all',
                    chats: [],
                    selectedChatIds: [],
                    topicChat: null,
                    topics: [],
                    selectedTopicId: '',
                    selectedTopicTitle: '',
                    get filteredChats() {
                        if (this.mediaFilter === 'supported') {
                            return this.chats.filter(c => c.can_send_photos === true);
                        }
                        if (this.mediaFilter === 'restricted') {
                            return this.chats.filter(c => c.can_send_photos === false);
                        }
                        return this.chats;
                    },
                    get supportedChatsCount() {
                        return this.chats.filter(c => c.can_send_photos === true).length;
                    },
                    get restrictedChatsCount() {
                        return this.chats.filter(c => c.can_send_photos === false).length;
                    },
                    get selectedChats() {
                        return this.chats.filter(c => this.selectedChatIds.includes(Number(c.chat_id)));
                    },
                    get selectedRestrictedCount() {
                        return this.selectedChats.filter(c => c.can_send_photos === false).length;
                    },
                    get allFilteredSelected() {
                        const list = this.filteredChats;
                        return list.length > 0 && list.every(c => this.selectedChatIds.includes(Number(c.chat_id)));
                    },
                    get bulkPayloadJson() {
                        return JSON.stringify(this.selectedChats.map(c => ({
                            chat_id: Number(c.chat_id),
                            chat_title: c.title,
                            chat_link: c.chat_link || '',
                            is_forum: !!c.is_forum,
                            can_send_photos: typeof c.can_send_photos === 'boolean' ? c.can_send_photos : null,
                        })));
                    },
                    async fetchChats() {
                        this.loading = true;
                        this.error = '';
                        this.mediaFilter = 'all';
                        this.selectedChatIds = [];
                        this.topicChat = null;
                        this.topics = [];
                        this.selectedTopicId = '';
                        this.selectedTopicTitle = '';
                        try {
                            const url = '{{ route('groups.telegram-chats', $account) }}?query=' + encodeURIComponent(this.query);
                            const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
                            const data = await res.json();
                            if (!res.ok) throw new Error(data.error || 'Gagal memuat grup Telegram');
                            this.chats = data.chats || [];
                            this.loaded = true;
                        } catch (e) {
                            this.error = e.message;
                        } finally {
                            this.loading = false;
                        }
                    },
                    toggleChat(chat) {
                        this.topicChat = null;
                        const id = Number(chat.chat_id);
                        const idx = this.selectedChatIds.indexOf(id);
                        if (idx >= 0) this.selectedChatIds.splice(idx, 1);
                        else this.selectedChatIds.push(id);
                    },
                    toggleSelectAllFiltered() {
                        this.topicChat = null;
                        const ids = this.filteredChats.map(c => Number(c.chat_id));
                        if (this.allFilteredSelected) {
                            this.selectedChatIds = this.selectedChatIds.filter(id => !ids.includes(id));
                        } else {
                            this.selectedChatIds = Array.from(new Set([...this.selectedChatIds, ...ids]));
                        }
                    },
                    selectPhotoSupported() {
                        this.topicChat = null;
                        this.selectedChatIds = this.chats
                            .filter(c => c.can_send_photos === true)
                            .map(c => Number(c.chat_id));
                    },
                    clearSelection() {
                        this.selectedChatIds = [];
                    },
                    async openTopicPicker(chat) {
                        this.topicChat = chat;
                        this.error = '';
                        this.topics = [];
                        this.selectedTopicId = '';
                        this.selectedTopicTitle = '';
                        const targetChatId = chat.chat_id;
                        try {
                            const url = '{{ url('/accounts/'.$account->id.'/groups/telegram-chats') }}/' + targetChatId + '/topics';
                            const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
                            const data = await res.json();
                            if (this.topicChat?.chat_id !== targetChatId) return;
                            if (!res.ok) throw new Error(data.error || 'Gagal memuat topik forum');
                            this.topics = data.topics || [];
                        } catch (e) {
                            if (this.topicChat?.chat_id === targetChatId) {
                                this.error = e.message;
                            }
                        }
                    },
                    closeTopicPicker() {
                        this.topicChat = null;
                        this.topics = [];
                        this.selectedTopicId = '';
                        this.selectedTopicTitle = '';
                    }
                 }">
                <div class="studio-card-head">
                    <h2 class="studio-card-title">
                        <i class="fa-brands fa-telegram text-[#229ED9]" aria-hidden="true"></i>
                        <span>Tambah dari Telegram</span>
                    </h2>
                    <span x-show="selectedChatIds.length > 0 && !topicChat" x-cloak
                          class="px-2.5 py-0.5 rounded-full bg-teal-100 text-teal-800 text-[11px] font-semibold"
                          x-text="selectedChatIds.length + ' dipilih'"></span>
                </div>
                <div class="studio-card-body">
                    @if ($account->auth_status !== 'ready')
                        <p class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-xl p-3 flex items-start gap-2">
                            <i class="fa-solid fa-triangle-exclamation text-amber-600 mt-0.5 shrink-0" aria-hidden="true"></i>
                            <span>Akun ini berstatus <strong>{{ $account->auth_status }}</strong>. Hubungkan akun terlebih dahulu untuk menyinkronkan grup Telegram.</span>
                        </p>
                    @else
                        <div class="flex gap-2 mb-3">
                            <input type="text" x-model="query" @keydown.enter.prevent="fetchChats()" placeholder="Cari nama grup LPM..."
                                   class="studio-input py-1.5 text-xs">
                            <button type="button" @click="fetchChats()" :disabled="loading"
                                    class="studio-btn-primary text-xs py-1.5 px-3.5 shrink-0">
                                <i class="fa-solid fa-download" aria-hidden="true"></i>
                                <span x-text="loading ? 'Memuat...' : 'Muat Grup'"></span>
                            </button>
                        </div>
                        <template x-if="error">
                            <div class="mb-3 text-xs text-rose-700 bg-rose-50 border border-rose-200 rounded-xl p-2.5" x-text="error"></div>
                        </template>

                        <div x-show="chats.length > 0" x-cloak class="space-y-2 mb-3">
                            <div class="flex flex-wrap items-center gap-1.5 text-[11px]">
                                <button type="button" @click="mediaFilter = 'all'"
                                        :class="mediaFilter === 'all' ? 'bg-sky-600 text-white border-sky-600' : 'bg-white text-slate-600 border-[#C3D0E2]'"
                                        class="px-2.5 py-0.5 rounded-full border font-semibold cursor-pointer transition">
                                    Semua (<span x-text="chats.length"></span>)
                                </button>
                                <button type="button" @click="mediaFilter = 'supported'"
                                        :class="mediaFilter === 'supported' ? 'bg-teal-600 text-white border-teal-600' : 'bg-white text-teal-800 border-teal-200'"
                                        class="px-2.5 py-0.5 rounded-full border font-semibold cursor-pointer transition">
                                    <i class="fa-regular fa-image mr-0.5" aria-hidden="true"></i>
                                    Foto (<span x-text="supportedChatsCount"></span>)
                                </button>
                                <button type="button" @click="mediaFilter = 'restricted'"
                                        :class="mediaFilter === 'restricted' ? 'bg-rose-600 text-white border-rose-600' : 'bg-white text-rose-700 border-rose-200'"
                                        class="px-2.5 py-0.5 rounded-full border font-semibold cursor-pointer transition">
                                    <i class="fa-solid fa-ban mr-0.5" aria-hidden="true"></i>
                                    Dibatasi (<span x-text="restrictedChatsCount"></span>)
                                </button>
                            </div>

                            <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] bg-[#F8FAFD] border border-[#DCE4F0] rounded-xl px-2.5 py-1.5">
                                <label class="inline-flex items-center gap-1.5 font-semibold text-sky-700 cursor-pointer select-none">
                                    <input type="checkbox" :checked="allFilteredSelected" @change="toggleSelectAllFiltered()"
                                           class="rounded border-[#C3D0E2] text-sky-600 focus:ring-sky-500">
                                    <span>Pilih Semua (<span x-text="filteredChats.length"></span>)</span>
                                </label>
                                <div class="flex items-center gap-2">
                                    <button type="button" x-show="supportedChatsCount > 0" @click="selectPhotoSupported()"
                                            class="font-semibold text-teal-700 hover:text-teal-900 cursor-pointer">
                                        Pilih Support Foto
                                    </button>
                                    <button type="button" x-show="selectedChatIds.length > 0" @click="clearSelection()"
                                            class="font-medium text-slate-500 hover:text-rose-600 cursor-pointer">
                                        Bersihkan
                                    </button>
                                </div>
                            </div>

                            <div class="max-h-64 overflow-y-auto divide-y divide-[#DCE4F0] border border-[#DCE4F0] rounded-xl">
                                <template x-for="chat in filteredChats" :key="chat.chat_id">
                                    <div :class="selectedChatIds.includes(Number(chat.chat_id)) ? 'bg-sky-50/70' : 'hover:bg-[#F8FAFD]'"
                                         class="px-3 py-2 text-xs flex items-center justify-between gap-2 transition">
                                        <label class="flex items-center gap-2 min-w-0 flex-1 cursor-pointer">
                                            <input type="checkbox"
                                                   :checked="selectedChatIds.includes(Number(chat.chat_id))"
                                                   @change="toggleChat(chat)"
                                                   class="rounded border-[#C3D0E2] text-sky-600 focus:ring-sky-500 shrink-0">
                                            <span x-text="chat.title" class="font-medium text-slate-800 truncate"></span>
                                        </label>
                                        <div class="flex items-center gap-1 shrink-0">
                                            <span x-show="chat.can_send_photos === true"
                                                  title="Mendukung kirim foto"
                                                  class="px-1.5 py-0.5 rounded-full bg-teal-100 text-teal-800 text-[10px] font-semibold inline-flex items-center gap-1">
                                                <i class="fa-regular fa-image" aria-hidden="true"></i> Foto
                                            </span>
                                            <span x-show="chat.can_send_photos === false"
                                                  title="Pengiriman foto dibatasi di grup ini"
                                                  class="px-1.5 py-0.5 rounded-full bg-rose-100 text-rose-800 text-[10px] font-semibold inline-flex items-center gap-1">
                                                <i class="fa-solid fa-ban" aria-hidden="true"></i> No Foto
                                            </span>
                                            <button type="button" x-show="chat.is_forum" @click.stop="openTopicPicker(chat)"
                                                    title="Pilih topik spesifik di forum ini"
                                                    class="px-2 py-0.5 rounded-full bg-sky-100 hover:bg-sky-200 text-sky-800 text-[10px] font-semibold cursor-pointer transition">
                                                Topik
                                            </button>
                                        </div>
                                    </div>
                                </template>
                                <div x-show="filteredChats.length === 0" class="p-4 text-center text-xs text-slate-400">
                                    Tidak ada grup pada filter media ini.
                                </div>
                            </div>
                        </div>

                        <p x-show="loaded && !loading && !error && chats.length === 0" class="mb-3 text-xs text-slate-500">
                            Semua grup yang cocok sudah ditambahkan atau tidak ditemukan.
                        </p>

                        {{-- Mode Pilih Topik Spesifik untuk 1 Grup Forum --}}
                        <template x-if="topicChat">
                            <form method="POST" action="{{ route('groups.store', $account) }}" class="space-y-3 border-t border-[#DCE4F0] pt-3">
                                @csrf
                                <input type="hidden" name="chat_id" :value="topicChat.chat_id">
                                <input type="hidden" name="chat_title" :value="topicChat.title">
                                <input type="hidden" name="chat_link" :value="topicChat.chat_link || ''">
                                <input type="hidden" name="is_forum" value="1">
                                <input type="hidden" name="can_send_photos" :value="topicChat.can_send_photos === true ? 1 : (topicChat.can_send_photos === false ? 0 : '')">
                                <input type="hidden" name="topic_title" :value="selectedTopicTitle">

                                <div class="text-xs text-slate-700 bg-sky-50 border border-sky-200 rounded-xl px-3 py-2 flex items-center justify-between gap-2">
                                    <span class="truncate">Forum: <strong x-text="topicChat.title"></strong></span>
                                    <button type="button" @click="closeTopicPicker()" class="text-[11px] font-semibold text-sky-700 hover:underline shrink-0 cursor-pointer">
                                        Kembali
                                    </button>
                                </div>

                                <div>
                                    <label class="block text-xs font-semibold text-slate-600 mb-1">Pilih Topik Forum (Opsional)</label>
                                    <select name="topic_id" x-model="selectedTopicId"
                                            @change="const t = topics.find(x => String(x.topic_id) === String(selectedTopicId)); selectedTopicTitle = t ? t.title : ''"
                                            class="studio-input py-1.5 text-xs">
                                        <option value="">-- Tanpa topik khusus --</option>
                                        <template x-for="topic in topics" :key="topic.topic_id">
                                            <option :value="topic.topic_id" x-text="topic.title + (topic.is_closed ? ' (Tutup)' : '')"></option>
                                        </template>
                                    </select>
                                </div>

                                <div>
                                    <label class="block text-xs font-semibold text-slate-600 mb-1">Catatan Aturan Posting</label>
                                    <textarea name="posting_rules_note" rows="2" placeholder="Mis. Maks 1x/jam, hanya topik LPM"
                                              class="studio-input py-1.5 text-xs"></textarea>
                                </div>

                                <button type="submit" class="studio-btn-teal w-full text-xs">
                                    <i class="fa-solid fa-plus" aria-hidden="true"></i>
                                    <span>Simpan Topik Forum Ini</span>
                                </button>
                            </form>
                        </template>

                        {{-- Mode Simpan Banyak Grup Sekaligus --}}
                        <template x-if="!topicChat && selectedChatIds.length > 0">
                            <form method="POST" action="{{ route('groups.store-bulk', $account) }}" class="space-y-3 border-t border-[#DCE4F0] pt-3">
                                @csrf
                                <input type="hidden" name="groups_json" :value="bulkPayloadJson">

                                <div class="text-xs text-slate-700 bg-sky-50 border border-sky-200 rounded-xl px-3 py-2 space-y-1">
                                    <div class="font-semibold text-slate-900">
                                        <i class="fa-solid fa-layer-group text-sky-600 mr-1" aria-hidden="true"></i>
                                        <span x-text="selectedChatIds.length + ' grup terpilih untuk disimpan sekaligus'"></span>
                                    </div>
                                    <div x-show="selectedRestrictedCount > 0" class="text-[11px] text-amber-800">
                                        <i class="fa-solid fa-triangle-exclamation text-amber-600 mr-1" aria-hidden="true"></i>
                                        <span x-text="selectedRestrictedCount + ' grup di antaranya membatasi pengiriman foto.'"></span>
                                    </div>
                                </div>

                                @if ($tags->isNotEmpty())
                                    <div>
                                        <div class="text-xs font-semibold text-slate-600 mb-1.5">Pasang Tag ke Semua Grup Terpilih (Opsional)</div>
                                        <div class="flex flex-wrap gap-1.5">
                                            @foreach ($tags as $tag)
                                                <label class="inline-flex items-center gap-1.5 text-[11px] bg-[#F8FAFD] border border-[#DCE4F0] hover:border-sky-300 rounded-full px-2.5 py-0.5 cursor-pointer">
                                                    <input type="checkbox" name="tag_ids[]" value="{{ $tag->id }}"
                                                           class="rounded border-[#C3D0E2] text-sky-600 focus:ring-sky-500">
                                                    <span>#{{ $tag->name }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                    </div>
                                @endif

                                <div>
                                    <label class="block text-xs font-semibold text-slate-600 mb-1">Catatan Aturan Posting (Opsional, untuk semua terpilih)</label>
                                    <textarea name="posting_rules_note" rows="2" placeholder="Mis. Maks 1x/jam, grup LPM aktif"
                                              class="studio-input py-1.5 text-xs"></textarea>
                                </div>

                                <button type="submit" class="studio-btn-teal w-full text-xs">
                                    <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>
                                    <span x-text="'Simpan ' + selectedChatIds.length + ' Grup Terpilih'"></span>
                                </button>
                            </form>
                        </template>
                    @endif
                </div>
            </div>

            {{-- Manajemen Tag Per Akun --}}
            <div class="studio-card">
                <div class="studio-card-head">
                    <h2 class="studio-card-title">
                        <i class="fa-solid fa-tags text-teal-600" aria-hidden="true"></i>
                        <span>Tag Akun Ini</span>
                    </h2>
                </div>
                <div class="studio-card-body">
                    <form method="POST" action="{{ route('tags.store', $account) }}" class="flex gap-2 mb-3">
                        @csrf
                        <input type="text" name="name" required placeholder="Nama tag baru (mis. LPM Pagi)"
                               class="studio-input py-1.5 text-xs">
                        <button type="submit" class="studio-btn-teal text-xs py-1.5 px-3.5 shrink-0">
                            <i class="fa-solid fa-plus" aria-hidden="true"></i> Tambah
                        </button>
                    </form>

                    <div class="flex flex-wrap gap-2">
                        @forelse ($tags as $tag)
                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-sky-50 border border-sky-200 text-sky-900 text-xs font-medium">
                                <a href="{{ route('groups.index', [$account, 'tag' => $tag->id]) }}" class="hover:underline">
                                    #{{ $tag->name }}
                                </a>
                                <form method="POST" action="{{ route('tags.destroy', [$account, $tag]) }}" class="inline">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="text-sky-400 hover:text-rose-600 cursor-pointer" title="Hapus tag">&times;</button>
                                </form>
                            </span>
                        @empty
                            <p class="text-xs text-slate-400">Belum ada tag untuk akun ini.</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>

        {{-- Kolom Kanan: Daftar Grup Tersimpan --}}
        <div class="lg:col-span-8 space-y-4"
             x-data="{
                allLinks: @js($copyableLinks),
                copiedAll: false,
                copiedGroupId: null,
                async copyText(text) {
                    if (!text) return false;
                    try {
                        if (navigator.clipboard && window.isSecureContext) {
                            await navigator.clipboard.writeText(text);
                            return true;
                        }
                    } catch (e) {}
                    const ta = document.createElement('textarea');
                    ta.value = text;
                    ta.setAttribute('readonly', '');
                    ta.style.position = 'fixed';
                    ta.style.opacity = '0';
                    document.body.appendChild(ta);
                    ta.select();
                    let ok = false;
                    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
                    document.body.removeChild(ta);
                    return ok;
                },
                async copyAllLinks() {
                    if (this.allLinks.length === 0) return;
                    const ok = await this.copyText(this.allLinks.join('\n'));
                    if (ok) {
                        this.copiedAll = true;
                        setTimeout(() => { this.copiedAll = false; }, 2500);
                    }
                },
                async copyOne(groupId, link) {
                    const ok = await this.copyText(link);
                    if (ok) {
                        this.copiedGroupId = groupId;
                        setTimeout(() => {
                            if (this.copiedGroupId === groupId) this.copiedGroupId = null;
                        }, 2000);
                    }
                }
             }">
            <div class="studio-card">
                <div class="studio-card-head">
                    <span class="studio-card-title">
                        <i class="fa-solid fa-layer-group text-sky-600" aria-hidden="true"></i>
                        <span>Daftar Grup Tersimpan ({{ $groups->count() }})</span>
                    </span>
                    <div class="flex flex-wrap items-center gap-2 text-xs text-slate-600">
                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-teal-50 text-teal-800 font-semibold">
                            <i class="fa-regular fa-image" aria-hidden="true"></i> {{ $mediaSupportedCount }}
                        </span>
                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-rose-50 text-rose-700 font-semibold">
                            <i class="fa-solid fa-ban" aria-hidden="true"></i> {{ $mediaRestrictedCount }}
                        </span>
                        @if ($mediaUnknownCount > 0)
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 font-medium">
                                <i class="fa-regular fa-circle-question" aria-hidden="true"></i> {{ $mediaUnknownCount }}
                            </span>
                        @endif
                        <span class="text-slate-400">|</span>
                        <span>Link: <strong class="text-slate-900">{{ count($copyableLinks) }}</strong></span>
                        @if ($missingLinkCount > 0)
                            <span class="text-amber-700 font-medium">&middot; {{ $missingLinkCount }} tanpa link</span>
                        @endif
                    </div>
                </div>
                <div class="studio-card-body space-y-3">
                    <form method="GET" action="{{ route('groups.index', $account) }}" class="flex flex-wrap gap-2">
                        <input type="text" name="q" value="{{ $search }}" placeholder="Cari grup tersimpan, topik, atau catatan..."
                               class="studio-input flex-1 min-w-[180px] py-1.5 text-sm">
                        <select name="tag" class="studio-input w-auto py-1.5 text-sm">
                            <option value="">Semua Tag</option>
                            @foreach ($tags as $tag)
                                <option value="{{ $tag->id }}" @selected((string) $selectedTagId === (string) $tag->id)>#{{ $tag->name }}</option>
                            @endforeach
                        </select>
                        <select name="media" class="studio-input w-auto py-1.5 text-sm">
                            <option value="" @selected($selectedMedia === '')>Semua Status Media</option>
                            <option value="supported" @selected($selectedMedia === 'supported')>Support Foto ({{ $mediaSupportedCount }})</option>
                            <option value="restricted" @selected($selectedMedia === 'restricted')>Foto Dibatasi ({{ $mediaRestrictedCount }})</option>
                            <option value="unknown" @selected($selectedMedia === 'unknown')>Belum Dicek ({{ $mediaUnknownCount }})</option>
                        </select>
                        <button type="submit" class="studio-btn-outline px-4">
                            <i class="fa-solid fa-filter text-sky-600" aria-hidden="true"></i> Filter
                        </button>
                    </form>

                    <div class="pt-3 border-t border-[#DCE4F0] flex flex-wrap items-center justify-end gap-2 text-xs">
                        @if ($totalAccountGroups > 0 && $account->auth_status === 'ready')
                            <form method="POST" action="{{ route('groups.check-media', $account) }}">
                                @csrf
                                <button type="submit" class="studio-btn-outline text-teal-800 border-teal-200 bg-teal-50 hover:bg-teal-100">
                                    <i class="fa-regular fa-image" aria-hidden="true"></i>
                                    <span>Cek Support Foto</span>
                                </button>
                            </form>
                        @endif

                        @if ($missingLinkCount > 0 && $account->auth_status === 'ready')
                            <form method="POST" action="{{ route('groups.sync-links', $account) }}">
                                @csrf
                                <button type="submit" class="studio-btn-outline text-sky-700 border-sky-200 bg-sky-50 hover:bg-sky-100">
                                    <i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i>
                                    <span>Sinkronkan Link Telegram</span>
                                </button>
                            </form>
                        @endif

                        <button type="button"
                                @click="copyAllLinks()"
                                :disabled="allLinks.length === 0"
                                class="studio-btn-primary text-xs py-1.5 px-4">
                            <i class="fa-regular fa-copy" aria-hidden="true"></i>
                            <span x-show="!copiedAll">Salin Semua Link ({{ count($copyableLinks) }})</span>
                            <span x-show="copiedAll" x-cloak>{{ count($copyableLinks) }} Link Tersalin &#10003;</span>
                        </button>
                    </div>
                </div>
            </div>

            @forelse ($groups as $group)
                <div class="studio-card {{ $group->is_active ? '' : 'opacity-70' }}">
                    <div class="studio-card-head">
                        <div class="min-w-0">
                            <h3 class="font-bold text-slate-900 text-sm sm:text-base flex flex-wrap items-center gap-1.5">
                                <span>{{ $group->chat_title }}</span>
                                @if ($group->topic_title)
                                    <span class="px-2 py-0.5 rounded-full bg-sky-100 text-sky-800 text-xs font-medium">/ {{ $group->topic_title }}</span>
                                @endif
                                @if ($group->can_send_photos === true)
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-teal-100 text-teal-800 text-[11px] font-semibold">
                                        <i class="fa-regular fa-image" aria-hidden="true"></i> Support Foto
                                    </span>
                                @elseif ($group->can_send_photos === false)
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-rose-100 text-rose-800 text-[11px] font-semibold">
                                        <i class="fa-solid fa-ban" aria-hidden="true"></i> Foto Dibatasi
                                    </span>
                                @else
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 text-[11px] font-medium">
                                        <i class="fa-regular fa-circle-question" aria-hidden="true"></i> Belum Dicek
                                    </span>
                                @endif
                            </h3>
                            <p class="text-[11px] font-mono text-slate-500 mt-0.5">
                                Chat ID: {{ $group->chat_id }}
                                @if ($group->topic_id)
                                    &middot; Topik ID: {{ $group->topic_id }}
                                @endif
                                @if ($group->media_checked_at)
                                    &middot; Cek media: {{ $group->media_checked_at->setTimezone(config('rajahemat.display_timezone', 'Asia/Jakarta'))->format('d M H:i') }} WIB
                                @endif
                            </p>
                        </div>

                        <div class="flex items-center gap-2 shrink-0">
                            <form method="POST" action="{{ route('groups.toggle', [$account, $group]) }}">
                                @csrf
                                <button type="submit"
                                        class="inline-flex items-center gap-1 px-3 py-1 rounded-full text-xs font-semibold cursor-pointer {{ $group->is_active ? 'bg-teal-100 text-teal-800 hover:bg-teal-200' : 'bg-slate-200 text-slate-700 hover:bg-slate-300' }}">
                                    <i class="fa-solid {{ $group->is_active ? 'fa-circle-check' : 'fa-circle-minus' }}" aria-hidden="true"></i>
                                    {{ $group->is_active ? 'Aktif' : 'Nonaktif' }}
                                </button>
                            </form>

                            <form method="POST" action="{{ route('groups.destroy', [$account, $group]) }}"
                                  onsubmit="return confirm('Hapus grup ini dari daftar Grup Tersimpan? Riwayat pengiriman dan jadwal aktif tetap aman.')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="studio-btn-danger py-1 px-3">
                                    <i class="fa-regular fa-trash-can" aria-hidden="true"></i>
                                    <span>Hapus</span>
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="studio-card-body space-y-3">
                        @if ($group->chat_link)
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-mono text-xs text-teal-800 bg-teal-50 border border-teal-200 rounded-lg px-2.5 py-1 break-all">
                                    <i class="fa-solid fa-link text-teal-600 mr-1" aria-hidden="true"></i>{{ $group->chat_link }}
                                </span>
                                <button type="button"
                                        @click="copyOne({{ $group->id }}, @js($group->chat_link))"
                                        class="studio-btn-outline py-1 px-3">
                                    <i class="fa-regular fa-copy text-sky-600" aria-hidden="true"></i>
                                    <span x-show="copiedGroupId !== {{ $group->id }}">Salin Link</span>
                                    <span x-show="copiedGroupId === {{ $group->id }}" x-cloak class="text-teal-700">Tersalin &#10003;</span>
                                </button>
                            </div>
                        @else
                            <p class="text-[11px] text-slate-400">Link grup belum tersedia (klik <em>Sinkronkan Link Telegram</em> atau isi manual di bawah).</p>
                        @endif

                        <form method="POST" action="{{ route('groups.update', [$account, $group]) }}" class="pt-3 border-t border-[#DCE4F0] space-y-3">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="tags_submitted" value="1">

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                                <div>
                                    <label class="block text-xs font-semibold text-slate-600 mb-1">Link Grup Telegram (Opsional)</label>
                                    <input type="text" name="chat_link" value="{{ $group->chat_link }}"
                                           placeholder="https://t.me/namagrup atau https://t.me/+HashUndangan"
                                           class="studio-input py-1.5 text-xs font-mono">
                                </div>

                                <div>
                                    <label class="block text-xs font-semibold text-slate-600 mb-1">Catatan Aturan Posting</label>
                                    <input type="text" name="posting_rules_note" value="{{ $group->posting_rules_note }}"
                                           placeholder="Mis. Maks 1x/jam, hanya promo bergambar"
                                           class="studio-input py-1.5 text-xs">
                                </div>
                            </div>

                            @if ($tags->isNotEmpty())
                                <div>
                                    <div class="text-xs font-semibold text-slate-600 mb-1.5">Tag</div>
                                    <div class="flex flex-wrap gap-2">
                                        @php $attached = $group->tags->pluck('id')->all(); @endphp
                                        @foreach ($tags as $tag)
                                            <label class="inline-flex items-center gap-1.5 text-xs bg-[#F8FAFD] border border-[#DCE4F0] hover:border-sky-300 rounded-full px-3 py-1 cursor-pointer">
                                                <input type="checkbox" name="tag_ids[]" value="{{ $tag->id }}" @checked(in_array($tag->id, $attached, true))
                                                       class="rounded border-[#C3D0E2] text-sky-600 focus:ring-sky-500">
                                                <span>#{{ $tag->name }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                </div>
                            @endif

                            <div class="flex justify-end">
                                <button type="submit" class="studio-btn-outline">
                                    <i class="fa-solid fa-floppy-disk text-sky-600" aria-hidden="true"></i>
                                    <span>Simpan Perubahan</span>
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            @empty
                <div class="bg-white border border-dashed border-[#C3D0E2] rounded-2xl p-10 text-center text-sm text-slate-500">
                    <i class="fa-solid fa-layer-group text-2xl text-slate-300 mb-2" aria-hidden="true"></i>
                    <div>Belum ada grup tersimpan yang cocok dengan filter ini.</div>
                </div>
            @endforelse
        </div>
    </div>
@endsection
