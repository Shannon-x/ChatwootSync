<?php

namespace Plugin\ChatwootSync\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Plugin\ChatwootSync\Services\ChatwootClient;
use Tests\TestCase;

class ChatwootClientFallbackTest extends TestCase
{
    private const CONFIG = [
        'chatwoot_base_url' => 'https://chat.example.test/',
        'chatwoot_internal_url' => 'http://chatwoot-web:3000',
        'chatwoot_account_id' => '2',
        'chatwoot_api_token' => 'test-client-secret',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
    }

    public function test_internal_url_is_used_first(): void
    {
        Http::fake(['http://chatwoot-web:3000/*' => Http::response(['payload' => []])]);

        $client = ChatwootClient::fromConfig(self::CONFIG);

        $this->assertTrue($client->updateContact(5, ['xboard_status' => 'active']));
        $this->assertSame('http://chatwoot-web:3000', $client->baseUrl());
        Http::assertSent(fn (ClientRequest $r) => $r->url() === 'http://chatwoot-web:3000/api/v1/accounts/2/contacts/5'
            && $r->method() === 'PUT');
    }

    public function test_falls_back_to_public_url_when_internal_unreachable(): void
    {
        Http::fake([
            'http://chatwoot-web:3000/*' => Http::failedConnection(),
            'https://chat.example.test/*' => Http::response(['payload' => [['id' => 1]], 'meta' => ['count' => 1]]),
        ]);

        $client = ChatwootClient::fromConfig(self::CONFIG);
        $page = $client->listContacts(1);

        $this->assertTrue($page['ok']);
        $this->assertCount(1, $page['payload']);
        $this->assertSame('https://chat.example.test', $client->baseUrl());

        // 回落后后续请求直接走公网，不再先试内网
        $this->assertTrue($client->updateContact(1, ['xboard_status' => 'active']));
        Http::assertSentCount(2 + 1 + 1); // 内网 2 次（含 1 次重试）+ 公网列表 + 公网更新
    }

    public function test_connection_error_without_fallback_still_throws(): void
    {
        Http::fake(['https://chat.example.test/*' => Http::failedConnection()]);

        $client = ChatwootClient::fromConfig(['chatwoot_internal_url' => ''] + self::CONFIG);

        $this->expectException(ConnectionException::class);
        $client->updateContact(1, ['xboard_status' => 'active']);
    }

    public function test_update_if_exists_reports_missing_contact_on_404(): void
    {
        Http::fake(['http://chatwoot-web:3000/*' => Http::response(['error' => 'Resource could not be found'], 404)]);

        $client = ChatwootClient::fromConfig(self::CONFIG);

        $this->assertSame(ChatwootClient::CONTACT_MISSING, $client->updateContactIfExists(9, ['xboard_status' => 'no_account']));
    }

    public function test_update_if_exists_reports_other_errors_as_failed(): void
    {
        Http::fake(['http://chatwoot-web:3000/*' => Http::response(['error' => 'boom'], 500)]);

        $client = ChatwootClient::fromConfig(self::CONFIG);

        $this->assertSame(ChatwootClient::CONTACT_UPDATE_FAILED, $client->updateContactIfExists(9, ['xboard_status' => 'active']));
    }

    public function test_update_if_exists_reports_success(): void
    {
        Http::fake(['http://chatwoot-web:3000/*' => Http::response(['payload' => []])]);

        $client = ChatwootClient::fromConfig(self::CONFIG);

        $this->assertSame(ChatwootClient::CONTACT_UPDATED, $client->updateContactIfExists(9, ['xboard_status' => 'active']));
    }

    public function test_incomplete_config_returns_null(): void
    {
        $this->assertNull(ChatwootClient::fromConfig(['chatwoot_api_token' => ''] + self::CONFIG));
        $this->assertNull(ChatwootClient::fromConfig([
            'chatwoot_base_url' => '', 'chatwoot_internal_url' => '',
        ] + self::CONFIG));
    }
}
