<?php

namespace App\Services;

use Carbon\CarbonInterface;

class TelegramErrorPolicy
{
    public function humanMessage(string $errorCode, ?CarbonInterface $cooldownUntil = null): string
    {
        $tz = (string) config('rajahemat.display_timezone', 'Asia/Jakarta');

        return match ($errorCode) {
            'FLOOD_WAIT' => $cooldownUntil
                ? 'Telegram membatasi sementara akun ini. Pengiriman dilanjutkan otomatis setelah '
                    .$cooldownUntil->toImmutable()->setTimezone($tz)->format('H:i').' WIB.'
                : 'Telegram membatasi sementara akun ini. Pengiriman ditunda sementara.',
            'PEER_FLOOD', 'USER_RESTRICTED' => 'Akun mendapat pembatasan spam dari Telegram. Periksa @SpamBot lalu pilih lanjutkan atau batalkan antrean tertunda.',
            'SESSION_REVOKED', 'AUTH_KEY_UNREGISTERED' => 'Sesi Telegram akun ini dicabut. Silakan login ulang di menu Akun lalu tentukan nasib antrean tertunda.',
            'PROTECTED_CONTENT', 'MESSAGE_NOT_FOUND' => 'Pesan promo sumber tidak ditemukan atau diproteksi dari penerusan.',
            'CHAT_WRITE_FORBIDDEN', 'USER_BANNED_IN_CHANNEL', 'CHANNEL_PRIVATE', 'TOPIC_CLOSED' => 'Akun tidak memiliki izin mengirim ke grup/topik ini (atau topik ditutup).',
            'SCHEDULE_TOO_MUCH' => 'Antrean pesan terjadwal pada grup ini penuh (batas 100 pesan Telegram).',
            'SCHEDULE_TIME_PASSED' => 'Waktu jadwal sudah terlewat sebelum sempat didaftarkan ke Telegram. Buat pengiriman ulang atau kirim sekarang.',
            'SCHEDULE_DATE_INVALID' => 'Waktu jadwal ditolak Telegram (tidak valid atau terlalu dekat).',
            'TDLIB_UNREACHABLE' => 'Koneksi terputus saat menghubungi Telegram. Sedang diperiksa ulang; cek grup sebelum mencoba ulang.',
            default => "Pengiriman gagal ({$errorCode}). Periksa rincian dan coba ulang jika diperlukan.",
        };
    }

    public function isSourceFatal(string $errorCode): bool
    {
        return in_array($errorCode, ['PROTECTED_CONTENT', 'MESSAGE_NOT_FOUND'], true);
    }

    public function isAccountPauseError(string $errorCode): bool
    {
        return in_array($errorCode, ['PEER_FLOOD', 'USER_RESTRICTED', 'SESSION_REVOKED', 'AUTH_KEY_UNREGISTERED'], true);
    }

    public function isSessionRevoked(string $errorCode): bool
    {
        return in_array($errorCode, ['SESSION_REVOKED', 'AUTH_KEY_UNREGISTERED'], true);
    }
}
