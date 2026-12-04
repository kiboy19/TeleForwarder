<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Dashboard — Rajahemat Forward Promo')</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-[#F2F5FA] text-slate-900 flex flex-col" x-data="{ mobileNav: false }">
    {{-- Full-Width Top Navigation Bar (Telegram Studio) --}}
    <header class="sticky top-0 z-30 bg-[#0F172A] text-slate-100 shadow-md border-b border-slate-800/80">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex items-center justify-between h-16 gap-3">
                {{-- Brand --}}
                <a href="{{ route('accounts.index') }}" class="flex items-center gap-2.5 shrink-0 group">
                    <span class="w-9 h-9 rounded-full bg-gradient-to-br from-[#229ED9] to-teal-500 text-white grid place-items-center shadow-sm">
                        <i class="fa-brands fa-telegram text-lg" aria-hidden="true"></i>
                    </span>
                    <div class="leading-tight">
                        <div class="text-sm sm:text-base font-bold tracking-tight text-white">Rajahemat Studio</div>
                        <div class="text-[11px] text-slate-400 hidden sm:block">Forward Promo Telegram (WIB)</div>
                    </div>
                </a>

                {{-- Desktop Pill Navigation --}}
                <nav class="hidden lg:flex items-center gap-1 text-xs xl:text-[13px] font-medium" aria-label="Navigasi utama">
                    <a href="{{ route('accounts.index') }}"
                       class="inline-flex items-center gap-1.5 px-3 py-2 rounded-full transition {{ request()->routeIs('accounts.*') ? 'bg-[#229ED9] text-white font-semibold shadow-xs' : 'text-slate-300 hover:bg-white/10 hover:text-white' }}">
                        <i class="fa-solid fa-users-gear text-xs" aria-hidden="true"></i>
                        <span>Akun Telegram</span>
                    </a>
                    <a href="{{ route('groups.landing') }}"
                       class="inline-flex items-center gap-1.5 px-3 py-2 rounded-full transition {{ request()->routeIs('groups.*') ? 'bg-[#229ED9] text-white font-semibold shadow-xs' : 'text-slate-300 hover:bg-white/10 hover:text-white' }}">
                        <i class="fa-solid fa-layer-group text-xs" aria-hidden="true"></i>
                        <span>Grup Tersimpan</span>
                    </a>
                    <a href="{{ route('group-joins.index') }}"
                       class="inline-flex items-center gap-1.5 px-3 py-2 rounded-full transition {{ request()->routeIs('group-joins.*') ? 'bg-[#229ED9] text-white font-semibold shadow-xs' : 'text-slate-300 hover:bg-white/10 hover:text-white' }}">
                        <i class="fa-solid fa-user-plus text-xs" aria-hidden="true"></i>
                        <span>Join Grup</span>
                    </a>
                    <a href="{{ route('dispatches.create') }}"
                       class="inline-flex items-center gap-1.5 px-3 py-2 rounded-full transition {{ request()->routeIs('dispatches.create') ? 'bg-[#229ED9] text-white font-semibold shadow-xs' : 'text-slate-300 hover:bg-white/10 hover:text-white' }}">
                        <i class="fa-solid fa-paper-plane text-xs" aria-hidden="true"></i>
                        <span>Buat Pengiriman</span>
                    </a>
                    <a href="{{ route('campaigns.create') }}"
                       class="inline-flex items-center gap-1.5 px-3 py-2 rounded-full transition {{ request()->routeIs('campaigns.*') ? 'bg-teal-500 text-white font-semibold shadow-xs' : 'text-teal-300 hover:bg-teal-500/20 hover:text-white' }}">
                        <i class="fa-solid fa-wand-magic-sparkles text-xs" aria-hidden="true"></i>
                        <span>Kampanye Multi-Akun</span>
                    </a>
                    <a href="{{ route('schedules.index') }}"
                       class="inline-flex items-center gap-1.5 px-3 py-2 rounded-full transition {{ request()->routeIs('schedules.*') ? 'bg-[#229ED9] text-white font-semibold shadow-xs' : 'text-slate-300 hover:bg-white/10 hover:text-white' }}">
                        <i class="fa-solid fa-calendar-check text-xs" aria-hidden="true"></i>
                        <span>Jadwal</span>
                    </a>
                    <a href="{{ route('dispatches.index') }}"
                       class="inline-flex items-center gap-1.5 px-3 py-2 rounded-full transition {{ request()->routeIs('dispatches.index', 'dispatches.show') ? 'bg-[#229ED9] text-white font-semibold shadow-xs' : 'text-slate-300 hover:bg-white/10 hover:text-white' }}">
                        <i class="fa-solid fa-clock-rotate-left text-xs" aria-hidden="true"></i>
                        <span>Riwayat</span>
                    </a>
                </nav>

                {{-- Right Controls --}}
                <div class="flex items-center gap-2 shrink-0">
                    <span class="hidden xl:inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-slate-800/90 border border-slate-700 text-[11px] font-mono text-slate-300">
                        <i class="fa-regular fa-clock text-[#229ED9]" aria-hidden="true"></i>
                        {{ now()->setTimezone(config('rajahemat.display_timezone', 'Asia/Jakarta'))->format('H:i') }} WIB
                    </span>

                    <div class="hidden lg:flex items-center gap-2 pl-2 border-l border-slate-800">
                        <span class="text-xs text-slate-400 max-w-[140px] truncate" title="{{ auth()->user()?->email }}">
                            {{ auth()->user()?->email }}
                        </span>
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit"
                                    class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-slate-800 hover:bg-slate-700 border border-slate-700 text-slate-200 text-xs font-medium transition cursor-pointer">
                                <i class="fa-solid fa-arrow-right-from-bracket" aria-hidden="true"></i>
                                <span>Keluar</span>
                            </button>
                        </form>
                    </div>

                    <button type="button" @click="mobileNav = !mobileNav"
                            aria-label="Buka menu navigasi"
                            class="lg:hidden inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-slate-800 hover:bg-slate-700 border border-slate-700 text-slate-200 text-xs font-medium">
                        <i class="fa-solid" :class="mobileNav ? 'fa-xmark' : 'fa-bars'" aria-hidden="true"></i>
                        <span>Menu</span>
                    </button>
                </div>
            </div>
        </div>

        {{-- Mobile / Tablet Navigation Drawer --}}
        <div x-show="mobileNav" x-cloak class="lg:hidden border-t border-slate-800 bg-[#0B1221] px-4 py-3 space-y-1 text-sm">
            <a href="{{ route('accounts.index') }}"
               class="flex items-center gap-2.5 px-3.5 py-2 rounded-xl {{ request()->routeIs('accounts.*') ? 'bg-[#229ED9] text-white font-semibold' : 'text-slate-300 hover:bg-slate-800' }}">
                <i class="fa-solid fa-users-gear w-4 text-center" aria-hidden="true"></i> Akun Telegram
            </a>
            <a href="{{ route('groups.landing') }}"
               class="flex items-center gap-2.5 px-3.5 py-2 rounded-xl {{ request()->routeIs('groups.*') ? 'bg-[#229ED9] text-white font-semibold' : 'text-slate-300 hover:bg-slate-800' }}">
                <i class="fa-solid fa-layer-group w-4 text-center" aria-hidden="true"></i> Grup Tersimpan
            </a>
            <a href="{{ route('group-joins.index') }}"
               class="flex items-center gap-2.5 px-3.5 py-2 rounded-xl {{ request()->routeIs('group-joins.*') ? 'bg-[#229ED9] text-white font-semibold' : 'text-slate-300 hover:bg-slate-800' }}">
                <i class="fa-solid fa-user-plus w-4 text-center" aria-hidden="true"></i> Join Grup
            </a>
            <a href="{{ route('dispatches.create') }}"
               class="flex items-center gap-2.5 px-3.5 py-2 rounded-xl {{ request()->routeIs('dispatches.create') ? 'bg-[#229ED9] text-white font-semibold' : 'text-slate-300 hover:bg-slate-800' }}">
                <i class="fa-solid fa-paper-plane w-4 text-center" aria-hidden="true"></i> Buat Pengiriman
            </a>
            <a href="{{ route('campaigns.create') }}"
               class="flex items-center gap-2.5 px-3.5 py-2 rounded-xl {{ request()->routeIs('campaigns.*') ? 'bg-teal-600 text-white font-semibold' : 'text-teal-300 hover:bg-slate-800' }}">
                <i class="fa-solid fa-wand-magic-sparkles w-4 text-center" aria-hidden="true"></i> Kampanye Multi-Akun
            </a>
            <a href="{{ route('schedules.index') }}"
               class="flex items-center gap-2.5 px-3.5 py-2 rounded-xl {{ request()->routeIs('schedules.*') ? 'bg-[#229ED9] text-white font-semibold' : 'text-slate-300 hover:bg-slate-800' }}">
                <i class="fa-solid fa-calendar-check w-4 text-center" aria-hidden="true"></i> Jadwal
            </a>
            <a href="{{ route('dispatches.index') }}"
               class="flex items-center gap-2.5 px-3.5 py-2 rounded-xl {{ request()->routeIs('dispatches.index', 'dispatches.show') ? 'bg-[#229ED9] text-white font-semibold' : 'text-slate-300 hover:bg-slate-800' }}">
                <i class="fa-solid fa-clock-rotate-left w-4 text-center" aria-hidden="true"></i> Riwayat
            </a>
            <div class="pt-3 mt-2 border-t border-slate-800 flex items-center justify-between gap-2 text-xs text-slate-400">
                <span class="truncate">{{ auth()->user()?->email }}</span>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-slate-800 hover:bg-slate-700 text-slate-200">
                        <i class="fa-solid fa-arrow-right-from-bracket" aria-hidden="true"></i> Keluar
                    </button>
                </form>
            </div>
        </div>
    </header>

    {{-- Full-Width Bento Main Workspace --}}
    <main class="flex-1 w-full max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6 sm:py-8">
        @if (session('status'))
            <div class="mb-5 rounded-2xl bg-teal-50 border border-teal-200 text-teal-900 px-4 py-3 text-sm flex items-start gap-2.5 shadow-xs">
                <i class="fa-solid fa-circle-check text-teal-600 mt-0.5 shrink-0" aria-hidden="true"></i>
                <div>{{ session('status') }}</div>
            </div>
        @endif

        @if ($errors->any())
            <div class="mb-5 rounded-2xl bg-rose-50 border border-rose-200 text-rose-900 px-4 py-3 text-sm flex items-start gap-2.5 shadow-xs">
                <i class="fa-solid fa-circle-exclamation text-rose-600 mt-0.5 shrink-0" aria-hidden="true"></i>
                <ul class="list-disc pl-4 space-y-1">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @yield('content')
    </main>
</body>
</html>
