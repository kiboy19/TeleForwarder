@extends('layouts.guest')

@section('title', 'Login Dashboard Privat — Rajahemat')

@section('content')
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-white">Rajahemat Forward Promo</h1>
        <p class="text-sm text-slate-400 mt-1">Dashboard privat pemilik toko</p>
    </div>

    @if ($errors->any())
        <div class="mb-4 rounded-lg bg-rose-950/70 border border-rose-700 text-rose-200 px-3 py-2 text-sm">
            {{ $errors->first() }}
        </div>
    @endif

    <form method="POST" action="{{ route('login.store') }}" class="space-y-4">
        @csrf
        <div>
            <label for="email" class="block text-sm font-medium text-slate-300 mb-1">Email</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus
                   class="w-full rounded-lg bg-slate-800 border border-slate-700 px-3 py-2 text-white focus:outline-none focus:border-emerald-500">
        </div>

        <div>
            <label for="password" class="block text-sm font-medium text-slate-300 mb-1">Kata Sandi</label>
            <input id="password" name="password" type="password" required
                   class="w-full rounded-lg bg-slate-800 border border-slate-700 px-3 py-2 text-white focus:outline-none focus:border-emerald-500">
        </div>

        <label class="flex items-center gap-2 text-sm text-slate-300">
            <input type="checkbox" name="remember" value="1" class="rounded bg-slate-800 border-slate-700">
            <span>Tetap masuk di perangkat ini</span>
        </label>

        <button type="submit"
                class="w-full py-2.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 font-medium text-white transition">
            Masuk Dashboard
        </button>
    </form>
@endsection
