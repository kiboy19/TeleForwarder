<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class TelegramLinkParser
{
    /**
     * Parse newline-separated Telegram group links (public usernames & private invite links).
     *
     * @return array{
     *     items: list<array{raw_link: string, normalized_link: string, link_kind: string}>,
     *     duplicates_removed: int
     * }
     */
    public function parse(string $rawText, ?int $maxLinks = null): array
    {
        $limit = $maxLinks ?? max(1, (int) config('rajahemat.join_max_links_per_batch', 30));
        $lines = preg_split('/\r\n|\r|\n/', $rawText) ?: [];

        $items = [];
        $seen = [];
        $duplicates = 0;
        $invalidLines = [];

        foreach ($lines as $idx => $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            $parsed = $this->parseSingle($trimmed);
            if ($parsed === null) {
                $invalidLines[] = 'Baris '.($idx + 1)." tidak valid: {$trimmed}";

                continue;
            }

            $dedupeKey = $parsed['dedupe_key'];
            if (isset($seen[$dedupeKey])) {
                $duplicates++;

                continue;
            }

            $seen[$dedupeKey] = true;
            $items[] = [
                'raw_link' => $trimmed,
                'normalized_link' => $parsed['normalized_link'],
                'link_kind' => $parsed['link_kind'],
            ];
        }

        if ($invalidLines !== []) {
            $preview = array_slice($invalidLines, 0, 5);
            if (count($invalidLines) > 5) {
                $preview[] = '...dan '.(count($invalidLines) - 5).' baris lainnya.';
            }

            throw ValidationException::withMessages([
                'links' => implode(' | ', $preview),
            ]);
        }

        if ($items === []) {
            throw ValidationException::withMessages([
                'links' => 'Masukkan minimal 1 link grup Telegram yang valid (1 link per baris).',
            ]);
        }

        if (count($items) > $limit) {
            throw ValidationException::withMessages([
                'links' => "Maksimal {$limit} link unik per batch demi keamanan anti-ban Telegram (saat ini ".count($items).' link unik).',
            ]);
        }

        return [
            'items' => $items,
            'duplicates_removed' => $duplicates,
        ];
    }

    /**
     * @return array{normalized_link: string, link_kind: string, dedupe_key: string}|null
     */
    private function parseSingle(string $raw): ?array
    {
        // @username format (Telegram requires 5-32 characters starting with a letter)
        if (str_starts_with($raw, '@')) {
            $username = substr($raw, 1);
            if (preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/', $username) !== 1) {
                return null;
            }

            $normalized = 'https://t.me/'.strtolower($username);

            return [
                'normalized_link' => $normalized,
                'link_kind' => 'public_username',
                'dedupe_key' => $normalized,
            ];
        }

        // URL format: t.me/..., telegram.me/..., telegram.dog/...
        if (preg_match('#^(?:https?://)?(?:www\.)?(?:t\.me|telegram\.me|telegram\.dog)/(.+)$#i', $raw, $m) !== 1) {
            return null;
        }

        $withoutFragmentOrQuery = preg_split('/[?#]/', $m[1], 2)[0] ?? '';
        $path = trim($withoutFragmentOrQuery, '/');
        if ($path === '') {
            return null;
        }

        // Invite link: +Hash (allow = padding in base64url hashes)
        if (preg_match('/^\+([A-Za-z0-9_=-]{8,64})$/', $path, $im) === 1) {
            return [
                'normalized_link' => 'https://t.me/+'.$im[1],
                'link_kind' => 'invite_link',
                'dedupe_key' => 'invite:'.$im[1],
            ];
        }

        // Legacy invite link: joinchat/Hash (deduplicates identically with +Hash)
        if (preg_match('#^joinchat/([A-Za-z0-9_=-]{8,64})$#i', $path, $jm) === 1) {
            return [
                'normalized_link' => 'https://t.me/joinchat/'.$jm[1],
                'link_kind' => 'invite_link',
                'dedupe_key' => 'invite:'.$jm[1],
            ];
        }

        // Public username: single segment 5-32 chars without extra subpaths
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/', $path) === 1) {
            $normalized = 'https://t.me/'.strtolower($path);

            return [
                'normalized_link' => $normalized,
                'link_kind' => 'public_username',
                'dedupe_key' => $normalized,
            ];
        }

        return null;
    }
}
