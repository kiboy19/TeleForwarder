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
            'CHAT_NOT_FOUND' => 'Grup tidak ditemukan di akun Telegram ini (kemungkinan akun sudah keluar/dikeluarkan atau grup dihapus).',
            'SCHEDULE_TOO_MUCH' => 'Antrean pesan terjadwal pada grup ini penuh (batas 100 pesan Telegram).',
            'SCHEDULE_TIME_PASSED' => 'Waktu jadwal sudah terlewat sebelum sempat didaftarkan ke Telegram. Buat pengiriman ulang atau kirim sekarang.',
            'SCHEDULE_DATE_INVALID' => 'Waktu jadwal ditolak Telegram (tidak valid atau terlalu dekat).',
            'TDLIB_UNREACHABLE' => 'Koneksi terputus saat menghubungi Telegram. Sedang diperiksa ulang; cek grup sebelum mencoba ulang.',
            'INVITE_HASH_EXPIRED' => 'Link undangan grup sudah kedaluwarsa atau dicabut oleh admin.',
            'INVITE_HASH_INVALID', 'INVITE_HASH_EMPTY', 'CHAT_INVALID' => 'Link undangan grup tidak valid atau grup sudah tidak tersedia.',
            'USERNAME_NOT_OCCUPIED', 'USERNAME_INVALID' => 'Username grup tidak ditemukan di Telegram.',
            'NOT_A_GROUP' => 'Link mengarah ke channel broadcast, akun pribadi, atau bot (bukan grup Telegram).',
            'CHANNELS_TOO_MUCH' => 'Batas maksimal jumlah grup/channel pada akun Telegram ini sudah penuh.',
            'USERS_TOO_MUCH' => 'Jumlah anggota grup target sudah mencapai batas maksimal Telegram.',
            'JOIN_INTERRUPTED' => 'Proses join terhenti saat server restart. Silakan buat batch join baru untuk link ini.',
            default => "Proses gagal ({$errorCode}). Periksa rincian dan coba ulang jika diperlukan.",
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
