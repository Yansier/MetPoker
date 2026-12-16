<?php

declare(strict_types=1);

namespace MetPoker\Tests\Integration;

use MetPoker\Tests\Support\WireHttpClient;
use MetPoker\Tests\Support\WireServerFixture;
use PHPUnit\Framework\TestCase;

final class FrontendContractTest extends TestCase
{
    public function testGuestCanRestoreAndEndOnlyTheGuestSession(): void
    {
        $server = new WireServerFixture();
        try {
            $server->start();
            $client = new WireHttpClient($server->http);
            $client->request('GET', '/auth/csrf');
            self::assertSame(201, $client->request('POST', '/guest-sessions', ['display_name' => 'Visitor'])['status']);
            $response = $client->request('GET', '/guest-sessions/me');
            self::assertSame(200, $response['status']);
            self::assertSame(['player_id', 'display_name', 'expires_at'], array_keys($response['data']));
            self::assertSame('Visitor', $response['data']['display_name']);
            self::assertSame(403, $client->request('GET', '/auth/me')['status']);
            self::assertSame(200, $client->request('DELETE', '/guest-sessions/me')['status']);
            self::assertSame(401, $client->request('GET', '/guest-sessions/me')['status']);
        } finally {
            $server->close();
        }
    }

    public function testBotDirectoryIsOwnerScopedAndProjectsOnlyPublicFields(): void
    {
        $server = new WireServerFixture();
        try {
            $server->start();
            $owner = new WireHttpClient($server->http);
            $peer = new WireHttpClient($server->http);
            $login = $owner->login('wire_owner', $server->password);
            $peer->login('wire_player', $server->password);
            $bot = $server->services->bots->create(['display_name' => 'Test Bot', 'personality' => 'balanced', 'difficulty' => 'easy'],
                $login['data']['account']['account_id']);
            $room = $owner->request('POST', '/rooms', ['type' => 'normal'])['data']['room_id'];
            $path = '/rooms/' . $room . '/bots';
            $peer->request('POST', '/rooms/' . $room . '/join');
            $response = $owner->request('GET', $path);
            self::assertSame(200, $response['status']);
            $item = $response['data']['items'][0];
            self::assertSame(['player_id', 'display_name', 'avatar', 'difficulty', 'available'], array_keys($item));
            self::assertSame($bot['player_id'], $item['player_id']);
            self::assertTrue($item['available']);
            self::assertSame(403, $peer->request('GET', $path)['status']);
            self::assertSame(200, $owner->request('POST', $path, ['player_id' => $bot['player_id'], 'seat_no' => 2])['status']);
            self::assertFalse($owner->request('GET', $path)['data']['items'][0]['available']);
        } finally {
            $server->close();
        }
    }
}
