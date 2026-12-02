@extends('layouts.app')

@section('title', 'Grup Tersimpan — Rajahemat')

@section('content')
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-6">
        <div>
            <h1 class="text-2xl font-bold text-slate-900">Grup Tersimpan</h1>
            <p class="text-sm text-slate-600 mt-1">Kelola grup tujuan, topik forum, tag, dan catatan aturan posting untuk akun <strong>{{ $account->label }}</strong>.</p>
        </div>

        <form method="GET" action="" x-data>
            <label class="text-xs text-slate-500 block mb-1">Ganti Akun</label>
            <select @change="window.location = $event.target.value"
                    class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                @foreach ($accounts as $acc)
                    <option value="{{ route('groups.index', $acc) }}" @selected($acc->id === $account->id)>
                        {{ $acc->label }} ({{ $acc->auth_status }})
                    </option>
                @endforeach
            </select>
        </form>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {{-- Kolom Kiri: Tambah dari Telegram + Tag --}}
        <div class="space-y-6">
            <div class="bg-white border border-slate-200 rounded-2xl p-5 shadow-sm"
                 x-data="{
                    loading: false,
                    loaded: false,
                    error: '',
                    query: '',
                    chats: [],
                    selectedChat: null,
                    topics: [],
                    selectedTopicId: '',
                    selectedTopicTitle: '',
                    async fetchChats() {
                        this.loading = true;
                        this.error = '';
                        this.selectedChat = null;
                        this.topics = [];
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
                    async pickChat(chat) {
                        this.selectedChat = chat;
                        this.error = '';
                        this.topics = [];
                        this.selectedTopicId = '';
                        this.selectedTopicTitle = '';
                        if (chat.is_forum) {
                            const targetChatId = chat.chat_id;
                            try {
                                const url = '{{ url('/accounts/'.$account->id.'/groups/telegram-chats') }}/' + targetChatId + '/topics';
                                const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
                                const data = await res.json();
                                if (this.selectedChat?.chat_id !== targetChatId) return;
                                if (!res.ok) throw new Error(data.error || 'Gagal memuat topik forum');
                                this.topics = data.topics || [];
                            } catch (e) {
                                if (this.selectedChat?.chat_id === targetChatId) {
                                    this.error = e.message;
                                }
                            }
                        }
                    }
                 }">
                <h2 class="text-sm font-semibold text-slate-800 mb-3">Tambah dari Telegram</h2>
                @if ($account->auth_status !== 'ready')
                    <p class="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg p-3">
                        Akun ini berstatus <strong>{{ $account->auth_status }}</strong>. Hubungkan akun terlebih dahulu untuk menyinkronkan grup Telegram.
                    </p>
                @else
                    <div class="flex gap-2 mb-3">
                        <input type="text" x-model="query" placeholder="Cari nama grup LPM..."
                               class="flex-1 rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
                        <button type="button" @click="fetchChats()" :disabled="loading"
                                class="px-3 py-1.5 rounded-lg bg-slate-900 text-white text-xs font-medium hover:bg-slate-800">
                            <span x-text="loading ? 'Memuat...' : 'Muat Grup'"></span>
                        </button>
                    </div>
                    <template x-if="error">
                        <div class="mb-3 text-xs text-rose-700 bg-rose-50 border border-rose-200 rounded p-2" x-text="error"></div>
                    </template>

                    <div class="max-h-48 overflow-y-auto divide-y divide-slate-100 border border-slate-100 rounded-lg mb-3" x-show="chats.length > 0">
                        <template x-for="chat in chats" :key="chat.chat_id">
                            <button type="button" @click="pickChat(chat)"
                                    class="w-full text-left px-3 py-2 text-xs hover:bg-emerald-50 flex items-center justify-between">
                                <span x-text="chat.title" class="font-medium text-slate-800 truncate"></span>
                                <span x-show="chat.is_forum" class="ml-2 px-1.5 py-0.5 rounded bg-indigo-100 text-indigo-800 text-[10px]">Forum</span>
                            </button>
                        </template>
                    </div>
                    <p x-show="loaded && !loading && !error && chats.length === 0" class="mb-3 text-xs text-slate-500">
                        Semua grup yang cocok sudah ditambahkan atau tidak ditemukan.
                    </p>

                    <template x-if="selectedChat">
                        <form method="POST" action="{{ route('groups.store', $account) }}" class="space-y-3 border-t border-slate-100 pt-3">
                            @csrf
                            <input type="hidden" name="chat_id" :value="selectedChat.chat_id">
                            <input type="hidden" name="chat_title" :value="selectedChat.title">
                            <input type="hidden" name="chat_link" :value="selectedChat.chat_link || ''">
                            <input type="hidden" name="is_forum" :value="selectedChat.is_forum ? 1 : 0">
                            <input type="hidden" name="topic_title" :value="selectedTopicTitle">

                            <div class="text-xs text-slate-700">
                                Terpilih: <strong x-text="selectedChat.title"></strong>
                            </div>

                            <template x-if="selectedChat.is_forum">
                                <div>
                                    <label class="block text-xs text-slate-600 mb-1">Pilih Topik Forum (Opsional)</label>
                                    <select name="topic_id" x-model="selectedTopicId"
                                            @change="const t = topics.find(x => String(x.topic_id) === String(selectedTopicId)); selectedTopicTitle = t ? t.title : ''"
                                            class="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs">
                                        <option value="">-- Tanpa topik khusus --</option>
                                        <template x-for="topic in topics" :key="topic.topic_id">
                                            <option :value="topic.topic_id" x-text="topic.title + (topic.is_closed ? ' (Tutup)' : '')"></option>
                                        </template>
                                    </select>
                                </div>
                            </template>

                            <div>
                                <label class="block text-xs text-slate-600 mb-1">Catatan Aturan Posting</label>
                                <textarea name="posting_rules_note" rows="2" placeholder="Mis. Maks 1x/jam, hanya topik LPM"
                                          class="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs"></textarea>
                            </div>

                            <button type="submit" class="w-full py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-medium">
                                Simpan Tujuan Ini
                            </button>
                        </form>
                    </template>
                @endif
            </div>

            {{-- Manajemen Tag Per Akun --}}
            <div class="bg-white border border-slate-200 rounded-2xl p-5 shadow-sm">
                <h2 class="text-sm font-semibold text-slate-800 mb-3">Tag Akun Ini</h2>
                <form method="POST" action="{{ route('tags.store', $account) }}" class="flex gap-2 mb-3">
                    @csrf
                    <input type="text" name="name" required placeholder="Nama tag baru (mis. LPM Pagi)"
                           class="flex-1 rounded-lg border border-slate-300 px-3 py-1.5 text-xs">
                    <button type="submit" class="px-3 py-1.5 rounded-lg bg-emerald-600 text-white text-xs hover:bg-emerald-700">
                        Tambah
                    </button>
                </form>

                <div class="flex flex-wrap gap-2">
                    @forelse ($tags as $tag)
                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-slate-100 text-slate-700 text-xs">
                            <a href="{{ route('groups.index', [$account, 'tag' => $tag->id]) }}" class="hover:underline">
                                #{{ $tag->name }}
                            </a>
                            <form method="POST" action="{{ route('tags.destroy', [$account, $tag]) }}" class="inline">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-slate-400 hover:text-rose-600" title="Hapus tag">&times;</button>
                            </form>
                        </span>
                    @empty
                        <p class="text-xs text-slate-400">Belum ada tag untuk akun ini.</p>
                    @endforelse
                </div>
            </div>
        </div>

        {{-- Kolom Kanan: Daftar Grup Tersimpan --}}
        <div class="lg:col-span-2 space-y-4"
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
            <div class="bg-white border border-slate-200 rounded-2xl p-4 shadow-sm space-y-3">
                <form method="GET" action="{{ route('groups.index', $account) }}" class="flex flex-wrap gap-2">
                    <input type="text" name="q" value="{{ $search }}" placeholder="Cari grup tersimpan, topik, atau catatan..."
                           class="flex-1 min-w-[200px] rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
                    <select name="tag" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
                        <option value="">Semua Tag</option>
                        @foreach ($tags as $tag)
                            <option value="{{ $tag->id }}" @selected((string) $selectedTagId === (string) $tag->id)>#{{ $tag->name }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="px-4 py-1.5 rounded-lg bg-slate-900 text-white text-sm">Filter</button>
                </form>

                <div class="pt-3 border-t border-slate-100 flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div class="text-slate-600">
                        Link tersedia: <strong>{{ count($copyableLinks) }}</strong>
                        @if ($missingLinkCount > 0)
                            <span class="text-amber-700">&middot; {{ $missingLinkCount }} grup belum punya link</span>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        @if ($missingLinkCount > 0 && $account->auth_status === 'ready')
                            <form method="POST" action="{{ route('groups.sync-links', $account) }}">
                                @csrf
                                <button type="submit" class="px-3 py-1.5 rounded-lg bg-indigo-50 text-indigo-700 hover:bg-indigo-100 font-medium">
                                    Sinkronkan Link Telegram
                                </button>
                            </form>
                        @endif

                        <button type="button"
                                @click="copyAllLinks()"
                                :disabled="allLinks.length === 0"
                                class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 disabled:opacity-40 text-white font-medium">
                            <span x-show="!copiedAll">Salin Semua Link ({{ count($copyableLinks) }})</span>
                            <span x-show="copiedAll" x-cloak>{{ count($copyableLinks) }} Link Tersalin &#10003;</span>
                        </button>
                    </div>
                </div>
            </div>

            @forelse ($groups as $group)
                <div class="bg-white border {{ $group->is_active ? 'border-slate-200' : 'border-slate-200 opacity-65' }} rounded-2xl p-5 shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h3 class="font-semibold text-slate-900">
                                {{ $group->chat_title }}
                                @if ($group->topic_title)
                                    <span class="text-indigo-700 text-sm font-normal">/ {{ $group->topic_title }}</span>
                                @endif
                            </h3>
                            <p class="text-xs text-slate-500 mt-0.5">
                                Chat ID: {{ $group->chat_id }}
                                @if ($group->topic_id)
                                    &middot; Topik ID: {{ $group->topic_id }}
                                @endif
                            </p>
                            @if ($group->chat_link)
                                <div class="mt-1.5 flex flex-wrap items-center gap-2">
                                    <span class="font-mono text-xs text-emerald-700 bg-emerald-50 border border-emerald-200 rounded px-2 py-0.5 break-all">
                                        {{ $group->chat_link }}
                                    </span>
                                    <button type="button"
                                            @click="copyOne({{ $group->id }}, @js($group->chat_link))"
                                            class="px-2.5 py-0.5 rounded bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-medium">
                                        <span x-show="copiedGroupId !== {{ $group->id }}">Salin Link</span>
                                        <span x-show="copiedGroupId === {{ $group->id }}" x-cloak class="text-emerald-700">Tersalin &#10003;</span>
                                    </button>
                                </div>
                            @else
                                <p class="text-[11px] text-slate-400 mt-1">Link grup belum tersedia (klik <em>Sinkronkan Link Telegram</em> atau isi manual di bawah).</p>
                            @endif
                        </div>

                        <div class="flex items-center gap-2">
                            <form method="POST" action="{{ route('groups.toggle', [$account, $group]) }}">
                                @csrf
                                <button type="submit"
                                        class="px-3 py-1 rounded-full text-xs font-medium {{ $group->is_active ? 'bg-emerald-100 text-emerald-800 hover:bg-emerald-200' : 'bg-slate-200 text-slate-700 hover:bg-slate-300' }}">
                                    {{ $group->is_active ? 'Aktif' : 'Nonaktif' }}
                                </button>
                            </form>

                            <form method="POST" action="{{ route('groups.destroy', [$account, $group]) }}"
                                  onsubmit="return confirm('Hapus grup ini dari daftar Grup Tersimpan? Riwayat pengiriman dan jadwal aktif tetap aman.')">
                                @csrf
                                @method('DELETE')
                                <button type="submit"
                                        class="px-3 py-1 rounded-full text-xs font-medium bg-rose-50 text-rose-700 hover:bg-rose-100">
                                    Hapus
                                </button>
                            </form>
                        </div>
                    </div>

                    <form method="POST" action="{{ route('groups.update', [$account, $group]) }}" class="mt-3 pt-3 border-t border-slate-100 space-y-3">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="tags_submitted" value="1">

                        <div>
                            <label class="block text-xs text-slate-500 mb-1">Link Grup Telegram (Opsional)</label>
                            <input type="text" name="chat_link" value="{{ $group->chat_link }}"
                                   placeholder="https://t.me/namagrup atau https://t.me/+HashUndangan"
                                   class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-mono">
                        </div>

                        <div>
                            <label class="block text-xs text-slate-500 mb-1">Catatan Aturan Posting</label>
                            <input type="text" name="posting_rules_note" value="{{ $group->posting_rules_note }}"
                                   placeholder="Mis. Maks 1x/jam, hanya promo bergambar"
                                   class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs">
                        </div>

                        @if ($tags->isNotEmpty())
                            <div>
                                <div class="text-xs text-slate-500 mb-1">Tag</div>
                                <div class="flex flex-wrap gap-2">
                                    @php $attached = $group->tags->pluck('id')->all(); @endphp
                                    @foreach ($tags as $tag)
                                        <label class="inline-flex items-center gap-1 text-xs bg-slate-50 border border-slate-200 rounded-full px-2.5 py-1 cursor-pointer">
                                            <input type="checkbox" name="tag_ids[]" value="{{ $tag->id }}" @checked(in_array($tag->id, $attached, true))>
                                            <span>#{{ $tag->name }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        <div class="flex justify-end">
                            <button type="submit" class="px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-white text-xs">
                                Simpan Perubahan
                            </button>
                        </div>
                    </form>
                </div>
            @empty
                <div class="bg-white border border-dashed border-slate-300 rounded-2xl p-8 text-center text-sm text-slate-500">
                    Belum ada grup tersimpan yang cocok dengan filter ini.
                </div>
            @endforelse
        </div>
    </div>
@endsection
