<?php

namespace Plugin\ChatwootSync\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Chatwoot HTTP API 客户端
 *
 * Docs: https://www.chatwoot.com/developers/api
 *
 * 认证：所有请求带 Header `api_access_token`
 *
 * 地址：服务端调用优先走 chatwoot_internal_url（同机 / 同 docker 网络，例如
 * http://chatwoot-web:3000），不用绕公网和 Cloudflare；内网连不上时自动回落到
 * chatwoot_base_url（公网地址）。浏览器端的 Widget 始终用公网地址，不受影响。
 */
class ChatwootClient
{
    /** updateContactIfExists 的返回值 */
    public const CONTACT_UPDATED = 'updated';
    public const CONTACT_MISSING = 'missing';
    public const CONTACT_UPDATE_FAILED = 'failed';

    /** 建立 TCP 连接的超时（秒）：同机内网毫秒级，公网 Cloudflare 正常也在百毫秒内 */
    private const CONNECT_TIMEOUT_SEC = 5;

    private ?string $fallbackUrl;

    public function __construct(
        private string $baseUrl,
        private string $accountId,
        private string $apiToken,
        private int $timeoutSec = 15,
        ?string $fallbackUrl = null,
    ) {
        $this->baseUrl = rtrim(trim($baseUrl), '/');
        $fallback = rtrim(trim((string) $fallbackUrl), '/');
        $this->fallbackUrl = ($fallback !== '' && $fallback !== $this->baseUrl) ? $fallback : null;
    }

    /**
     * 按插件配置建客户端：有内网地址就先走内网、公网地址兜底；否则只用公网地址。
     * 配置不完整返回 null。
     */
    public static function fromConfig(array $cfg, int $timeoutSec = 15): ?self
    {
        $public = rtrim(trim((string) ($cfg['chatwoot_base_url'] ?? '')), '/');
        $internal = rtrim(trim((string) ($cfg['chatwoot_internal_url'] ?? '')), '/');
        $accountId = trim((string) ($cfg['chatwoot_account_id'] ?? ''));
        $apiToken = (string) ($cfg['chatwoot_api_token'] ?? '');

        if (($public === '' && $internal === '') || $accountId === '' || $apiToken === '') {
            return null;
        }

        return $internal !== ''
            ? new self($internal, $accountId, $apiToken, $timeoutSec, $public)
            : new self($public, $accountId, $apiToken, $timeoutSec);
    }

