<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Masuk — Rajahemat Forward Promo')</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-gradient-to-br from-sky-100 via-[#F2F5FA] to-teal-100 text-slate-900 flex items-center justify-center p-4">
    <div class="w-full max-w-md bg-white border border-[#DCE4F0] rounded-3xl shadow-xl overflow-hidden">
        <div class="bg-[#0F172A] px-7 py-6 text-white flex items-center gap-3.5">
            <span class="w-11 h-11 rounded-full bg-gradient-to-br from-[#229ED9] to-teal-500 grid place-items-center shadow-sm shrink-0">
                <i class="fa-brands fa-telegram text-2xl" aria-hidden="true"></i>
            </span>
            <div>
                <div class="text-lg font-bold tracking-tight">Rajahemat Studio</div>
                <div class="text-xs text-slate-300">Dashboard Privat Forward Promo Telegram</div>
            </div>
        </div>
        <div class="p-6 sm:p-8">
            @yield('content')
        </div>
    </div>
</body>
</html>
