<?php

namespace App\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

class RedactSensitiveProcessor implements ProcessorInterface
{
    private const SENSITIVE_KEYS = [
        'code',
        'password',
        'phone_number',
        'encryption_key_b64',
        'database_encryption_key',
        'session_key_encrypted',
        'x-internal-token',
        'x-signature-256',
        'authorization',
        'api_hash',
        'telegram_api_hash',
        'tdlib_internal_token',
        'tdlib_webhook_secret',
        'app_key',
        'postgres_password',
        'db_password',
        'token',
        'secret',
        'webhook_secret',
        'internal_token',
        'cookie',
        'set-cookie',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->scrubMessage($record->message),
            context: $this->redact($record->context),
            extra: $this->redact($record->extra),
        );
    }

    private function scrubMessage(string $message): string
    {
        $keys = self::SENSITIVE_KEYS;
        usort($keys, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $keysPattern = implode('|', array_map(
            static fn (string $k): string => preg_quote($k, '/'),
            $keys
        ));

        // Redact inline key=value, key: value, and JSON "key":"value" pairs.
        $scrubbed = preg_replace(
            '/(["\']?)('.$keysPattern.')\1\s*([=:])\s*(?:"[^"]*"|\'[^\']*\'|[^\s,}\]]+)/i',
            '$1$2$1$3[REDACTED]',
            $message
        ) ?? $message;

        // Redact Bearer tokens in log messages.
        return preg_replace(
            '/\b(Bearer)\s+\S+/i',
            '$1 [REDACTED]',
            $scrubbed
        ) ?? $scrubbed;
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function redact(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                $out[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $out[$key] = $this->redact($value);
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
