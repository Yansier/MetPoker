<?php

declare(strict_types=1);

namespace MetPoker\Tests\Integration;

use MetPoker\Http\Endpoints;
use MetPoker\Infrastructure\Realtime\BridgeCodec;
use MetPoker\Tests\Support\WireHttpClient;
use MetPoker\Tests\Support\WireServerFixture;
use MetPoker\Tests\Support\WireWebSocketClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('realtime')]
final class RealtimeWireTest extends TestCase
{
    public function testTwoIndependentHttpEntrypointsAndThreeWebSocketsShareTheAuthority(): void
    {
        $server = new WireServerFixture();
        try {
            $server->start();
            self::assertTrue($server->bridge()->control('authority.status')->ready);
            $owner = new WireHttpClient($server->http);
            $player = new WireHttpClient($server->secondHttp, $server->origin);
            $spectator = new WireHttpClient($server->http);
            $ownerId = $this->ok($owner->login('wire_owner', $server->password))['account']['player_id'];
            $playerId = $this->ok($player->login('wire_player', $server->password))['account']['player_id'];
            $this->ok($spectator->login('wire_spectator', $server->password));
            $room = $this->ok($owner->request('POST', '/rooms', ['type' => 'normal', 'auto_next_hand' => false]))['room_id'];
            $path = '/rooms/' . $room;
            $this->ok($player->request('POST', $path . '/join'));
            $this->ok($spectator->request('POST', $path . '/join', ['spectator' => true]));
            $this->ok($owner->request('POST', $path . '/buy-ins', ['amount' => 5_000, 'seat_no' => 1]));
            $this->loseIpcReplyAfterBuyIn($server, $player, $room, $playerId);
            $buyerReplay = $this->ok($player->request('POST', $path . '/buy-ins', ['amount' => 5_000, 'seat_no' => 2], 'lost-ipc-buy'));
            self::assertSame(5_000, $server->services->funds->escrow($room, $playerId)['balance']);
            self::assertSame(95_000, $server->services->funds->wallet($playerId)['balance']);
            self::assertSame($buyerReplay['state_version'], $this->ok($owner->request('GET', $path))['state_version']);

            $first = $this->connect($server, $owner, $room);
            $second = $this->connect($server, $player, $room);
            $watch = $this->connect($server, $spectator, $room);
            $ready = $this->ok($owner->request('POST', $path . '/ready', ['ready' => true], 'ready-both-transports'));
            $first->send(['type' => 'room.ready', 'room_id' => $room, 'request_id' => 'ready-both-transports', 'payload' => ['ready' => true]]);
            self::assertSame($ready, $first->waitFor('command.accepted', 'ready-both-transports')['payload']);
            $second->send(['type' => 'room.ready', 'room_id' => $room, 'request_id' => 'second-ready', 'payload' => ['ready' => true]]);
            $second->waitFor('command.accepted', 'second-ready');

            $ownerHand = $this->waitForHand($first);
            $playerHand = $this->waitForHand($second);
            self::assertSame($ownerHand['hand_id'], $playerHand['hand_id']);
            self::assertCount(2, $ownerHand['hole_cards']);
            self::assertCount(2, $playerHand['hole_cards']);
            self::assertSame([], array_intersect($ownerHand['hole_cards'], $playerHand['hole_cards']));
            $watch->send(['type' => 'room.sync.request', 'room_id' => $room, 'request_id' => 'watch-snapshot',
                'payload' => ['last_seen_version' => 0]]);
            $view = $watch->waitFor('room.snapshot', 'watch-snapshot')['payload'];
            self::assertSame($ownerHand['hand_id'], $view['hand']['hand_id']);
            self::assertArrayNotHasKey('hole_cards', $view['hand']);
            self::assertArrayNotHasKey('legal_actions', $view['hand']);
            self::assertArrayNotHasKey('hole_cards', $this->ok($owner->request('GET', $path))['hand']);

            $response = $player->startRequest('POST', $path . '/buy-ins', ['amount' => 2_000], 'queued-during-ws');
            $actor = $ownerHand['acting_player_id'] === $ownerId ? $first : $second;
            $actor->send(['type' => 'game.action', 'room_id' => $room, 'request_id' => 'live-action', 'expected_version' => 1,
                'hand_id' => $ownerHand['hand_id'], 'turn_id' => $ownerHand['turn_id'], 'payload' => ['action' => 'call']]);
            $action = $actor->waitFor('game.action.accepted', 'live-action');
            $queued = $this->ok($response());
            self::assertSame('queued', $queued['outcome']);
            $final = $this->ok($owner->request('GET', $path));
            self::assertSame(max($queued['state_version'], $action['version']), $final['state_version']);
            self::assertNotSame($ownerHand['turn_id'], $final['hand']['turn_id']);
            self::assertSame(5_000, $server->services->funds->escrow($room, $playerId)['balance']);

            $this->ok($player->request('POST', '/auth/logout'));
            $until = microtime(true) + 2.1;
            do {
                $second->poll();
                usleep(20_000);
            } while ($second->closeCode() === null && microtime(true) < $until);
            self::assertSame(4003, $second->closeCode());
            $first->close();
            $second->close();
            $watch->close();
        } finally {
            $server->close();
        }
    }

