<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Dashboard — Rajahemat Forward Promo')</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-50 text-slate-900" x-data="{ mobileNav: false }">
    <div class="min-h-screen flex flex-col md:flex-row">
        {{-- Mobile top bar --}}
        <header class="md:hidden bg-slate-900 text-white px-4 py-3 flex items-center justify-between">
            <span class="font-semibold tracking-tight">Rajahemat Promo</span>
            <button type="button" @click="mobileNav = !mobileNav" class="px-3 py-1 rounded bg-slate-800 text-sm">
                Menu
            </button>
        </header>

        {{-- Sidebar --}}
        <aside :class="mobileNav ? 'block' : 'hidden md:flex'" class="w-full md:w-64 bg-slate-900 text-slate-100 flex-col shrink-0">
            <div class="px-6 py-5 border-b border-slate-800 hidden md:block">
                <div class="text-lg font-bold tracking-tight text-emerald-400">Rajahemat</div>
                <div class="text-xs text-slate-400 mt-0.5">Forward Promo Telegram (WIB)</div>
            </div>

            <nav class="flex-1 px-3 py-4 space-y-1 text-sm">
                <a href="{{ route('accounts.index') }}"
                   class="block px-3 py-2 rounded-lg {{ request()->routeIs('accounts.*') ? 'bg-emerald-600 text-white font-medium' : 'text-slate-300 hover:bg-slate-800' }}">
                    Akun Telegram
                </a>
                <a href="{{ route('groups.landing') }}"
                   class="block px-3 py-2 rounded-lg {{ request()->routeIs('groups.*') ? 'bg-emerald-600 text-white font-medium' : 'text-slate-300 hover:bg-slate-800' }}">
                    Grup Tersimpan
                </a>
                <a href="{{ route('group-joins.index') }}"
                   class="block px-3 py-2 rounded-lg {{ request()->routeIs('group-joins.*') ? 'bg-emerald-600 text-white font-medium' : 'text-slate-300 hover:bg-slate-800' }}">
                    Join Grup
                </a>
                <a href="{{ route('dispatches.create') }}"
                   class="block px-3 py-2 rounded-lg {{ request()->routeIs('dispatches.create') ? 'bg-emerald-600 text-white font-medium' : 'text-slate-300 hover:bg-slate-800' }}">
                    Buat Pengiriman
                </a>
                <a href="{{ route('campaigns.create') }}"
                   class="block px-3 py-2 rounded-lg {{ request()->routeIs('campaigns.*') ? 'bg-emerald-600 text-white font-medium' : 'text-slate-300 hover:bg-slate-800' }}">
                    Kampanye Multi-Akun
                </a>
                <a href="{{ route('schedules.index') }}"
                   class="block px-3 py-2 rounded-lg {{ request()->routeIs('schedules.*') ? 'bg-emerald-600 text-white font-medium' : 'text-slate-300 hover:bg-slate-800' }}">
                    Jadwal
                </a>
                <a href="{{ route('dispatches.index') }}"
                   class="block px-3 py-2 rounded-lg {{ request()->routeIs('dispatches.index', 'dispatches.show') ? 'bg-emerald-600 text-white font-medium' : 'text-slate-300 hover:bg-slate-800' }}">
                    Riwayat
                </a>
            </nav>

            <div class="p-4 border-t border-slate-800 text-xs text-slate-400">
                <div class="truncate mb-2">{{ auth()->user()?->email }}</div>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="w-full text-left px-3 py-1.5 rounded bg-slate-800 hover:bg-slate-700 text-slate-200">
                        Keluar
                    </button>
                </form>
            </div>
        </aside>

        {{-- Main content --}}
        <main class="flex-1 p-4 sm:p-6 lg:p-8 max-w-6xl w-full mx-auto">
            @if (session('status'))
                <div class="mb-4 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 px-4 py-3 text-sm">
                    {{ session('status') }}
                </div>
            @endif

            @if ($errors->any())
                <div class="mb-4 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 px-4 py-3 text-sm">
                    <ul class="list-disc pl-5 space-y-1">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @yield('content')
        </main>
    </div>
</body>
</html>
