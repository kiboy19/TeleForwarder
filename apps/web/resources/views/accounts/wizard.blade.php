@extends('layouts.app')

@section('title', 'Login Akun Telegram — Rajahemat')

@section('content')
    <div class="max-w-lg mx-auto studio-card">
        <div class="studio-card-head">
            <a href="{{ route('accounts.index') }}" class="inline-flex items-center gap-1.5 text-xs font-semibold text-sky-700 hover:text-sky-800">
                <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
                <span>Kembali ke Daftar Akun</span>
            </a>
            <span class="px-2.5 py-0.5 rounded-full bg-sky-100 text-sky-800 text-[11px] font-semibold font-mono">
                {{ $account->auth_status }}
            </span>
        </div>

        <div class="studio-card-body">
            <div class="mb-5 flex items-start gap-3">
                <span class="w-10 h-10 rounded-full bg-sky-100 text-sky-700 grid place-items-center shrink-0">
                    <i class="fa-brands fa-telegram text-xl" aria-hidden="true"></i>
                </span>
                <div>
                    <h1 class="text-xl font-bold text-slate-900">Verifikasi Akun: {{ $account->label }}</h1>
                    <p class="text-xs text-slate-500 mt-1">Status saat ini: <strong>{{ $account->auth_status }}</strong>. OTP dan kata sandi 2FA tidak pernah dicatat di log.</p>
                </div>
            </div>

            @if ($account->auth_status === 'awaiting_code')
                <form method="POST" action="{{ route('accounts.auth.code', $account) }}" class="space-y-4">
                    @csrf
                    <div>
                        <label for="code" class="block text-xs font-semibold text-slate-700 mb-1.5">
                            <i class="fa-solid fa-key text-sky-600 mr-1" aria-hidden="true"></i> Kode OTP Telegram
                        </label>
                        <input id="code" name="code" type="text" inputmode="numeric" required autofocus placeholder="12345"
                               class="studio-input font-mono">
                    </div>
                    <button type="submit" class="studio-btn-primary w-full py-2.5">
                        <i class="fa-solid fa-check-double" aria-hidden="true"></i>
                        <span>Verifikasi Kode OTP</span>
                    </button>
                </form>
            @elseif ($account->auth_status === 'awaiting_password')
                <form method="POST" action="{{ route('accounts.auth.password', $account) }}" class="space-y-4">
                    @csrf
                    <div>
                        <label for="password" class="block text-xs font-semibold text-slate-700 mb-1.5">
                            <i class="fa-solid fa-shield-halved text-sky-600 mr-1" aria-hidden="true"></i> Kata Sandi Verifikasi 2 Langkah (2FA)
                        </label>
                        <input id="password" name="password" type="password" required autofocus
                               class="studio-input">
                    </div>
                    <button type="submit" class="studio-btn-primary w-full py-2.5">
                        <i class="fa-solid fa-lock-open" aria-hidden="true"></i>
                        <span>Verifikasi Kata Sandi 2FA</span>
                    </button>
                </form>
            @else
                <form method="POST" action="{{ route('accounts.auth.phone', $account) }}" class="space-y-4">
                    @csrf
                    <div>
                        <label for="phone_number" class="block text-xs font-semibold text-slate-700 mb-1.5">
                            <i class="fa-solid fa-mobile-screen text-sky-600 mr-1" aria-hidden="true"></i> Nomor Telepon Telegram (Format Internasional)
                        </label>
                        <input id="phone_number" name="phone_number" type="tel" required autofocus placeholder="+6281234567890"
                               class="studio-input font-mono">
                    </div>
                    <button type="submit" class="studio-btn-primary w-full py-2.5">
                        <i class="fa-solid fa-paper-plane" aria-hidden="true"></i>
                        <span>Kirim Kode OTP</span>
                    </button>
                </form>
            @endif
        </div>
    </div>
@endsection
