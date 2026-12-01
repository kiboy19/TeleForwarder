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
            context: $this->redact($record->context),
            extra: $this->redact($record->extra),
        );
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
