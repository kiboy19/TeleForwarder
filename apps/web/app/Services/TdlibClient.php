<?php

namespace App\Services;

use App\Exceptions\TdlibServiceException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class TdlibClient
{
    private function http(bool $withToken = true): PendingRequest
    {
        $req = Http::baseUrl((string) config('rajahemat.tdlib_base_url'))
            ->timeout((int) config('rajahemat.tdlib_timeout_seconds', 20))
            ->acceptJson();

        if ($withToken) {
            $req = $req->withHeaders([
                'X-Internal-Token' => (string) config('rajahemat.tdlib_internal_token'),
            ]);
        }

        return $req;
    }

    /**
     * Execute an HTTP call and convert transport/timeout errors into TdlibServiceException
     * without propagating raw exception args.
     *
     * @param  callable(): Response  $callback
     */
    private function send(callable $callback): Response
    {
        try {
            return $callback();
        } catch (ConnectionException|RequestException) {
            throw new TdlibServiceException(
                'TDLIB_UNREACHABLE',
                'Layanan Telegram sedang tidak dapat dihubungi atau timeout. Coba lagi sebentar.',
                503
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function parseJson(Response $response): array
    {
        if ($response->successful()) {
            return (array) $response->json();
        }

        $detail = $response->json('detail');
        if (is_array($detail)) {
            $code = (string) ($detail['error_code'] ?? 'TDLIB_HTTP_ERROR');
            $msg = (string) ($detail['error_detail'] ?? 'Permintaan ke layanan Telegram gagal.');
            $retry = isset($detail['retry_after_seconds']) ? (int) $detail['retry_after_seconds'] : null;

            throw new TdlibServiceException($code, $msg, $response->status(), $retry);
        }

        throw new TdlibServiceException(
            'TDLIB_HTTP_ERROR',
            is_string($detail) ? $detail : 'Layanan Telegram mengembalikan kesalahan.',
            $response->status()
        );
    }

    /** @return array<string, mixed> */
    public function health(): array
    {
        return $this->parseJson($this->send(fn () => $this->http(withToken: false)->get('/health')));
    }

    /** @return array<string, mixed> */
    public function connect(string $accountId, string $encryptionKeyB64): array
    {
        return $this->parseJson(
            $this->send(fn () => $this->http()->post("/accounts/{$accountId}/connect", [
                'encryption_key_b64' => $encryptionKeyB64,
            ]))
        );
    }

    /** @return array<string, mixed> */
    public function submitPhone(string $accountId, string $phoneNumber): array
    {
        return $this->parseJson(
            $this->send(fn () => $this->http()->post("/accounts/{$accountId}/auth/phone", [
                'phone_number' => $phoneNumber,
            ]))
        );
    }

    /** @return array<string, mixed> */
    public function submitCode(string $accountId, string $code): array
    {
        return $this->parseJson(
            $this->send(fn () => $this->http()->post("/accounts/{$accountId}/auth/code", [
                'code' => $code,
            ]))
        );
    }

    /** @return array<string, mixed> */
    public function submitPassword(string $accountId, string $password): array
    {
        return $this->parseJson(
            $this->send(fn () => $this->http()->post("/accounts/{$accountId}/auth/password", [
                'password' => $password,
            ]))
        );
    }

    /** @return array<string, mixed> */
    public function disconnect(string $accountId): array
    {
        return $this->parseJson($this->send(fn () => $this->http()->post("/accounts/{$accountId}/disconnect")));
    }

    /** @return array<string, mixed> */
    public function logout(string $accountId): array
    {
        return $this->parseJson($this->send(fn () => $this->http()->post("/accounts/{$accountId}/logout")));
    }

    /** @return array<int, array<string, mixed>> */
    public function listChats(string $accountId, string $query = '', int $limit = 100): array
    {
        $res = $this->parseJson(
            $this->send(fn () => $this->http()->get("/accounts/{$accountId}/chats", [
                'query' => $query,
                'limit' => $limit,
            ]))
        );

        return (array) ($res['chats'] ?? []);
    }

    /** @return array<int, array<string, mixed>> */
    public function listTopics(string $accountId, int $chatId, string $query = '', int $limit = 100): array
    {
        $res = $this->parseJson(
            $this->send(fn () => $this->http()->get("/accounts/{$accountId}/chats/{$chatId}/topics", [
                'query' => $query,
                'limit' => $limit,
            ]))
        );

        return (array) ($res['topics'] ?? []);
    }

    /** @return array<string, mixed> */
    public function resolveStoreBot(string $accountId, string $botUsername): array
    {
        return $this->parseJson(
            $this->send(fn () => $this->http()->post("/accounts/{$accountId}/store-bot/resolve", [
                'bot_username' => $botUsername,
            ]))
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function listMessages(string $accountId, int $chatId, int $limit = 30, int $fromMessageId = 0): array
    {
        $res = $this->parseJson(
            $this->send(fn () => $this->http()->get("/accounts/{$accountId}/chats/{$chatId}/messages", [
                'limit' => $limit,
                'from_message_id' => $fromMessageId,
            ]))
        );

        return (array) ($res['messages'] ?? []);
    }

    /** @return array<string, mixed> */
    public function verifyMessage(string $accountId, int $chatId, int $messageId): array
    {
        return $this->parseJson(
            $this->send(fn () => $this->http()->get("/accounts/{$accountId}/chats/{$chatId}/messages/{$messageId}/verify"))
        );
    }

    public function downloadFile(string $accountId, int $fileId): Response
    {
        $response = $this->send(fn () => $this->http()->get("/accounts/{$accountId}/files/{$fileId}/download"));
        if (! $response->successful()) {
            $this->parseJson($response);
        }

        return $response;
    }

    /** @return array<string, mixed> */
    public function forward(
        string $accountId,
        int $fromChatId,
        int $messageId,
        int $toChatId,
        ?int $topicId = null,
        ?int $scheduleDateUtc = null,
        ?string $idempotencyRef = null,
    ): array {
        return $this->parseJson(
            $this->send(fn () => $this->http()->post("/accounts/{$accountId}/forward", [
                'from_chat_id' => $fromChatId,
                'message_id' => $messageId,
                'to_chat_id' => $toChatId,
                'topic_id' => $topicId,
                'schedule_date_utc' => $scheduleDateUtc,
                'idempotency_ref' => $idempotencyRef,
            ]))
        );
    }

    /** @return array<string, mixed> */
    public function cancelScheduled(string $accountId, int $chatId, int $scheduledMessageId): array
    {
        return $this->parseJson(
            $this->send(fn () => $this->http()->post("/accounts/{$accountId}/scheduled/cancel", [
                'chat_id' => $chatId,
                'scheduled_message_id' => $scheduledMessageId,
            ]))
        );
    }

    /** @return array<string, mixed> */
    public function reconcile(string $accountId, array $payload): array
    {
        return $this->parseJson(
            $this->send(fn () => $this->http()->post("/accounts/{$accountId}/reconcile", $payload))
        );
    }

    /** @return array<string, mixed> */
    public function joinByLink(string $accountId, string $link, string $linkKind): array
    {
        $timeout = max(50, (int) config('rajahemat.tdlib_timeout_seconds', 20));

        return $this->parseJson(
            $this->send(fn () => $this->http()->timeout($timeout)->post("/accounts/{$accountId}/chats/join-link", [
                'link' => $link,
                'link_kind' => $linkKind,
            ]))
        );
    }

    /**
     * @param  array<int, int>  $chatIds
     * @return array<int, string|null>
     */
    public function resolveChatLinks(string $accountId, array $chatIds): array
    {
        $timeout = max(50, (int) config('rajahemat.tdlib_timeout_seconds', 20));
        $res = $this->parseJson(
            $this->send(fn () => $this->http()->timeout($timeout)->post("/accounts/{$accountId}/chats/resolve-links", [
                'chat_ids' => array_values(array_map('intval', $chatIds)),
            ]))
        );

        $out = [];
        foreach ((array) ($res['links'] ?? []) as $cid => $link) {
            $out[(int) $cid] = is_string($link) && trim($link) !== '' ? trim($link) : null;
        }

        return $out;
    }

    /**
     * @param  array<int, int>  $chatIds
     * @return array<int, bool|null>
     */
    public function checkChatPermissions(string $accountId, array $chatIds): array
    {
        $timeout = max(50, (int) config('rajahemat.tdlib_timeout_seconds', 20));
        $res = $this->parseJson(
            $this->send(fn () => $this->http()->timeout($timeout)->post("/accounts/{$accountId}/chats/check-permissions", [
                'chat_ids' => array_values(array_map('intval', $chatIds)),
            ]))
        );

        $out = [];
        foreach ((array) ($res['permissions'] ?? []) as $cid => $allowed) {
            $out[(int) $cid] = is_bool($allowed) ? $allowed : null;
        }

        return $out;
    }

    /**
     * @param  array<int, int>  $chatIds
     * @return array<int, array{chat_id: int, outcome: string, error_code: string|null, error_detail: string|null}>
     */
    public function leaveChats(string $accountId, array $chatIds): array
    {
        $timeout = max(60, (int) config('rajahemat.tdlib_timeout_seconds', 20));
        $res = $this->parseJson(
            $this->send(fn () => $this->http()->timeout($timeout)->post("/accounts/{$accountId}/chats/leave", [
                'chat_ids' => array_values(array_map('intval', $chatIds)),
            ]))
        );

        $out = [];
        foreach ((array) ($res['results'] ?? []) as $row) {
            if (! is_array($row) || ! isset($row['chat_id'])) {
                continue;
            }
            $out[] = [
                'chat_id' => (int) $row['chat_id'],
                'outcome' => (string) ($row['outcome'] ?? 'failed'),
                'error_code' => isset($row['error_code']) ? (string) $row['error_code'] : null,
                'error_detail' => isset($row['error_detail']) ? (string) $row['error_detail'] : null,
            ];
        }

        return $out;
    }
}
