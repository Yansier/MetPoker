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
    public function testRecentSettlementHttpAllowsOnlyCurrentParticipantPrivateData(): void
    {
        $server = new WireServerFixture();
        try {
            $server->start();
            $owner = new WireHttpClient($server->http);
            $peer = new WireHttpClient($server->secondHttp, $server->origin);
            $spectator = new WireHttpClient($server->http);
            $ownerId = $this->ok($owner->login('wire_owner', $server->password))['account']['player_id'];
            $peerId = $this->ok($peer->login('wire_player', $server->password))['account']['player_id'];
            $this->ok($spectator->login('wire_spectator', $server->password));
            $room = $this->ok($peer->request('POST', '/rooms', ['type' => 'normal', 'auto_next_hand' => false]))['room_id'];
            $path = '/rooms/' . $room;
            $this->ok($owner->request('POST', $path . '/join'));
            $this->ok($spectator->request('POST', $path . '/join', ['spectator' => true]));
            $this->ok($owner->request('POST', $path . '/seats/1/requests', ['amount' => 5_000]));
            $this->ok($peer->request('POST', $path . '/seats/2/requests', ['amount' => 5_000]));
            $one = $this->connect($server, $owner, $room);
            $two = $this->connect($server, $peer, $room);
            $this->ok($owner->request('POST', $path . '/ready', ['ready' => true]));
            $this->ok($peer->request('POST', $path . '/ready', ['ready' => true]));
            $hand = $this->waitForHand($one);
            $peerHand = $this->waitForHand($two);
            $detailPath = $path . '/hands/' . $hand['hand_id'] . '/presentation';
            self::assertSame(404, $owner->request('GET', $detailPath)['status']);
            $actor = $hand['acting_player_id'] === $ownerId ? $one : $two;
            $actor->send(['type' => 'game.action', 'request_id' => 'presentation-fold', 'room_id' => $room,
                'hand_id' => $hand['hand_id'], 'turn_id' => $hand['turn_id'], 'payload' => ['action' => 'fold']]);
            $actor->waitFor('game.action.accepted', 'presentation-fold');

            $adminView = $this->ok($owner->request('GET', $detailPath));
            $peerView = $this->ok($peer->request('GET', $detailPath));
            $public = $this->ok($spectator->request('GET', $detailPath));
            self::assertSame([$ownerId, $hand['hole_cards']], [$adminView['personal']['player_id'], $adminView['personal']['hole_cards']]);
            self::assertSame([$peerId, $peerHand['hole_cards']], [$peerView['personal']['player_id'], $peerView['personal']['hole_cards']]);
            self::assertArrayNotHasKey('personal', $public);
            self::assertSame([], $public['winners'][0]['revealed_cards']);
            self::assertSame($public, array_diff_key($adminView, ['personal' => true]));
            self::assertSame($public, array_diff_key($peerView, ['personal' => true]));
            $wrongRoom = $this->ok($owner->request('POST', '/rooms', ['type' => 'normal']))['room_id'];
            self::assertSame(404, $owner->request('GET', '/rooms/' . $wrongRoom . '/hands/' . $hand['hand_id'] . '/presentation')['status']);
            self::assertSame(403, $spectator->request('GET', '/rooms/' . $wrongRoom . '/hands/' . $hand['hand_id'] . '/presentation')['status']);
            $this->ok($owner->request('DELETE', $path . '/seats/1'));
            self::assertSame($public, $this->ok($owner->request('GET', $detailPath)));
            $this->ok($owner->request('POST', '/auth/logout'));
            self::assertSame(401, $owner->request('GET', $detailPath)['status']);
            $one->close();
            $two->close();
        } finally {
            $server->close();
        }
    }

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

    public function testSpectatorEventsReconstructCurrentPublicRoomStateAfterHttpMutations(): void
    {
        $server = new WireServerFixture();
        try {
            $server->start();
            $owner = new WireHttpClient($server->http);
            $player = new WireHttpClient($server->secondHttp, $server->origin);
            $watcher = new WireHttpClient($server->http);
            $ownerId = $this->ok($owner->login('wire_owner', $server->password))['account']['player_id'];
            $playerId = $this->ok($player->login('wire_player', $server->password))['account']['player_id'];
            $this->ok($watcher->login('wire_spectator', $server->password));
            $room = $this->ok($owner->request('POST', '/rooms', ['type' => 'normal', 'auto_next_hand' => false]))['room_id'];
            $path = '/rooms/' . $room;
            $this->ok($player->request('POST', $path . '/join'));
            $this->ok($watcher->request('POST', $path . '/join', ['spectator' => true]));
            $ownerSocket = $this->connect($server, $owner, $room);
            $watchSocket = $this->connect($server, $watcher, $room);
            $ownerInitial = $this->requestSnapshot($ownerSocket, $room, 'owner-before-config');
            $watchInitial = $this->requestSnapshot($watchSocket, $room, 'watch-before-config');
            self::assertSame([50, 100, false, $ownerId, false, true], $this->roomSettings($ownerInitial));
            self::assertSame([50, 100, false, $ownerId, false, false], $this->roomSettings($watchInitial));

            $password = bin2hex(random_bytes(12));
            $this->ok($owner->request('PATCH', $path, ['small_blind' => 100, 'big_blind' => 200, 'password' => $password]));
            $versioned = [
                'owner after config' => $this->applyEvents($ownerSocket, $room, $ownerInitial, 'owner-after-config'),
                'watch after config' => $this->applyEvents($watchSocket, $room, $watchInitial, 'watch-after-config'),
            ];
            $current = [
                'owner after config' => $this->requestSnapshot($ownerSocket, $room, 'owner-full-config'),
                'watch after config' => $this->requestSnapshot($watchSocket, $room, 'watch-full-config'),
            ];
            foreach ($versioned as $state) {
                self::assertArrayNotHasKey('password_hash', $state);
                self::assertStringNotContainsString($password, json_encode($state, JSON_THROW_ON_ERROR));
            }
            self::assertSame([100, 200, true, $ownerId, false, true], $this->roomSettings($current['owner after config']));
            self::assertSame([100, 200, true, $ownerId, false, false], $this->roomSettings($current['watch after config']));

            $this->ok($owner->request('POST', $path . '/buy-ins', ['amount' => 5_000, 'seat_no' => 1]));
            $this->ok($player->request('POST', $path . '/buy-ins', ['amount' => 5_000, 'seat_no' => 2]));
            $playerSocket = $this->connect($server, $player, $room);
            $this->ok($owner->request('POST', $path . '/ready', ['ready' => true]));
            $this->ok($player->request('POST', $path . '/ready', ['ready' => true]));
            $this->waitForHand($playerSocket);
            $beforeLeave = $this->requestSnapshot($watchSocket, $room, 'watch-before-owner-leaves');
            $this->ok($owner->request('DELETE', $path . '/seats/1'));
            $versioned['watch after owner leaves'] = $this->applyEvents($watchSocket, $room, $beforeLeave, 'watch-after-owner-leaves');
            $current['watch after owner leaves'] = $this->requestSnapshot($watchSocket, $room, 'watch-full-owner');
            self::assertSame([100, 200, true, $playerId, false, false], $this->roomSettings($current['watch after owner leaves']));

            $this->ok($player->request('POST', $path . '/close'));
            $versioned['watch after closing intent'] = $this->applyEvents($watchSocket, $room, $beforeLeave, 'watch-after-closing');
            $current['watch after closing intent'] = $this->requestSnapshot($watchSocket, $room, 'watch-full-closing');
            self::assertSame([100, 200, true, $playerId, true, false], $this->roomSettings($current['watch after closing intent']));
            self::assertSame(array_map($this->roomSettings(...), $current), array_map($this->roomSettings(...), $versioned));
        } finally {
            $server->close();
        }
    }

    public function testSpectatorReplayFallsBackAtCacheGapAndRoleChanges(): void
    {
        $server = new WireServerFixture();
        try {
            $server->start();
            $owner = new WireHttpClient($server->http);
            $player = new WireHttpClient($server->secondHttp, $server->origin);
            $watcher = new WireHttpClient($server->http);
            $ownerId = $this->ok($owner->login('wire_owner', $server->password))['account']['player_id'];
            $playerId = $this->ok($player->login('wire_player', $server->password))['account']['player_id'];
            $this->ok($watcher->login('wire_spectator', $server->password));
            $room = $this->ok($owner->request('POST', '/rooms', ['type' => 'normal', 'action_seconds' => 30,
                'auto_next_hand' => false]))['room_id'];
            $path = '/rooms/' . $room;
            $this->ok($player->request('POST', $path . '/join', ['spectator' => true]));
            $this->ok($watcher->request('POST', $path . '/join', ['spectator' => true]));
            $ownerSocket = $this->connect($server, $owner, $room);
            $playerSocket = $this->connect($server, $player, $room);
            $watchSocket = $this->connect($server, $watcher, $room);
            $initial = $this->requestSnapshot($playerSocket, $room, 'initial-spectator');
            self::assertSame('spectator', $initial['viewer_role']);

            for ($i = 0; $i < 65; ++$i) {
                $this->ok($owner->request('PATCH', $path, ['action_seconds' => 31 + ($i % 2)]));
                foreach ([$ownerSocket, $playerSocket, $watchSocket] as $connection) {
                    $connection->poll();
                }
            }
            $gap = $this->requestSnapshot($playerSocket, $room, 'gap-snapshot', $initial['state_version']);
            self::assertSame($initial['state_version'] + 65, $gap['state_version']);
            self::assertSame(31, $gap['config']['action_seconds']);

            $this->ok($owner->request('POST', $path . '/buy-ins', ['amount' => 5_000, 'seat_no' => 1]));
            $this->ok($player->request('POST', $path . '/buy-ins', ['amount' => 5_000, 'seat_no' => 2]));
            $this->ok($owner->request('POST', $path . '/ready', ['ready' => true]));
            $this->ok($player->request('POST', $path . '/ready', ['ready' => true]));
            $ownerHand = $this->waitForHand($ownerSocket);
            $seated = $this->requestSnapshot($playerSocket, $room, 'after-seating', $gap['state_version']);
            self::assertSame('seated', $seated['viewer_role']);
            self::assertSame($ownerHand['hand_id'], $seated['hand']['hand_id']);
            self::assertCount(2, $seated['hand']['hole_cards']);
            self::assertSame([], array_intersect($ownerHand['hole_cards'], $seated['hand']['hole_cards']));

            self::assertSame('queued', $this->ok($player->request('POST', $path . '/buy-ins', ['amount' => 2_000], 'departing-top-up'))['outcome']);
            self::assertSame('queued', $this->ok($player->request('DELETE', $path . '/seats/2'))['outcome']);
            $watchPrior = $this->requestSnapshot($watchSocket, $room, 'watch-before-settlement');
            $actor = $ownerHand['acting_player_id'] === $ownerId ? $ownerSocket : $playerSocket;
            $actor->send(['type' => 'game.action', 'room_id' => $room, 'request_id' => 'fold-after-leave',
                'expected_version' => $watchPrior['state_version'], 'hand_id' => $ownerHand['hand_id'],
                'turn_id' => $ownerHand['turn_id'], 'payload' => ['action' => 'fold']]);
            $actor->waitFor('game.action.accepted', 'fold-after-leave');

            $until = microtime(true) + 3.0;
            do {
                $playerView = $this->requestSnapshot($playerSocket, $room, 'after-departure', $seated['state_version']);
                if ($playerView['queued_results'] !== []) {
                    break;
                }
                usleep(20_000);
            } while (microtime(true) < $until);
            self::assertSame('spectator', $playerView['viewer_role']);
            self::assertNotContains($playerId, array_column($playerView['seats'], 'player_id'));
            self::assertArrayNotHasKey('hole_cards', $playerView['hand']);
            self::assertArrayNotHasKey('legal_actions', $playerView['hand']);
            self::assertSame([['request_id' => 'departing-top-up', 'status' => 'rejected', 'code' => 'SEAT_ADMISSION_CHANGED',
                'state_version' => $playerView['queued_results'][0]['state_version'] ?? null]], $playerView['queued_results']);
            $batches = $this->requestEvents($watchSocket, $room, 'watch-after-settlement', $watchPrior['state_version']);
            $marker = array_values(array_filter($batches['batches'], static fn (array $batch): bool => ($batch['type'] ?? null) === 'projection.advanced'));
            self::assertSame([['type' => 'projection.advanced', 'room_id' => $room,
                'state_version' => $playerView['queued_results'][0]['state_version']]], $marker);
            self::assertStringNotContainsString('departing-top-up', json_encode($batches, JSON_THROW_ON_ERROR));
        } finally {
            $server->close();
        }
    }

    private function requestSnapshot(WireWebSocketClient $connection, string $room, string $requestId, int $version = 0): array
    {
        $connection->send(['type' => 'room.sync.request', 'room_id' => $room, 'request_id' => $requestId,
            'payload' => ['last_seen_version' => $version]]);
        return $connection->waitFor('room.snapshot', $requestId)['payload'];
    }

    private function applyEvents(WireWebSocketClient $connection, string $room, array $prior, string $requestId): array
    {
        $payload = $this->requestEvents($connection, $room, $requestId, $prior['state_version']);
        foreach ($payload['batches'] as $batch) {
            self::assertSame($prior['state_version'] + 1, $batch['state_version']);
            self::assertSame('spectator', $batch['viewer_role']);
            self::assertIsBool($batch['viewer_is_owner']);
            self::assertArrayNotHasKey('hole_cards', $batch['hand'] ?? []);
            self::assertArrayNotHasKey('legal_actions', $batch['hand'] ?? []);
            $prior = array_replace($prior, $batch);
        }
        self::assertSame($payload['state_version'], $prior['state_version']);
        return $prior;
    }

    private function requestEvents(WireWebSocketClient $connection, string $room, string $requestId, int $version): array
    {
        $connection->send(['type' => 'room.sync.request', 'room_id' => $room, 'request_id' => $requestId,
            'payload' => ['last_seen_version' => $version]]);
        return $connection->waitFor('room.events', $requestId)['payload'];
    }

    private function roomSettings(array $projection): array
    {
        return [$projection['config']['small_blind'], $projection['config']['big_blind'], $projection['has_password'],
            $projection['owner_player_id'], $projection['closing'], $projection['viewer_is_owner']];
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