    public function testWssVerifiesTemporaryCaAndRejectsWrongOriginConsumedAndWrongRoomTickets(): void
    {
        $server = new WireServerFixture();
        try {
            $server->start(tls: true);
            $http = new WireHttpClient($server->http);
            $this->ok($http->login('wire_owner', $server->password));
            $room = $this->ok($http->request('POST', '/rooms', ['type' => 'practice']))['room_id'];
            $other = $this->ok($http->request('POST', '/rooms', ['type' => 'practice']))['room_id'];
            try {
                new WireWebSocketClient($server->ws, $server->origin, $server->directory . '/server.pem');
                self::fail('TLS accepted issuer outside the explicit trust store.');
            } catch (\RuntimeException $error) {
                self::assertSame('WebSocket transport connection failed.', $error->getMessage());
            }
            try {
                new WireWebSocketClient($server->ws, 'http://127.0.0.1:65535', $server->caFile());
                self::fail('Cross-origin upgrade was accepted.');
            } catch (\RuntimeException $error) {
                self::assertSame('WebSocket upgrade rejected.', $error->getMessage());
            }
            $ticket = $this->ok($http->request('POST', '/rooms/' . $room . '/ws-tickets'));
            self::assertGreaterThanOrEqual(time(), strtotime($ticket['expires_at']));
            self::assertLessThanOrEqual(time() + 30, strtotime($ticket['expires_at']));
            $wrongRoom = new WireWebSocketClient($server->ws, $server->origin, $server->caFile());
            $this->authenticate($wrongRoom, $other, $ticket['ticket']);
            self::assertSame('WS_TICKET_INVALID', $wrongRoom->waitFor('command.rejected')['payload']['code']);
            $valid = new WireWebSocketClient($server->ws, $server->origin, $server->caFile());
            $this->authenticate($valid, $room, $ticket['ticket']);
            self::assertSame($room, $valid->waitFor('room.snapshot')['payload']['room_id']);
            $reused = new WireWebSocketClient($server->ws, $server->origin, $server->caFile());
            $this->authenticate($reused, $room, $ticket['ticket']);
            self::assertSame('WS_TICKET_INVALID', $reused->waitFor('command.rejected')['payload']['code']);
            $expired = $this->ok($http->request('POST', '/rooms/' . $room . '/ws-tickets'));
            $server->store->execute('UPDATE ws_tickets SET expires_at=? WHERE ticket_digest=?', [time() - 1,
                $server->services->security->digest('ws-ticket', $expired['ticket'])]);
            $expiredWs = new WireWebSocketClient($server->ws, $server->origin, $server->caFile());
            $this->authenticate($expiredWs, $room, $expired['ticket']);
            self::assertSame('WS_TICKET_INVALID', $expiredWs->waitFor('command.rejected')['payload']['code']);

            $same = $this->ok($http->request('POST', '/rooms/' . $room . '/ws-tickets'));
            $contenders = [new WireWebSocketClient($server->ws, $server->origin, $server->caFile()),
                new WireWebSocketClient($server->ws, $server->origin, $server->caFile())];
            foreach ($contenders as $connection) {
                $this->authenticate($connection, $room, $same['ticket']);
            }
            $types = [];
            $until = microtime(true) + 3.0;
            do {
                foreach ($contenders as $index => $connection) {
                    foreach ($connection->poll() as $message) {
                        $types[$index] ??= $message['type'];
                    }
                }
                usleep(10_000);
            } while (count($types) < 2 && microtime(true) < $until);
            sort($types);
            self::assertSame(['command.rejected', 'room.snapshot'], $types);

            $this->ok($http->request('POST', '/rooms/' . $room . '/close'));
            $until = microtime(true) + 2.0;
            do {
                $valid->poll();
                usleep(10_000);
            } while ($valid->closeCode() === null && microtime(true) < $until);
            self::assertSame(4010, $valid->closeCode());
            self::assertSame('closed', $this->ok($http->request('GET', '/rooms/' . $room))['status']);
            self::assertSame(409, $http->request('POST', '/rooms/' . $room . '/ws-tickets')['status']);

            $beforeLogout = $this->ok($http->request('POST', '/rooms/' . $other . '/ws-tickets'));
            $this->ok($http->request('POST', '/auth/logout'));
            $revoked = new WireWebSocketClient($server->ws, $server->origin, $server->caFile());
            $this->authenticate($revoked, $other, $beforeLogout['ticket']);
            self::assertSame('WS_TICKET_INVALID', $revoked->waitFor('command.rejected')['payload']['code']);
            foreach ([$wrongRoom, $valid, $reused, $expiredWs, ...$contenders, $revoked] as $connection) {
                $connection->close();
            }
        } finally {
            $server->close();
        }
    }

