@extends('layouts.app')

@section('title', 'Login Akun Telegram — Rajahemat')

@section('content')
    <div class="max-w-lg mx-auto bg-white border border-slate-200 rounded-2xl p-6 shadow-sm">
        <div class="mb-5">
            <a href="{{ route('accounts.index') }}" class="text-xs text-slate-500 hover:text-slate-700">&larr; Kembali ke Daftar Akun</a>
            <h1 class="text-xl font-bold text-slate-900 mt-2">Verifikasi Akun: {{ $account->label }}</h1>
            <p class="text-xs text-slate-500 mt-1">Status saat ini: <strong>{{ $account->auth_status }}</strong>. OTP dan kata sandi 2FA tidak pernah dicatat di log.</p>
        </div>

        @if ($account->auth_status === 'awaiting_code')
            <form method="POST" action="{{ route('accounts.auth.code', $account) }}" class="space-y-4">
                @csrf
                <div>
                    <label for="code" class="block text-sm font-medium text-slate-700 mb-1">Kode OTP Telegram</label>
                    <input id="code" name="code" type="text" inputmode="numeric" required autofocus placeholder="12345"
                           class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </div>
                <button type="submit" class="w-full py-2.5 rounded-lg bg-emerald-600 text-white font-medium text-sm hover:bg-emerald-700">
                    Verifikasi Kode OTP
                </button>
            </form>
        @elseif ($account->auth_status === 'awaiting_password')
            <form method="POST" action="{{ route('accounts.auth.password', $account) }}" class="space-y-4">
                @csrf
                <div>
                    <label for="password" class="block text-sm font-medium text-slate-700 mb-1">Kata Sandi Verifikasi 2 Langkah (2FA)</label>
                    <input id="password" name="password" type="password" required autofocus
                           class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </div>
                <button type="submit" class="w-full py-2.5 rounded-lg bg-emerald-600 text-white font-medium text-sm hover:bg-emerald-700">
                    Verifikasi Kata Sandi 2FA
                </button>
            </form>
        @else
            <form method="POST" action="{{ route('accounts.auth.phone', $account) }}" class="space-y-4">
                @csrf
                <div>
                    <label for="phone_number" class="block text-sm font-medium text-slate-700 mb-1">Nomor Telepon Telegram (Format Internasional)</label>
                    <input id="phone_number" name="phone_number" type="tel" required autofocus placeholder="+6281234567890"
                           class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </div>
                <button type="submit" class="w-full py-2.5 rounded-lg bg-emerald-600 text-white font-medium text-sm hover:bg-emerald-700">
                    Kirim Kode OTP
                </button>
            </form>
        @endif
    </div>
@endsection
