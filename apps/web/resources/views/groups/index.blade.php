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
                <div class="studio-card-head">
                    <h2 class="studio-card-title">
                        <i class="fa-brands fa-telegram text-[#229ED9]" aria-hidden="true"></i>
                        <span>Tambah dari Telegram</span>
                    </h2>
                </div>
                <div class="studio-card-body">
                    @if ($account->auth_status !== 'ready')
                        <p class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-xl p-3 flex items-start gap-2">
                            <i class="fa-solid fa-triangle-exclamation text-amber-600 mt-0.5 shrink-0" aria-hidden="true"></i>
                            <span>Akun ini berstatus <strong>{{ $account->auth_status }}</strong>. Hubungkan akun terlebih dahulu untuk menyinkronkan grup Telegram.</span>
                        </p>
                    @else
                        <div class="flex gap-2 mb-3">
                            <input type="text" x-model="query" placeholder="Cari nama grup LPM..."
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

                        <div class="max-h-52 overflow-y-auto divide-y divide-[#DCE4F0] border border-[#DCE4F0] rounded-xl mb-3" x-show="chats.length > 0">
                            <template x-for="chat in chats" :key="chat.chat_id">
                                <button type="button" @click="pickChat(chat)"
                                        class="w-full text-left px-3 py-2 text-xs hover:bg-sky-50 flex items-center justify-between transition cursor-pointer">
                                    <span x-text="chat.title" class="font-medium text-slate-800 truncate"></span>
                                    <span x-show="chat.is_forum" class="ml-2 px-2 py-0.5 rounded-full bg-sky-100 text-sky-800 text-[10px] font-semibold">Forum</span>
                                </button>
                            </template>
                        </div>
                        <p x-show="loaded && !loading && !error && chats.length === 0" class="mb-3 text-xs text-slate-500">
                            Semua grup yang cocok sudah ditambahkan atau tidak ditemukan.
                        </p>

                        <template x-if="selectedChat">
                            <form method="POST" action="{{ route('groups.store', $account) }}" class="space-y-3 border-t border-[#DCE4F0] pt-3">
                                @csrf
                                <input type="hidden" name="chat_id" :value="selectedChat.chat_id">
                                <input type="hidden" name="chat_title" :value="selectedChat.title">
                                <input type="hidden" name="chat_link" :value="selectedChat.chat_link || ''">
                                <input type="hidden" name="is_forum" :value="selectedChat.is_forum ? 1 : 0">
                                <input type="hidden" name="topic_title" :value="selectedTopicTitle">

                                <div class="text-xs text-slate-700 bg-sky-50 border border-sky-200 rounded-xl px-3 py-2">
                                    Terpilih: <strong x-text="selectedChat.title"></strong>
                                </div>

                                <template x-if="selectedChat.is_forum">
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
                                </template>

                                <div>
                                    <label class="block text-xs font-semibold text-slate-600 mb-1">Catatan Aturan Posting</label>
                                    <textarea name="posting_rules_note" rows="2" placeholder="Mis. Maks 1x/jam, hanya topik LPM"
                                              class="studio-input py-1.5 text-xs"></textarea>
                                </div>

                                <button type="submit" class="studio-btn-teal w-full text-xs">
                                    <i class="fa-solid fa-plus" aria-hidden="true"></i>
                                    <span>Simpan Tujuan Ini</span>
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
                    <div class="text-xs text-slate-600">
                        Link tersedia: <strong class="text-slate-900">{{ count($copyableLinks) }}</strong>
                        @if ($missingLinkCount > 0)
                            <span class="text-amber-700 font-medium">&middot; {{ $missingLinkCount }} grup belum punya link</span>
                        @endif
                    </div>
                </div>
                <div class="studio-card-body space-y-3">
                    <form method="GET" action="{{ route('groups.index', $account) }}" class="flex flex-wrap gap-2">
                        <input type="text" name="q" value="{{ $search }}" placeholder="Cari grup tersimpan, topik, atau catatan..."
                               class="studio-input flex-1 min-w-[200px] py-1.5 text-sm">
                        <select name="tag" class="studio-input w-auto py-1.5 text-sm">
                            <option value="">Semua Tag</option>
                            @foreach ($tags as $tag)
                                <option value="{{ $tag->id }}" @selected((string) $selectedTagId === (string) $tag->id)>#{{ $tag->name }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="studio-btn-outline px-4">
                            <i class="fa-solid fa-filter text-sky-600" aria-hidden="true"></i> Filter
                        </button>
                    </form>

                    <div class="pt-3 border-t border-[#DCE4F0] flex flex-wrap items-center justify-end gap-2 text-xs">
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
                            </h3>
                            <p class="text-[11px] font-mono text-slate-500 mt-0.5">
                                Chat ID: {{ $group->chat_id }}
                                @if ($group->topic_id)
                                    &middot; Topik ID: {{ $group->topic_id }}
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