    /** 当前实际使用的地址（回落后会变成公网地址） */
    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * 按 email 在 Chatwoot 找 contact
     * 返回第一个 email 完全匹配（case-insensitive）的 contact，否则 null
     */
    public function findContactByEmail(string $email): ?array
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return null;
        }

        $resp = $this->send('GET', "/api/v1/accounts/{$this->accountId}/contacts/search", [
            'q' => $email,
            'include' => 'contact_inboxes',
            'page' => 1,
        ]);

        if (!$resp->successful()) {
            $this->logFailure('findContactByEmail', $resp, ['email' => $email]);
            return null;
        }

        $payload = $resp->json('payload', []) ?: [];
        foreach ($payload as $c) {
            if (strtolower((string) ($c['email'] ?? '')) === $email) {
                return $c;
            }
        }
        return null;
    }

    /**
     * 更新 contact 自定义属性
     * PUT 行为：Chatwoot 对 custom_attributes 是 MERGE，不会清除其他键
     */
    public function updateContact(int $contactId, array $customAttributes): bool
    {
        $resp = $this->putContact($contactId, $customAttributes);

        if (!$resp->successful()) {
            $this->logFailure('updateContact', $resp, [
                'contact_id' => $contactId,
                'keys' => array_keys($customAttributes),
            ]);
            return false;
        }
        return true;
    }

    /**
     * 同 updateContact，但把「联系人已不存在」（HTTP 404）单独区分出来，且不记 warning。
     * 网站访客的临时联系人常在几分钟内被 Chatwoot 删除或合并，异步任务晚到时就会 404，
     * 这种情况重试也没用。
     *
     * 返回 CONTACT_UPDATED / CONTACT_MISSING / CONTACT_UPDATE_FAILED；连不上时抛 ConnectionException。
     */
    public function updateContactIfExists(int $contactId, array $customAttributes): string
    {
        $resp = $this->putContact($contactId, $customAttributes);

        if ($resp->successful()) {
            return self::CONTACT_UPDATED;
        }
        if ($resp->status() === 404) {
            return self::CONTACT_MISSING;
        }

        $this->logFailure('updateContact', $resp, [
            'contact_id' => $contactId,
            'keys' => array_keys($customAttributes),
        ]);
        return self::CONTACT_UPDATE_FAILED;
    }

    private function putContact(int $contactId, array $customAttributes): Response
    {
        return $this->send('PUT', "/api/v1/accounts/{$this->accountId}/contacts/{$contactId}", [
            'custom_attributes' => $customAttributes,
        ]);
    }

    /**
     * 分页列出 contact（回填用）
     * 返回 ['ok' => bool, 'payload' => array, 'meta' => array]
     * ok=false 表示 Chatwoot 返回了错误（不是「没有更多了」）；连不上时抛 ConnectionException。
     *
     * Chatwoot v4 的 GET /contacts 端点固定每页约 15 条（不接受 page_size 参数）
     */
    public function listContacts(int $page = 1, ?string $sort = '-last_activity_at'): array
    {
        $resp = $this->send('GET', "/api/v1/accounts/{$this->accountId}/contacts", [
            'page' => $page,
            'sort' => $sort,
        ]);

        if (!$resp->successful()) {
            $this->logFailure('listContacts', $resp, ['page' => $page]);
            return ['ok' => false, 'payload' => [], 'meta' => []];
        }

        return [
            'ok' => true,
            'payload' => $resp->json('payload', []) ?: [],
            'meta' => $resp->json('meta', []) ?: [],
        ];
    }

    public function getConversation(int $displayId, bool $includeWidgetProof = false): ?array
    {
        try {
            $response = $this->send('GET', "/api/v1/accounts/{$this->accountId}/conversations/{$displayId}",
                $includeWidgetProof ? ['include_latest_widget_message_proof' => '1'] : [],
                fn (PendingRequest $r) => $r->withoutRedirecting()->connectTimeout(2)->timeout(5)->retry(1, throw: false));
        } catch (\Illuminate\Http\Client\ConnectionException) {
            abort(503, 'Website conversation verification is temporarily unavailable.');
        }

        if ($response->status() === 404) {
            return null;
        }
        abort_unless($response->successful() && is_array($response->json()), 503, 'Website conversation verification is unavailable.');

        return $response->json();
    }

    /**
     * 发请求；当前地址连不上（ConnectionException）且配了回落地址时，
     * 本客户端此后都改用回落地址，并把这一次请求重发一遍。
     */
    private function send(string $method, string $path, array $data = [], ?\Closure $configure = null): Response
    {
        try {
            return $this->dispatch($method, $path, $data, $configure);
        } catch (ConnectionException $e) {
            if ($this->fallbackUrl === null) {
                throw $e;
            }
            Log::warning('[ChatwootSync] Chatwoot internal address unreachable, falling back', [
                'from' => $this->baseUrl,
                'to' => $this->fallbackUrl,
                'error' => substr($e->getMessage(), 0, 200),
            ]);
            $this->baseUrl = $this->fallbackUrl;
            $this->fallbackUrl = null;
            return $this->dispatch($method, $path, $data, $configure);
        }
    }

    private function dispatch(string $method, string $path, array $data, ?\Closure $configure): Response
    {
        $request = $this->request();
        if ($configure !== null) {
            $request = $configure($request);
        }
        $url = $this->baseUrl . $path;

        return match ($method) {
            'GET' => $request->get($url, $data),
            'PUT' => $request->put($url, $data),
            default => throw new \InvalidArgumentException("Unsupported method {$method}"),
        };
    }

    private function request(): PendingRequest
    {
        return Http::withHeaders([
            'api_access_token' => $this->apiToken,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ])->connectTimeout(self::CONNECT_TIMEOUT_SEC)->timeout($this->timeoutSec)->retry(2, 200, throw: false);
    }

    private function logFailure(string $op, $resp, array $ctx = []): void
    {
        Log::warning("[ChatwootSync] {$op} HTTP " . $resp->status(), array_merge($ctx, [
            'body' => substr((string) $resp->body(), 0, 500),
        ]));
    }
}
