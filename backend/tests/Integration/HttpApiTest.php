<?php

declare(strict_types=1);

namespace MetPoker\Tests\Integration;

use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Persistence\RequestDedup;
use MetPoker\Application\Realtime\RoomService;
use MetPoker\Http\Api;
use MetPoker\Http\Endpoints;
use MetPoker\Http\Request;
use MetPoker\Http\Response;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\Services;
use PHPUnit\Framework\TestCase;

final class HttpApiTest extends TestCase
{
    private const ORIGIN = 'https://poker.test';
    private Services $services;
    private Api $api;
    private string $path;
    private Clock $clock;
    private int $requestSequence = 0;

    protected function setUp(): void
    {
        $store = SqliteStore::temporary(sys_get_temp_dir());
        $this->path = $store->path;
        $this->clock = new class implements Clock {
            public int $time = 1_850_000_000;
            public function now(): int
            {
                return $this->time;
            }
        };
        $this->services = new Services($store, random_bytes(32), $this->clock);
        $this->services->migrations->migrate();
        $this->api = $this->newApi(self::ORIGIN);
    }

    protected function tearDown(): void
    {
        unset($this->api, $this->services);
        if (isset($this->path)) {
            foreach ([$this->path, $this->path . '-wal', $this->path . '-shm', $this->path . '-journal'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    public function testTransportCsrfBodyWhitelistGuestAndRoomBoundaries(): void
    {
        $blocked = $this->api->handle(new Request('GET', '/api/v1/auth/csrf', ['x-forwarded-proto' => 'https'],
            remoteAddress: '127.0.0.1', loopbackServer: true));
        self::assertSame('HTTPS_REQUIRED', $blocked->payload['error']['code']);
        $testApi = $this->newApi('http://127.0.0.1:8089', true);
        $nonLoopback = $testApi->handle(new Request('GET', '/api/v1/auth/csrf', remoteAddress: '192.0.2.1', loopbackServer: true));
        self::assertSame(400, $nonLoopback->status);
        $nativeLoopback = $testApi->handle(new Request('GET', '/api/v1/auth/csrf', remoteAddress: '127.0.0.1', loopbackServer: true));
        self::assertSame(200, $nativeLoopback->status);
        self::assertFalse(str_contains(implode(';', $nativeLoopback->cookies), 'Secure'));

        $jar = [];
        $wrongOrigin = $this->request($jar, 'POST', '/guest-sessions', ['display_name' => 'Guest'], origin: 'https://other.test');
        self::assertSame('ORIGIN_NOT_ALLOWED', $wrongOrigin->payload['error']['code']);
        $withoutBootstrap = $this->request($jar, 'POST', '/guest-sessions', ['display_name' => 'Guest']);
        self::assertSame('CSRF_INVALID', $withoutBootstrap->payload['error']['code']);
        $bootstrap = $this->request($jar, 'GET', '/auth/csrf');
        self::assertSame(200, $bootstrap->status);
        self::assertStringContainsString('HttpOnly; Secure', $bootstrap->cookies[0]);
        self::assertStringContainsString('SameSite=Lax; Secure', $bootstrap->cookies[1]);
        $mismatched = $this->request($jar, 'POST', '/guest-sessions', ['display_name' => 'Guest'], csrf: str_repeat('b', 64));
        self::assertSame('CSRF_INVALID', $mismatched->payload['error']['code']);
        self::assertSame(415, $this->request($jar, 'POST', '/guest-sessions', contentType: 'text/plain')->status);
        self::assertSame(413, $this->request($jar, 'POST', '/guest-sessions', raw: str_repeat('x', 16_385))->status);
        self::assertSame(400, $this->request($jar, 'POST', '/guest-sessions', raw: '["Guest"]')->status);
        self::assertSame(400, $this->request($jar, 'POST', '/guest-sessions', ['display_name' => 'Guest', 'role' => 'admin'])->status);
        self::assertSame(400, $this->request($jar, 'POST', '/guest-sessions', ['display_name' => 'Guest'], id: 'bad id')->status);
        self::assertSame(201, $this->request($jar, 'POST', '/guest-sessions', ['display_name' => 'Guest'])->status);
        self::assertSame(403, $this->request($jar, 'GET', '/wallet/me/transactions')->status);
        self::assertSame(403, $this->request($jar, 'GET', '/hands')->status);
        self::assertSame(403, $this->request($jar, 'GET', '/admin/accounts')->status);
        self::assertSame(404, $this->request($jar, 'POST', '/rooms/synthetic/buy-ins', ['amount' => 10])->status);
        self::assertSame(0, $this->services->store->one('SELECT count(*) AS count FROM wallets')['count']);
    }

    public function testPlayerCannotCreateGuestAndKeepsTheOriginalCsrf(): void
    {
        [$jar] = $this->admin();
        $before = $jar;
        $denied = $this->request($jar, 'POST', '/guest-sessions', ['display_name' => 'Guest'], id: 'guest-while-player');
        $after = $jar;
        $nickname = $this->request($jar, 'PATCH', '/players/me', ['display_name' => 'Still Signed In']);
        $logout = $this->request($jar, 'POST', '/auth/logout');

        self::assertSame([409, 200, 200], [$denied->status, $nickname->status, $logout->status]);
        $this->assertCode('ACTIVE_PLAYER_SESSION', $denied);
        self::assertSame([], $denied->cookies);
        self::assertSame($before, $after);
        self::assertSame('Still Signed In', $this->data($nickname)['display_name']);
        self::assertSame(401, $this->request($jar, 'GET', '/auth/me')->status);
        foreach (['guest_sessions', 'guest_players'] as $table) {
            self::assertSame(0, $this->services->store->one('SELECT count(*) AS count FROM ' . $table)['count']);
        }
        self::assertNull($this->services->store->one('SELECT request_id FROM request_dedup WHERE request_id = ?', ['guest-while-player']));
    }

    public function testAdministrativeReadModelsRequireRecentAdminAndExcludeTemporaryFunds(): void
    {
        [$admin, $password, $account] = $this->admin();
        $who = $this->services->auth->principal($admin[Endpoints::SESSION]);
        $rooms = new RoomService($this->services->store, $this->services->funds, $this->clock, $this->services->ids, $this->services->bots);
        $room = $rooms->command($who, 'room.create', null, ['type' => 'normal', 'password' => self::password()], 'admin-read-room')['room_id'];
        $rooms->command($who, 'room.seat', $room, ['seat_no' => 1, 'amount' => 5_000], 'admin-read-buy');
        $guest = [];
        $this->request($guest, 'GET', '/auth/csrf');
        $this->request($guest, 'POST', '/guest-sessions', ['display_name' => 'Guest owner']);
        $visitor = $this->services->auth->principal(null, $guest[Endpoints::GUEST]);
        $practice = $rooms->command($visitor, 'room.create', null, ['type' => 'practice'], 'admin-read-practice')['room_id'];
        $rooms->command($visitor, 'room.seat', $practice, ['seat_no' => 1, 'amount' => 5_000], 'admin-read-practice-buy');
        $walletPath = '/admin/players/' . $account['player_id'] . '/wallet';
        $paths = ['/admin/overview', '/admin/rooms/' . $room, $walletPath];
        $anonymous = [];
        foreach ($paths as $path) {
            self::assertSame(401, $this->request($anonymous, 'GET', $path)->status);
            self::assertSame(403, $this->request($guest, 'GET', $path)->status);
        }
        $overview = $this->data($this->request($admin, 'GET', '/admin/overview'));
        self::assertSame([1, 1, 0, 1, 1, 95_000, 5_000, 100_000], [
            $overview['accounts'], $overview['active_accounts'], $overview['disabled_accounts'],
            $overview['normal_rooms'], $overview['practice_rooms'], $overview['wallet_balance'],
            $overview['escrow_balance'], $overview['total_assets'],
        ]);
        $summary = $this->data($this->request($admin, 'GET', '/admin/rooms/' . $room));
        self::assertSame($account['player_id'], $summary['owner_player_id']);
        self::assertSame(1, $summary['occupied_seats']);
        self::assertTrue($summary['has_password']);
        self::assertSame(5_000, $summary['escrow_balance']);
        foreach (['password_hash', 'config_json', 'hand', 'hole_cards'] as $field) {
            self::assertArrayNotHasKey($field, $summary);
        }
        $practiceSummary = $this->data($this->request($admin, 'GET', '/admin/rooms/' . $practice));
        self::assertSame('Guest owner', $practiceSummary['owner_name']);
        self::assertNull($practiceSummary['escrow_balance']);
        $wallet = $this->data($this->request($admin, 'GET', $walletPath));
        self::assertSame(95_000, $wallet['wallet']['balance']);
        $accounts = $this->data($this->request($admin, 'GET', '/admin/accounts'));
        self::assertSame(95_000, $accounts['items'][0]['wallet_balance']);
        self::assertArrayNotHasKey('password_hash', $accounts['items'][0]);

        $initial = $this->data($this->request($admin, 'GET', '/auth/me'));
        self::assertSame(900, $initial['recent_auth_seconds']);
        $this->clock->time += 900;
        foreach ($paths as $path) {
            $this->assertCode('REAUTHENTICATION_REQUIRED', $this->request($admin, 'GET', $path));
        }
        self::assertSame(0, $this->data($this->request($admin, 'GET', '/auth/me'))['recent_auth_seconds']);
        self::assertSame(200, $this->request($admin, 'POST', '/auth/reauthenticate', ['password' => $password])->status);
        $renewed = $this->data($this->request($admin, 'GET', '/auth/me'));
        self::assertNotSame($initial['session_id'], $renewed['session_id']);
        self::assertSame(900, $renewed['recent_auth_seconds']);
        self::assertSame(200, $this->request($admin, 'GET', '/admin/overview')->status);
        $seen = $this->clock->time;
        $this->clock->time += 86_399;
        self::assertSame(200, $this->request($admin, 'GET', '/auth/me')->status);
        self::assertSame($seen, $this->services->store->one('SELECT last_seen_at FROM sessions WHERE id=?', [$renewed['session_id']])['last_seen_at']);
        ++$this->clock->time;
        self::assertSame(401, $this->request($admin, 'GET', '/auth/me')->status);
    }

    public function testGuestCreationReplayRechecksTheCurrentPlayerSession(): void
    {
        $password = self::password();
        $this->services->identity->bootstrapAdmin('guest_replay', 'Guest Replay', $password);
        $jar = [];
        $this->request($jar, 'GET', '/auth/csrf');
        $guestData = ['display_name' => 'Guest'];
        $issued = $this->request($jar, 'POST', '/guest-sessions', $guestData, id: 'same-guest');
        self::assertSame(201, $issued->status);
        self::assertArrayHasKey(Endpoints::GUEST, $jar);
        $guestReplay = $this->request($jar, 'POST', '/guest-sessions', $guestData, id: 'same-guest');
        self::assertSame(201, $guestReplay->status);
        self::assertSame(['operation_status' => 'completed'], $this->data($guestReplay));
        self::assertSame([], $guestReplay->cookies);
        self::assertSame(403, $this->request($jar, 'GET', '/auth/me')->status);
        self::assertSame(403, $this->request($jar, 'POST', '/auth/logout')->status);

        $preauth = $jar[Endpoints::PREAUTH];
        $login = $this->request($jar, 'POST', '/auth/login', ['username' => 'guest_replay', 'password' => $password]);
        self::assertSame(200, $login->status);
        self::assertSame($preauth, $jar[Endpoints::PREAUTH]);
        $before = $jar;
        $playerReplay = $this->request($jar, 'POST', '/guest-sessions', $guestData, id: 'same-guest');
        self::assertSame(409, $playerReplay->status);
        $this->assertCode('ACTIVE_PLAYER_SESSION', $playerReplay);
        self::assertSame([], $playerReplay->cookies);
        self::assertSame($before, $jar);
        self::assertSame(200, $this->request($jar, 'GET', '/auth/me')->status);
        self::assertSame(1, $this->services->store->one('SELECT count(*) AS count FROM guest_sessions')['count']);
        self::assertSame(1, $this->services->store->one('SELECT count(*) AS count FROM guest_players')['count']);
    }

    public function testAdminAdjustmentReplayRechecksFreshAuthorityAndStrictMoneyType(): void
    {
        [$admin, $password, $account] = $this->admin();
        $body = ['player_id' => $account['player_id'], 'amount' => 5000, 'reason' => 'Synthetic adjustment'];
        $first = $this->request($admin, 'POST', '/admin/wallet-adjustments', $body, id: 'adjust-once');
        self::assertSame(201, $first->status);
        self::assertSame(105000, $first->payload['data']['balance']);
        $replayed = $this->request($admin, 'POST', '/admin/wallet-adjustments', array_reverse($body, true), id: 'adjust-once');
        self::assertSame($this->data($first), $this->data($replayed));
        $changed = $this->request($admin, 'POST', '/admin/wallet-adjustments', [...$body, 'amount' => 100], id: 'adjust-once');
        self::assertSame(409, $changed->status);
        self::assertSame('IDEMPOTENCY_KEY_REUSED', $changed->payload['error']['code']);
        foreach (['5000', 5000.0, true, 1_000_000_000_001] as $invalid) {
            self::assertSame(400, $this->request($admin, 'POST', '/admin/wallet-adjustments', [...$body, 'amount' => $invalid])->status);
        }
        $this->clock->time += 901;
        $this->assertCode('REAUTHENTICATION_REQUIRED', $this->request($admin, 'POST', '/admin/wallet-adjustments', $body, id: 'adjust-once'));
        $beforeReauth = $admin;
        self::assertSame(200, $this->request($admin, 'POST', '/auth/reauthenticate', ['password' => $password])->status);
        self::assertSame(401, $this->request($beforeReauth, 'GET', '/auth/me')->status);
        self::assertSame($this->data($first), $this->data($this->request($admin, 'POST', '/admin/wallet-adjustments', $body, id: 'adjust-once')));
        self::assertSame(105000, $this->services->funds->wallet($account['player_id'])['balance']);
        $public = $this->data($this->request($admin, 'GET', '/players/' . $account['player_id'] . '/public-profile'));
        self::assertArrayNotHasKey('admin_grants', $public['statistics']);
        self::assertArrayNotHasKey('admin_deductions', $public['statistics']);
        self::assertArrayNotHasKey('version', $public['statistics']);
        self::assertSame(400, $this->request($admin, 'GET', '/admin/ledger-transactions?limit=101')->status);
        self::assertSame(400, $this->request($admin, 'GET', '/admin/ledger-transactions?limit=1&limit=2')->status);
        self::assertSame(200, $this->request($admin, 'GET', '/admin/ledger-transactions?limit=2&type=ADMIN_ADJUSTMENT')->status);
        self::assertSame(200, $this->request($admin, 'GET', '/admin/audit-logs')->status);
    }

    public function testSecretRetriesScopeResetAndNoPlainSecretsInDurableResults(): void
    {
        [$admin] = $this->admin();
        $alice = [];
        $this->request($alice, 'GET', '/auth/csrf');
        $password = self::password();
        $registration = ['username' => 'sample_alice', 'display_name' => 'Alice', 'password' => $password];
        $this->assertCode('REGISTRATION_CLOSED', $this->request($alice, 'POST', '/registrations', $registration));

        $issued = $this->request($admin, 'POST', '/admin/invitations', id: 'invite-once');
        self::assertSame(201, $issued->status);
        $invite = $issued->payload['data']['invitation_code'];
        $replay = $this->request($admin, 'POST', '/admin/invitations', id: 'invite-once');
        self::assertSame(['operation_status' => 'completed'], $this->data($replay));
        self::assertSame([], $replay->cookies);
        $inviteList = $this->request($admin, 'GET', '/admin/invitations');
        self::assertSame(200, $inviteList->status);
        self::assertSame(1, count($inviteList->payload['data']['items']));
        self::assertFalse(isset($inviteList->payload['data']['items'][0]['invitation_code']));

        $signup = $this->request($alice, 'POST', '/registrations', [...$registration, 'invitation_code' => $invite], id: 'same-signup');
        self::assertSame(201, $signup->status);
        $accountId = $signup->payload['data']['account_id'];
        $playerId = $signup->payload['data']['player_id'];
        self::assertSame($this->data($signup), $this->data(
            $this->request($alice, 'POST', '/registrations', [...$registration, 'invitation_code' => $invite], id: 'same-signup'),
        ));
        $other = [];
        $this->request($other, 'GET', '/auth/csrf');
        $this->assertCode('INVALID_INVITATION', $this->request($other, 'POST', '/registrations',
            [...$registration, 'username' => 'sample_other', 'invitation_code' => $invite], id: 'same-signup'));
        $login = $this->request($alice, 'POST', '/auth/login', ['username' => 'sample_alice', 'password' => $password], id: 'login-once');
        self::assertSame(200, $login->status);
        self::assertSame(['operation_status' => 'completed'], $this->data(
            $this->request($alice, 'POST', '/auth/login', ['username' => 'SAMPLE_ALICE', 'password' => $password], id: 'login-once'),
        ));
        $originalSession = $alice[Endpoints::SESSION];
        $this->assertCode('FORBIDDEN', $this->request($alice, 'POST', '/admin/invitations', id: 'invite-once'));
        self::assertSame(400, $this->request($alice, 'PATCH', '/players/me', ['display_name' => 'Changed', 'username' => 'fake'])->status);
        self::assertSame('Alicia', $this->request($alice, 'PATCH', '/players/me', ['display_name' => ' Alicia '])->payload['data']['display_name']);
        self::assertSame(404, $this->request($alice, 'GET', '/hands/unrelated-hand')->status);
        $sessionId = $this->request($alice, 'GET', '/auth/sessions')->payload['data'][0]['id'];
        self::assertSame(404, $this->request($admin, 'DELETE', '/auth/sessions/' . $sessionId)->status);

        $resetPath = '/admin/accounts/' . $accountId . '/password-reset';
        $reset = $this->request($admin, 'POST', $resetPath, ['reason' => 'Synthetic reset'], id: 'reset-once');
        self::assertSame(200, $reset->status);
        $credential = $reset->payload['data']['reset_credential'];
        self::assertSame(['operation_status' => 'completed'], $this->data(
            $this->request($admin, 'POST', $resetPath, ['reason' => 'Synthetic reset'], id: 'reset-once'),
        ));
        self::assertSame(401, $this->request($alice, 'GET', '/auth/me')->status);
        $lostResponse = $alice;
        $exchange = $this->request($alice, 'POST', '/auth/reset-session', ['reset_credential' => $credential], id: 'exchange-reset');
        self::assertSame(200, $exchange->status);
        $restrictedSession = $alice[Endpoints::SESSION];
        self::assertSame(['operation_status' => 'completed'], $this->data($this->request(
            $lostResponse, 'POST', '/auth/reset-session', ['reset_credential' => $credential], id: 'exchange-reset',
        )));
        self::assertTrue($this->request($alice, 'GET', '/auth/me')->payload['data']['must_change_password']);
        foreach (['/auth/csrf', '/auth/sessions', '/players/me', '/wallet/me/transactions', '/hands', '/admin/accounts'] as $path) {
            $this->assertCode('PASSWORD_CHANGE_REQUIRED', $this->request($alice, 'GET', $path));
        }
        $restrictedGuest = $this->request($alice, 'POST', '/guest-sessions', ['display_name' => 'Guest']);
        self::assertSame(403, $restrictedGuest->status);
        $this->assertCode('PASSWORD_CHANGE_REQUIRED', $restrictedGuest);
        self::assertSame([], $restrictedGuest->cookies);
        self::assertSame($restrictedSession, $alice[Endpoints::SESSION]);
        self::assertGreaterThanOrEqual(400, $this->request($alice, 'POST', '/auth/change-password', ['new_password' => 'short'])->status);
        self::assertTrue($this->request($alice, 'GET', '/auth/me')->payload['data']['must_change_password']);
        $newPassword = self::password();
        $changed = $this->request($alice, 'POST', '/auth/change-password', ['new_password' => $newPassword], id: 'change-once');
        self::assertSame(200, $changed->status);
        self::assertFalse($this->request($alice, 'GET', '/auth/me')->payload['data']['must_change_password']);
        self::assertSame($playerId, $this->request($alice, 'GET', '/players/me')->payload['data']['player_id']);
        $stale = [...$alice, Endpoints::SESSION => $restrictedSession];
        self::assertSame(401, $this->request($stale, 'GET', '/auth/me')->status);
        self::assertSame(200, $this->request($alice, 'POST', '/auth/logout')->status);
        self::assertSame(401, $this->request($alice, 'GET', '/auth/me')->status);

        $persisted = json_encode([
            $this->services->store->all('SELECT * FROM request_dedup'),
            $this->services->store->all('SELECT * FROM accounts'),
            $this->services->store->all('SELECT * FROM sessions'),
            $this->services->store->all('SELECT * FROM reset_credentials'),
            $this->services->store->all('SELECT * FROM invitations'),
            $this->services->audit->list(),
        ], JSON_THROW_ON_ERROR);
        foreach ([$invite, $password, $newPassword, $credential, $originalSession, $restrictedSession] as $secret) {
            self::assertFalse(str_contains($persisted, $secret), 'A raw secret was persisted.');
        }
    }

    public function testRateLimitPersistsFailedAuthenticationAttempts(): void
    {
        $jar = [];
        $this->request($jar, 'GET', '/auth/csrf');
        for ($i = 0; $i < 8; ++$i) {
            $this->assertCode('AUTH_INVALID_CREDENTIALS', $this->request($jar, 'POST', '/auth/login',
                ['username' => 'sample_rate', 'password' => self::password()]));
        }
        $blocked = $this->request($jar, 'POST', '/auth/login', ['username' => 'sample_rate', 'password' => self::password()]);
        $this->assertCode('RATE_LIMITED', $blocked);
        self::assertSame(429, $blocked->status);
        self::assertGreaterThan(0, (int) $blocked->headers['Retry-After']);
    }

    public function testAdminBindingsSettingsActivationAndPublicBotProjection(): void
    {
        [$admin] = $this->admin();
        $settings = $this->request($admin, 'GET', '/admin/settings');
        self::assertSame(100000, $settings->payload['data']['initial_chips']['value']);
        self::assertSame(400, $this->request($admin, 'PATCH', '/admin/settings', ['initial_chips' => '120000'])->status);
        $updated = $this->request($admin, 'PATCH', '/admin/settings', ['initial_chips' => 120000, 'guests_enabled' => false]);
        self::assertSame(120000, $updated->payload['data']['initial_chips']['value']);
        self::assertSame(false, $updated->payload['data']['guests_enabled']['value']);
        $browser = [];
        $this->request($browser, 'GET', '/auth/csrf');
        $this->assertCode('GUESTS_DISABLED', $this->request($browser, 'POST', '/guest-sessions', ['display_name' => 'Guest']));
        $params = [
            'entry_threshold' => .45, 'call_threshold' => .46, 'aggression' => .57,
            'raise_tendency' => .58, 'fold_pressure' => .34, 'value_bet' => .63,
            'bluff' => 0, 'semi_bluff' => .23, 'pot_fraction' => .55,
        ];
        $botData = ['display_name' => 'Synthetic Bot', 'personality' => 'balanced',
            'difficulty' => 'normal', 'avatar' => 'B', 'enabled' => true, 'parameters' => $params];
        $bot = $this->request($admin, 'POST', '/admin/bots', $botData, id: 'create-bot');
        self::assertSame(201, $bot->status, $bot->payload['error']['code'] ?? '');
        $botId = $bot->payload['data']['player_id'];
        $sameInput = $this->request($admin, 'POST', '/admin/bots',
            [...$botData, 'parameters' => [...$params, 'bluff' => 0.0]], id: 'create-bot');
        self::assertSame(201, $sameInput->status);
        self::assertSame($botId, $this->data($sameInput)['player_id']);
        self::assertSame(120000, $this->services->funds->wallet($botId)['balance']);
        $modified = $this->request($admin, 'PATCH', '/admin/bots/' . $botId, ['expected_version' => 1, 'difficulty' => 'hard']);
        self::assertSame(2, $modified->payload['data']['version']);
        $this->assertCode('VERSION_CONFLICT', $this->request($admin, 'PATCH', '/admin/bots/' . $botId,
            ['expected_version' => 1, 'difficulty' => 'easy']));
        $bots = $this->request($admin, 'GET', '/admin/bots');
        self::assertSame('balanced', $bots->payload['data'][0]['profile']['personality']);
        $public = $this->request($admin, 'GET', '/players/' . $botId . '/public-profile');
        self::assertSame('hard', $public->payload['data']['difficulty']);
        self::assertArrayNotHasKey('profile', $public->payload['data']);
        self::assertArrayNotHasKey('personality', $public->payload['data']);
        self::assertSame(200, $this->request($admin, 'GET', '/admin/player-stats?limit=1&player_id=' . $botId)->status);

        $created = $this->request($admin, 'POST', '/admin/accounts',
            ['username' => 'pending_player', 'display_name' => 'Pending', 'role' => 'player'], id: 'new-account');
        self::assertSame(201, $created->status, $created->payload['error']['code'] ?? '');
        $accountId = $created->payload['data']['account']['account_id'];
        self::assertTrue($created->payload['data']['account']['must_change_password']);
        self::assertIsString($created->payload['data']['reset_credential']);
        $safe = $this->request($admin, 'POST', '/admin/accounts',
            ['username' => 'pending_player', 'display_name' => 'Pending', 'role' => 'player'], id: 'new-account');
        self::assertSame(['operation_status' => 'completed'], $this->data($safe));
        $list = $this->request($admin, 'GET', '/admin/accounts?limit=1');
        self::assertCount(1, $list->payload['data']['items']);
        self::assertIsString($list->payload['data']['next_cursor']);
        self::assertStringEndsWith('Z', $list->payload['data']['items'][0]['created_at']);
        $status = '/admin/accounts/' . $accountId . '/status';
        self::assertSame(200, $this->request($admin, 'PATCH', $status, ['status' => 'disabled', 'reason' => 'Synthetic disable'])->status);
        self::assertSame(200, $this->request($admin, 'PATCH', $status, ['status' => 'active', 'reason' => 'Synthetic enable'])->status);
        $invite = $this->request($admin, 'POST', '/admin/invitations')->payload['data'];
        $revoke = $this->request($admin, 'DELETE', '/admin/invitations/' . $invite['id']);
        self::assertSame(200, $revoke->status, $revoke->payload['error']['code'] ?? '');
        $this->assertCode('INVALID_INVITATION', $this->request($browser, 'POST', '/registrations', [
            'username' => 'revoke_sample', 'display_name' => 'Sample', 'password' => self::password(),
            'invitation_code' => $invite['invitation_code'],
        ]));
    }

    public function testLastActiveAdminDisableIsRejectedWithoutRevokingSessionOrRecordingSuccess(): void
    {
        [$jar, , $account] = $this->admin();
        $accountId = $account['account_id'];
        $accountState = fn (): ?array => $this->services->store->one(
            'SELECT status,auth_generation FROM accounts WHERE id=?', [$accountId],
        );
        $before = $accountState();
        $requestId = 'last-admin-disable';
        $response = $this->request($jar, 'PATCH', '/admin/accounts/' . $accountId . '/status',
            ['status' => 'disabled', 'reason' => 'Test administrator availability'], id: $requestId);
        $after = $accountState();
        $activeAdmins = $this->services->store->one("SELECT count(*) AS total FROM accounts WHERE role='admin' AND status='active'")['total'];
        $afterAuth = $this->request($jar, 'GET', '/auth/me');
        self::assertSame(409, $response->status, sprintf(
            'Account status %s; active admins %d; generation %d → %d; existing session HTTP %d.',
            $after['status'], $activeAdmins, $before['auth_generation'], $after['auth_generation'], $afterAuth->status,
        ));
        $this->assertCode('LAST_ACTIVE_ADMIN', $response);
        self::assertSame($before, $after);
        self::assertSame(1, $activeAdmins);
        self::assertSame(200, $afterAuth->status);
        self::assertSame($accountId, $afterAuth->payload['data']['account_id']);
        self::assertSame(['revoked_at' => null], $this->services->store->one(
            'SELECT revoked_at FROM sessions WHERE account_id=?', [$accountId],
        ));
        self::assertNull($this->services->store->one('SELECT result_code FROM request_dedup WHERE request_id=?', [$requestId]));
        self::assertNull($this->services->store->one('SELECT action FROM admin_audit_logs WHERE request_id=?', [$requestId]));
        self::assertSame(200, $this->request($jar, 'GET', '/admin/accounts')->status);
    }

    public function testLastActiveAdminMayDisableAnOrdinaryAccountAndRevokeItsSession(): void
    {
        [$admin] = $this->admin();
        $invitation = $this->request($admin, 'POST', '/admin/invitations')->payload['data'];
        $player = [];
        $password = self::password();
        $this->request($player, 'GET', '/auth/csrf');
        $registration = $this->request($player, 'POST', '/registrations', [
            'username' => 'ordinary_account', 'display_name' => 'Ordinary account', 'password' => $password,
            'invitation_code' => $invitation['invitation_code'],
        ]);
        self::assertSame(201, $registration->status);
        self::assertSame(200, $this->request($player, 'POST', '/auth/login', [
            'username' => 'ordinary_account', 'password' => $password,
        ])->status);
        $accountId = $registration->payload['data']['account_id'];
        $response = $this->request($admin, 'PATCH', '/admin/accounts/' . $accountId . '/status', [
            'status' => 'disabled', 'reason' => 'Test ordinary account status',
        ]);
        self::assertSame(200, $response->status);
        self::assertSame('disabled', $response->payload['data']['status']);
        self::assertSame(401, $this->request($player, 'GET', '/auth/me')->status);
        self::assertSame(200, $this->request($admin, 'GET', '/admin/accounts')->status);
    }

    public function testRegistrationSettingControlsOnlyInvitationFreeRegistration(): void
    {
        [$admin] = $this->admin();
        $guest = [];
        $this->request($guest, 'GET', '/auth/csrf');
        $registration = static fn (string $username): array => [
            'username' => $username, 'display_name' => 'Registration Matrix', 'password' => self::password(),
        ];
        $issue = fn (): array => $this->data($this->request($admin, 'POST', '/admin/invitations'));
        $this->assertCode('REGISTRATION_CLOSED', $this->request($guest, 'POST', '/registrations', $registration('without_closed')));
        $closed = $issue();
        $invited = $this->request($guest, 'POST', '/registrations',
            [...$registration('with_closed'), 'invitation_code' => $closed['invitation_code']]);
        self::assertSame(201, $invited->status);

        try {
            self::assertSame(200, $this->request($admin, 'PATCH', '/admin/settings', ['registration_open' => true])->status);
            self::assertSame(201, $this->request($guest, 'POST', '/registrations', $registration('without_open'))->status);
            $open = $issue();
            self::assertSame(201, $this->request($guest, 'POST', '/registrations',
                [...$registration('with_open'), 'invitation_code' => $open['invitation_code']])->status);
            $expired = $issue();
            $this->services->store->execute('UPDATE invitations SET created_at=?,expires_at=? WHERE id=?',
                [$this->clock->time - 10, $this->clock->time, $expired['id']]);
            $revoked = $issue();
            self::assertSame(200, $this->request($admin, 'DELETE', '/admin/invitations/' . $revoked['id'])->status);
            foreach ([bin2hex(random_bytes(32)), $expired['invitation_code'], $closed['invitation_code'], $revoked['invitation_code']] as $index => $code) {
                $reply = $this->request($guest, 'POST', '/registrations',
                    [...$registration('invalid_invite_' . $index), 'invitation_code' => $code]);
                self::assertSame(422, $reply->status);
                $this->assertCode('INVALID_INVITATION', $reply);
            }
            self::assertSame(4, $this->services->store->one('SELECT COUNT(*) AS count FROM wallets')['count']);
            self::assertSame(2, $this->services->store->one('SELECT COUNT(*) AS count FROM invitations WHERE used_count=1')['count']);
        } finally {
            $this->request($admin, 'PATCH', '/admin/settings', ['registration_open' => false]);
        }
    }

    public function testWalletAdjustmentBindsOptionalExpectedActorBeforeReplayOrMutation(): void
    {
        [$first, , $account] = $this->admin();
        $created = $this->data($this->request($first, 'POST', '/admin/accounts', [
            'username' => 'second_wallet_admin', 'display_name' => 'Second Wallet Admin', 'role' => 'admin',
        ]));
        $second = [];
        $this->request($second, 'GET', '/auth/csrf');
        self::assertSame(200, $this->request($second, 'POST', '/auth/reset-session', [
            'reset_credential' => $created['reset_credential'],
        ])->status);
        $password = self::password();
        self::assertSame(200, $this->request($second, 'POST', '/auth/change-password', ['new_password' => $password])->status);
        self::assertSame(200, $this->request($second, 'POST', '/auth/reauthenticate', ['password' => $password])->status);
        $path = '/admin/wallet-adjustments';
        $body = ['player_id' => $account['player_id'], 'amount' => 200, 'reason' => 'Bound wallet fixture'];
        $key = 'bound-wallet-request';
        $bound = $this->request($first, 'POST', $path, $body, id: $key, expectedAccount: $account['account_id']);
        self::assertSame(201, $bound->status);
        $foreign = $this->request($second, 'POST', $path, $body, id: $key, expectedAccount: $account['account_id']);
        self::assertSame(403, $foreign->status);
        $this->assertCode('FORBIDDEN', $foreign);
        $legacy = $this->request($first, 'POST', $path, $body, id: $key);
        self::assertSame($this->data($bound), $this->data($legacy));
        $this->services->store->execute('DELETE FROM request_dedup WHERE request_id=?', [$key]);
        $permanent = $this->request($first, 'POST', $path, $body, id: $key, expectedAccount: $account['account_id']);
        self::assertSame($this->data($bound), $this->data($permanent));
        self::assertSame(100_200, $this->services->funds->wallet($account['player_id'])['balance']);
        self::assertSame(1, $this->services->store->one(
            "SELECT COUNT(*) AS count FROM admin_audit_logs WHERE action='wallet.adjust' AND request_id=?", [$key],
        )['count']);
    }

    private function newApi(string $origin, bool $loopback = false): Api
    {
        $s = $this->services;
        return new Api(new Endpoints($s->auth, $s->identity, $s->funds, $s->history, $s->settings, $s->bots, $s->audit, $s->clock, $s->adminRead),
            $s->auth, $s->rateLimiter, new RequestDedup($s->store, $s->clock, $s->requestKey), $s->audit, $origin, $loopback);
    }

    private function admin(): array
    {
        $password = self::password();
        $account = $this->services->identity->bootstrapAdmin('sample_admin', 'Admin', $password);
        $jar = [];
        $this->request($jar, 'GET', '/auth/csrf');
        self::assertSame(200, $this->request($jar, 'POST', '/auth/login', ['username' => 'sample_admin', 'password' => $password])->status);
        return [$jar, $password, $account];
    }

    public function testPasswordPolicyAppliesToNewPasswordsAndKeepsLoginAndSessionRotation(): void
    {
        [$admin] = $this->admin();
        $invitation = $this->data($this->request($admin, 'POST', '/admin/invitations'))['invitation_code'];
        $jar = [];
        $this->request($jar, 'GET', '/auth/csrf');
        $fields = ['username' => 'six_chars', 'display_name' => 'Six chars', 'invitation_code' => $invitation];
        $message = '新密码须至少包含 6 个字符，最多 72 个 UTF-8 字节，且不能包含空字符（NUL）。';
        foreach (['', str_repeat('界', 5), str_repeat('界', 24) . 'a', "abcdef\0"] as $invalid) {
            $response = $this->request($jar, 'POST', '/registrations', $fields + ['password' => $invalid]);
            self::assertSame(400, $response->status);
            $this->assertCode('INVALID_PASSWORD', $response);
            self::assertSame($message, $response->payload['error']['message']);
        }
        $previous = 'abcdef';
        self::assertSame(201, $this->request($jar, 'POST', '/registrations', $fields + ['password' => $previous])->status);
        $login = ['username' => $fields['username'], 'password' => $previous];
        self::assertSame(200, $this->request($jar, 'POST', '/auth/login', $login)->status);
        $stale = $jar;
        $invalidChange = $this->request($jar, 'POST', '/auth/change-password', [
            'current_password' => $previous, 'new_password' => str_repeat('🂡', 5),
        ]);
        $this->assertCode('INVALID_PASSWORD', $invalidChange);
        self::assertSame($message, $invalidChange->payload['error']['message']);
        $replacement = str_repeat('🂡', 6);
        self::assertSame(200, $this->request($jar, 'POST', '/auth/change-password', [
            'current_password' => $previous, 'new_password' => $replacement,
        ])->status);
        self::assertSame(401, $this->request($stale, 'GET', '/players/me')->status);
        $this->assertCode('AUTH_INVALID_CREDENTIALS', $this->request($jar, 'POST', '/auth/login', $login));
        self::assertSame(200, $this->request($jar, 'POST', '/auth/login', [
            'username' => $fields['username'], 'password' => $replacement,
        ])->status);
    }

    private static function password(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function request(
        array &$jar,
        string $method,
        string $path,
        array $body = [],
        ?string $id = null,
        ?string $csrf = null,
        string $contentType = 'application/json',
        ?string $raw = null,
        string $origin = self::ORIGIN,
        ?string $expectedAccount = null,
    ): Response {
        $headers = ['origin' => $origin, 'x-request-id' => $id ?? 'http-test-' . ++$this->requestSequence];
        if ($expectedAccount !== null) {
            $headers['x-expected-account-id'] = $expectedAccount;
        }
        if ($method !== 'GET') {
            $anonymous = in_array($path, ['/auth/login', '/auth/reset-session', '/guest-sessions', '/registrations'], true);
            $cookieName = $anonymous ? Endpoints::PREAUTH_CSRF : Endpoints::CSRF;
            $headers['x-csrf-token'] = $csrf ?? ($jar[$cookieName] ?? '');
            $headers['content-type'] = $contentType;
        }
        $encoded = $raw ?? ($method === 'GET' || $method === 'DELETE' ? ''
            : json_encode((object) $body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $response = $this->api->handle(new Request($method, '/api/v1' . $path, $headers, $jar, $encoded, '127.0.0.1', true));
        foreach ($response->cookies as $cookie) {
            [$key, $value] = explode('=', explode(';', $cookie, 2)[0], 2);
            if ($value === '') {
                unset($jar[$key]);
            } else {
                $jar[$key] = rawurldecode($value);
            }
        }
        return $response;
    }

    private function data(Response $response): array
    {
        return (array) $response->payload['data'];
    }

    private function assertCode(string $expected, Response $response): void
    {
        self::assertSame($expected, $response->payload['error']['code'] ?? null);
    }
}
