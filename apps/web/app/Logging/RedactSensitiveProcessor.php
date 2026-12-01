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
        'token',
        'secret',
        'webhook_secret',
        'internal_token',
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
        $keysPattern = implode('|', array_map(
            static fn (string $k): string => preg_quote($k, '/'),
            self::SENSITIVE_KEYS
        ));

        // Redact inline key=value or key: value pairs (quoted or unquoted).
        $scrubbed = preg_replace(
            '/\b('.$keysPattern.')\s*([=:])\s*(?:"[^"]*"|\'[^\']*\'|\S+)/i',
            '$1$2[REDACTED]',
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
