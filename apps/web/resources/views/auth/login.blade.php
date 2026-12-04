@extends('layouts.guest')

@section('title', 'Login Dashboard Privat — Rajahemat')

@section('content')
    <div class="mb-6">
        <h1 class="text-xl font-bold text-slate-900">Masuk ke Dashboard</h1>
        <p class="text-xs text-slate-500 mt-1">Akses khusus pemilik toko &middot; Zona waktu WIB</p>
    </div>

    @if ($errors->any())
        <div class="mb-4 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 px-3.5 py-2.5 text-xs flex items-center gap-2">
            <i class="fa-solid fa-circle-exclamation text-rose-600" aria-hidden="true"></i>
            <span>{{ $errors->first() }}</span>
        </div>
    @endif

    <form method="POST" action="{{ route('login.store') }}" class="space-y-4">
        @csrf
        <div>
            <label for="email" class="block text-xs font-semibold text-slate-700 mb-1.5">
                <i class="fa-regular fa-envelope text-sky-600 mr-1" aria-hidden="true"></i> Email
            </label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus
                   class="studio-input">
        </div>

        <div>
            <label for="password" class="block text-xs font-semibold text-slate-700 mb-1.5">
                <i class="fa-solid fa-lock text-sky-600 mr-1" aria-hidden="true"></i> Kata Sandi
            </label>
            <input id="password" name="password" type="password" required
                   class="studio-input">
        </div>

        <label class="flex items-center gap-2 text-xs text-slate-600 cursor-pointer select-none">
            <input type="checkbox" name="remember" value="1" class="rounded border-[#C3D0E2] text-sky-600 focus:ring-sky-500">
            <span>Tetap masuk di perangkat ini</span>
        </label>

        <button type="submit" class="studio-btn-primary w-full py-2.5">
            <i class="fa-solid fa-right-to-bracket" aria-hidden="true"></i>
            <span>Masuk Dashboard</span>
        </button>
    </form>
@endsection
