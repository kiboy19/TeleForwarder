<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyTdlibWebhook
{
    private const MAX_SKEW_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('rajahemat.tdlib_webhook_secret', '');
        $timestampHeader = (string) $request->header('X-Timestamp', '');
        $signatureHeader = (string) $request->header('X-Signature-256', '');

        if ($secret === '' || $timestampHeader === '' || $signatureHeader === '' || ! ctype_digit($timestampHeader)) {
            return response()->json(['error' => 'Unauthorized webhook'], 401);
        }

        $ts = (int) $timestampHeader;
        if (abs(time() - $ts) > self::MAX_SKEW_SECONDS) {
            return response()->json(['error' => 'Stale webhook timestamp'], 401);
        }

        $expected = hash_hmac('sha256', "{$timestampHeader}.{$request->getContent()}", $secret);
        if (! hash_equals(strtolower($expected), strtolower($signatureHeader))) {
            return response()->json(['error' => 'Invalid webhook signature'], 401);
        }

        return $next($request);
    }
}
