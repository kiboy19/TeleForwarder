<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class ScheduleTimeValidator
{
    public function parseWibToUtc(string $wibDateTime, ?CarbonImmutable $nowUtc = null): CarbonImmutable
    {
        $tz = (string) config('rajahemat.display_timezone', 'Asia/Jakarta');
        $raw = trim($wibDateTime);

        $parsed = null;
        foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i', 'Y-m-d H:i:s'] as $fmt) {
            try {
                $candidate = CarbonImmutable::createFromFormat($fmt, $raw, $tz);
                if ($candidate !== false) {
                    $parsed = $candidate;
                    break;
                }
            } catch (\Throwable) {
            }
        }

        if ($parsed === null) {
            throw ValidationException::withMessages([
                'scheduled_for_wib' => 'Format tanggal dan jam WIB tidak valid.',
            ]);
        }

        $utc = $parsed->setTimezone('UTC');
        $now = ($nowUtc ?? CarbonImmutable::now('UTC'))->setTimezone('UTC');

        if ($utc->lt($now->addMinutes(2))) {
            throw ValidationException::withMessages([
                'scheduled_for_wib' => 'Waktu jadwal minimal 2 menit dari sekarang (WIB).',
            ]);
        }

        if ($utc->gt($now->addDays(365))) {
            throw ValidationException::withMessages([
                'scheduled_for_wib' => 'Waktu jadwal maksimal 365 hari ke depan sesuai batas Telegram.',
            ]);
        }

        return $utc;
    }
}
