<?php

declare(strict_types=1);

namespace MetPoker\Http;

use MetPoker\Application\Admin\AdminReadService;
use MetPoker\Application\Admin\BotAdminService;
use MetPoker\Application\Admin\SettingsService;
use MetPoker\Application\ApplicationError;
use MetPoker\Application\Funds\FundsService;
use MetPoker\Application\Funds\HistoryService;
use MetPoker\Application\Identity\AuthService;
use MetPoker\Application\Identity\IdentityService;
use MetPoker\Application\Identity\Principal;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Application\Persistence\Clock;

/** Binds public HTTP fields to application use cases. It has no database or game-engine access. */
final class Endpoints
{
    public const SESSION = 'metpoker_session';
    public const GUEST = 'metpoker_guest';
    public const PREAUTH = 'metpoker_preauth';
    public const CSRF = 'metpoker_csrf';
    public const PREAUTH_CSRF = 'metpoker_preauth_csrf';

    public function __construct(
        private readonly AuthService $auth,
        private readonly IdentityService $identity,
        private readonly FundsService $funds,
        private readonly HistoryService $history,
        private readonly SettingsService $settings,
        private readonly BotAdminService $bots,
        private readonly Audit $audit,
        private readonly Clock $clock,
        private readonly AdminReadService $adminRead,
    ) {
    }

    public function csrf(Request $request, ?Principal $principal): array
    {
        $bootstrap = $this->auth->bootstrap($request->cookie(self::PREAUTH));
        $cookies = [
            $this->cookie(self::PREAUTH, $bootstrap['token'], $bootstrap['expires_at'], $request, true),
            $this->cookie(self::PREAUTH_CSRF, $bootstrap['csrf_token'], $bootstrap['expires_at'], $request, false),
        ];
        $data = ['csrf_token' => $bootstrap['csrf_token'], 'expires_at' => self::utc($bootstrap['expires_at'])];
        if ($principal !== null && $principal->kind !== 'anonymous') {
            $type = $principal->kind === 'guest' ? self::GUEST : self::SESSION;
            $token = $request->cookie($type) ?? throw new ApplicationError('AUTH_REQUIRED', 401);
            $activeCsrf = $this->auth->csrfForToken($token);
            $cookies[] = $this->cookie(self::CSRF, $activeCsrf, $principal->expiresAt, $request, false);
            $data = [
                'csrf_token' => $activeCsrf,
                'expires_at' => self::utc($principal->expiresAt),
                'preauth_csrf_token' => $bootstrap['csrf_token'],
                'preauth_expires_at' => self::utc($bootstrap['expires_at']),
            ];
        }
        return ['status' => 200, 'data' => $data, 'cookies' => $cookies];
    }

    public function get(Route $route, Principal $who, array $query): mixed
    {
        return match ($route->name) {
            'auth_me' => $this->auth->me($who),
            'guest_me' => $this->auth->guestProfile($who),
            'sessions' => $this->auth->sessions($who, $query['limit'], $query['offset']),
            'player_me' => $this->ownProfile($who),
            'public_player' => $this->publicProfile(self::resource($route)),
            'wallet_ledger' => $this->funds->walletLedger(self::player($who), $query['limit'], $query['offset']),
            'hand_list' => $this->history->listHands(self::player($who), $query['limit'], $query['cursor']),
            'hand_detail' => $this->history->handDetail(self::player($who), self::resource($route))
                ?? throw new ApplicationError('RESOURCE_NOT_FOUND', 404),
            'admin_overview' => $this->adminRead->overview(),
            'admin_room' => $this->adminRead->room(self::resource($route)),
            'admin_wallet' => [
                ...$this->identity->publicProfile(self::resource($route)),
                'wallet' => $this->funds->wallet(self::resource($route)),
            ],
            'admin_accounts' => $this->identity->accounts($who, $query['cursor'], $query['limit']),
            'invitations' => $this->identity->invitations($who, $query['cursor'], $query['limit']),
            'bots' => $this->bots->list($query['limit'], $query['offset']),
            'admin_ledger' => $this->funds->adminLedger(
                $query['player_id'], $query['type'], $query['from'], $query['to'], $query['limit'], $query['offset'],
            ),
            'admin_statistics' => $this->funds->adminStatistics($query['player_id'], $query['limit'], $query['offset']),
            'settings' => $this->settings->all(),
            'audit_logs' => $this->audit->list($query['limit'], $query['offset']),
            default => throw new \LogicException('Unbound read route.'),
        };
    }