    private function loseIpcReplyAfterBuyIn(WireServerFixture $server, WireHttpClient $http, string $room, string $player): void
    {
        $token = $http->cookie(Endpoints::SESSION);
        $actor = $server->services->auth->principal($token, touchSession: false);
        $wire = new BridgeCodec($server->services->bridgeKey);
        $socket = stream_socket_client('tcp://127.0.0.1:' . $server->ipc);
        self::assertIsResource($socket);
        fwrite($socket, $wire->seal('request', [
            'id' => bin2hex(random_bytes(16)), 'expires_at' => time() + 4, 'type' => 'room.buy_in', 'room_id' => $room,
            'payload' => (object) ['amount' => 5_000, 'seat_no' => 2], 'request_id' => 'lost-ipc-buy',
            'kind' => $actor->kind, 'session_id' => $actor->sessionId, 'credential' => $token,
        ]) . "\n");
        $until = microtime(true) + 1.5;
        try {
            do {
                $before = $server->store->one('SELECT balance FROM table_escrows WHERE room_id=? AND player_id=?', [$room, $player]);
                usleep(10_000);
            } while ($before === null && microtime(true) < $until);
            self::assertSame(['balance' => 5_000], $before);
        } finally {
            // The worker committed, but the client discards the response rather than reading it.
            fclose($socket);
        }
    }

    private function connect(WireServerFixture $server, WireHttpClient $http, string $room): WireWebSocketClient
    {
        $ticket = $this->ok($http->request('POST', '/rooms/' . $room . '/ws-tickets'));
        $socket = new WireWebSocketClient($server->ws, $server->origin);
        $this->authenticate($socket, $room, $ticket['ticket']);
        self::assertSame($room, $socket->waitFor('room.snapshot')['payload']['room_id']);
        return $socket;
    }

    private function authenticate(WireWebSocketClient $socket, string $room, string $ticket): void
    {
        $socket->send(['type' => 'session.authenticate', 'room_id' => $room, 'payload' => ['ticket' => $ticket]]);
    }

    private function waitForHand(WireWebSocketClient $connection): array
    {
        $until = microtime(true) + 3.0;
        do {
            $hand = $connection->waitFor('room.snapshot')['payload']['hand'];
            if (isset($hand['turn_id'])) {
                return $hand;
            }
        } while (microtime(true) < $until);
        throw new \RuntimeException('The prepared room did not start a hand.');
    }

    private function ok(array $response): array
    {
        self::assertTrue(in_array($response['status'], [200, 201], true), $response['error']['code'] ?? 'Unexpected response');
        return $response['data'];
    }
}