    /** @return \Closure():array{status:int,data:mixed,cookies?:list<string>} */
    public function prepare(
        Route $route,
        Principal $who,
        ?Principal $current,
        array $fields,
        string $requestId,
        Request $request,
    ): \Closure {
        $prepared = match ($route->name) {
            'login' => $this->auth->prepareLogin($fields['username'], $fields['password'], $current),
            'change_password' => $this->auth->prepareChangePassword($who, $fields['current_password'] ?? null, $fields['new_password']),
            'reauthenticate' => $this->auth->prepareReauthenticate($who, $fields['password']),
            'register' => $this->identity->prepareRegistration(
                $fields['username'], $fields['display_name'], $fields['password'], $fields['invitation_code'] ?? null,
            ),
            'create_account' => $this->identity->prepareAdminAccount(
                $who, $fields['username'], $fields['display_name'], $fields['role'], $requestId,
            ),
            default => null,
        };

        return function () use ($route, $who, $fields, $requestId, $request, $prepared): array {
            $outcome = match ($route->name) {
                'login', 'change_password', 'reauthenticate' => $this->issuedSession($prepared(), $request, false),
                'reset_session' => $this->issuedSession($this->auth->exchangeReset($fields['reset_credential']), $request, false),
                'create_guest' => $this->issuedSession($this->auth->createGuest($fields['display_name']), $request, true),
                'logout' => $this->logout($who, $request),
                'guest_logout' => $this->logoutGuest($who, $request),
                'revoke_session' => $this->revokeSession($who, self::resource($route), $request),
                default => ['data' => $this->mutation($route, $who, $fields, $requestId, $prepared)],
            };
            return ['status' => $route->successStatus, ...$outcome];
        };
    }

    private function mutation(Route $route, Principal $who, array $fields, string $requestId, ?\Closure $prepared): mixed
    {
        return match ($route->name) {
            'register', 'create_account' => $prepared(),
            'update_player_me' => $this->identity->updateNickname($who, $fields['display_name'], $requestId),
            'account_status' => $this->identity->setAccountStatus(
                $who, self::resource($route), $fields['status'], $fields['reason'], $requestId,
            ),
            'account_reset' => $this->identity->issueReset($who, self::resource($route), $fields['reason'], $requestId),
            'create_invitation' => $this->identity->issueInvitation($who, $requestId),
            'revoke_invitation' => $this->identity->revokeInvitation($who, self::resource($route), $requestId),
            'create_bot' => $this->bots->create($fields, self::account($who), $requestId),
            'update_bot' => $this->bots->update(self::resource($route), $fields, self::account($who), $requestId),
            'wallet_adjustment' => $this->funds->adminAdjust(
                self::account($who), $fields['player_id'], $fields['amount'], $fields['reason'], $requestId, $this->clock->now(),
            ),
            'update_settings' => $this->settings->update($fields, self::account($who), $requestId),
            default => throw new \LogicException('Unbound mutation route.'),
        };
    }

    private function issuedSession(array $issue, Request $request, bool $guest): array
    {
        $expires = $issue['expires_at'];
        $tokenCookie = $guest ? self::GUEST : self::SESSION;
        return [
            'data' => [
                $guest ? 'guest' : 'account' => $issue[$guest ? 'guest' : 'account'],
                'csrf_token' => $issue['csrf_token'],
                'expires_at' => self::utc($expires),
            ],
            'cookies' => [
                $this->cookie($tokenCookie, $issue['token'], $expires, $request, true),
                $this->cookie(self::CSRF, $issue['csrf_token'], $expires, $request, false),
            ],
        ];
    }

    private function logout(Principal $who, Request $request): array
    {
        $this->auth->logout($who);
        return ['data' => ['ok' => true], 'cookies' => $this->clearSession($request)];
    }

    private function revokeSession(Principal $who, string $id, Request $request): array
    {
        $this->auth->revokeSession($who, $id);
        return ['data' => ['ok' => true], 'cookies' => $id === $who->sessionId ? $this->clearSession($request) : []];
    }

    private function logoutGuest(Principal $who, Request $request): array
    {
        $this->auth->logoutGuest($who);
        return ['data' => ['ok' => true], 'cookies' => [
            $this->cookie(self::GUEST, '', 0, $request, true),
            $this->cookie(self::CSRF, '', 0, $request, false),
        ]];
    }

    private function clearSession(Request $request): array
    {
        return [
            $this->cookie(self::SESSION, '', 0, $request, true),
            $this->cookie(self::CSRF, '', 0, $request, false),
        ];
    }

    private function ownProfile(Principal $who): array
    {
        $playerId = self::player($who);
        return [
            ...$this->identity->ownProfile($who),
            'wallet' => $this->funds->wallet($playerId),
            'statistics' => $this->funds->statistics($playerId),
        ];
    }

    private function publicProfile(string $player): array
    {
        $statistics = $this->funds->statistics($player);
        return [
            ...$this->identity->publicProfile($player),
            'statistics' => array_intersect_key($statistics, array_flip([
                'hands_played', 'hands_won', 'split_pot_hands', 'win_rate', 'net_game_profit',
                'max_win', 'max_loss', 'peak_assets', 'hand_types',
            ])),
        ];
    }

    private static function player(Principal $who): string
    {
        return $who->playerId ?? throw new ApplicationError('FORBIDDEN', 403);
    }

    private static function account(Principal $who): string
    {
        return $who->accountId ?? throw new ApplicationError('FORBIDDEN', 403);
    }

    private static function resource(Route $route): string
    {
        return $route->resource ?? throw new \LogicException('Expected the bound resource.');
    }

    private function cookie(string $name, string $value, int $expires, Request $request, bool $httpOnly): string
    {
        return $name . '=' . rawurlencode($value)
            . ($httpOnly ? '; Path=/api/v1' : '; Path=/')
            . '; Max-Age=' . max(0, $expires - $this->clock->now())
            . '; Expires=' . gmdate('D, d M Y H:i:s', $expires) . ' GMT'
            . '; SameSite=Lax' . ($httpOnly ? '; HttpOnly' : '') . ($request->https ? '; Secure' : '');
    }

    private static function utc(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}
