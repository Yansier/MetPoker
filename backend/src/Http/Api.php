<?php

declare(strict_types=1);

namespace MetPoker\Http;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Identity\AuthService;
use MetPoker\Application\Identity\Principal;
use MetPoker\Application\Identity\RateLimiter;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Application\Persistence\RequestDedup;
use MetPoker\Infrastructure\Realtime\BridgeClient;

final class Api
{
    private const U_ROUTES = ['auth_me', 'change_password', 'logout'];

    public function __construct(
        private readonly Endpoints $endpoints,
        private readonly AuthService $auth,
        private readonly RateLimiter $rateLimiter,
        private readonly RequestDedup $dedup,
        private readonly Audit $audit,
        private readonly string $origin,
        private readonly bool $testingLoopback = false,
        private readonly ?BridgeClient $rooms = null,
    ) {
        $parts = parse_url($origin);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || isset($parts['path'])
            || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])
            || preg_match('/[\x00-\x20\x7f]/', $origin) === 1
            || ($parts['scheme'] !== 'https' && !($testingLoopback && $parts['scheme'] === 'http'
                && Request::isLoopback($parts['host'])))) {
            throw new \InvalidArgumentException('A single HTTPS origin or explicit test loopback origin is required.');
        }
    }

    public function handle(Request $request): Response
    {
        $requestId = bin2hex(random_bytes(16));
        try {
            $write = $request->method !== 'GET';
            $requestId = $request->requestId($write);
            $this->transport($request, $write);
            [$path, $queryString] = $request->target();
            if ($this->rooms !== null && ($room = RoomRoute::match($request->method, $path)) !== null) {
                return $this->room($room, $request, $queryString, $write, $requestId);
            }
            $route = Route::match($request->method, $path);
            [$who, $current] = $this->authorize($request, $route, $write);
            $query = $route->query($queryString);
            $fields = $route->body($request->json());
            $this->limit($request, $route, $who, $fields);

            if ($route->name === 'csrf') {
                $result = $this->endpoints->csrf($request, $current);
            } elseif (!$write && $who !== null) {
                $result = ['status' => $route->successStatus, 'data' => $this->endpoints->get($route, $who, $query)];
            } elseif ($who !== null) {
                $result = $this->write($request, $route, $who, $current, $fields, $requestId);
            } else {
                throw new ApplicationError('AUTH_REQUIRED', 401);
            }
            return new Response(
                $result['status'],
                ['data' => self::utcFields($result['data']), 'meta' => ['request_id' => $requestId]],
                $result['cookies'] ?? [],
            );
        } catch (ApplicationError $error) {
            return self::failure($error, $requestId);
        } catch (\Throwable) {
            return self::failure(new ApplicationError('INTERNAL_ERROR', 500), $requestId);
        }
    }

    private function room(RoomRoute $route, Request $request, string $query, bool $write, string $requestId): Response
    {
        $session = $request->cookie(Endpoints::SESSION);
        $guest = $request->cookie(Endpoints::GUEST);
        $actor = $this->auth->principal($session, $guest, touchSession: false)
            ?? throw new ApplicationError('AUTH_REQUIRED', 401);
        if ($actor->kind === 'restricted') {
            throw new ApplicationError('PASSWORD_CHANGE_REQUIRED', 403);
        }
        if ($route->admin) {
            $this->auth->assertAdmin($actor);
        }
        if ($write) {
            $this->auth->assertCsrf($actor, $request->cookie(Endpoints::CSRF) ?? '', $request->header('x-csrf-token') ?? '');
        }
        if ($query !== '') {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        $fields = $route->fields($request->json());
        $credential = ($actor->kind === 'guest' ? $guest : $session) ?? throw new ApplicationError('AUTH_REQUIRED', 401);
        // The worker must be free to take its own write lock when it receives the command.
        $data = $this->rooms->call($actor, $credential, $route->type, $route->id, $fields, $requestId);
        return new Response($route->status, ['data' => self::utcFields($data), 'meta' => ['request_id' => $requestId]]);
    }

    private function transport(Request $request, bool $write): void
    {
        if (!$request->https && !($this->testingLoopback && $request->loopbackServer
            && Request::isLoopback($request->remoteAddress) && str_starts_with($this->origin, 'http://'))) {
            throw new ApplicationError('HTTPS_REQUIRED', 400);
        }
        $origin = $request->header('origin');
        if (($write || $origin !== null) && $origin !== $this->origin) {
            throw new ApplicationError('ORIGIN_NOT_ALLOWED', 403);
        }
    }

    /** @return array{?Principal, ?Principal} */
    private function authorize(Request $request, Route $route, bool $write): array
    {
        $session = $request->cookie(Endpoints::SESSION);
        $guest = $request->cookie(Endpoints::GUEST);
        $preauth = $request->cookie(Endpoints::PREAUTH);
        $current = $this->auth->principal($session, $guest, $preauth, touchSession: $route->name !== 'auth_me');
        if ($current?->kind === 'restricted' && !in_array($route->name, self::U_ROUTES, true)) {
            throw new ApplicationError('PASSWORD_CHANGE_REQUIRED', 403);
        }

        if ($route->scope === 'bootstrap') {
            return [$current, $current];
        }
        if ($route->scope === 'preauth') {
            $who = $preauth === null ? null : $this->auth->anonymous($preauth);
            if ($who === null) {
                throw new ApplicationError('CSRF_INVALID', 403);
            }
        } else {
            $who = $current;
            if ($who === null || $who->kind === 'anonymous') {
                throw new ApplicationError('AUTH_REQUIRED', 401);
            }
            if ($route->scope === 'guest' && $who->kind !== 'guest') {
                throw new ApplicationError('FORBIDDEN', 403);
            }
            if ($who->kind === 'guest' && $route->scope !== 'guest') {
                throw new ApplicationError('FORBIDDEN', 403);
            }
            if ($route->scope === 'admin') {
                $this->auth->assertAdmin($who);
                $expectedAccount = $route->name === 'wallet_adjustment' ? $request->header('x-expected-account-id') : null;
                if ($expectedAccount !== null && $expectedAccount !== $who->accountId) {
                    throw new ApplicationError('FORBIDDEN', 403);
                }
            } elseif ($route->scope !== 'guest') {
                $this->auth->assertAuthenticated($who, $route->scope === 'account');
            }
        }
        if ($write) {
            $csrfName = $route->scope === 'preauth' ? Endpoints::PREAUTH_CSRF : Endpoints::CSRF;
            $this->auth->assertCsrf($who, $request->cookie($csrfName) ?? '', $request->header('x-csrf-token') ?? '');
        }
        if ($route->name === 'create_guest' && $current?->kind === 'authenticated') {
            throw new ApplicationError('ACTIVE_PLAYER_SESSION', 409);
        }
        if ($route->name === 'revoke_session') {
            $this->auth->assertOwnSession($who, $route->resource ?? '');
        }
        return [$who, $current];
    }

    private function limit(Request $request, Route $route, ?Principal $who, array $body): void
    {
        $ip = filter_var($request->remoteAddress, FILTER_VALIDATE_IP) === false ? 'unknown' : $request->remoteAddress;
        if ($route->scope === 'admin' && $who !== null) {
            $this->rateLimiter->consume('admin_ip', $ip, 300, 60);
            $this->rateLimiter->consume('admin_account', $who->principalId, 120, 60);
            return;
        }
        switch ($route->name) {
            case 'csrf':
                $this->rateLimiter->consume('csrf_ip', $ip, 60, 60);
                break;
            case 'login':
                $this->rateLimiter->consume('login_ip', $ip, 30, 60);
                $this->rateLimiter->consume('login_username', $body['username'], 8, 60);
                break;
            case 'reset_session':
            case 'create_guest':
                $this->rateLimiter->consume($route->name . '_ip', $ip, 12, 60);
                break;
            case 'register':
                $this->rateLimiter->consume('registration_ip', $ip, 12, 3_600);
                break;
            case 'reauthenticate':
            case 'change_password':
                if ($who !== null) {
                    $this->rateLimiter->consume($route->name . '_account', $who->principalId, 12, 60);
                }
                break;
        }
    }

    private function write(
        Request $request,
        Route $route,
        Principal $who,
        ?Principal $current,
        array $fields,
        string $requestId,
    ): array {
        try {
            return $this->dedup->run(
                $who->principalId,
                $requestId,
                $request->method,
                $route->name,
                ['resource' => $route->resource, 'fields' => $fields],
                $route->secretResponse,
                function () use ($request, $route, $who): void {
                    [$fresh] = $this->authorize($request, $route, true);
                    if ($fresh?->principalId !== $who->principalId || $fresh->sessionId !== $who->sessionId) {
                        throw new ApplicationError('AUTH_REQUIRED', 401);
                    }
                },
                fn (): \Closure => $this->endpoints->prepare($route, $who, $current, $fields, $requestId, $request),
            );
        } catch (ApplicationError $error) {
            if ($error->errorCode === 'IDEMPOTENCY_KEY_REUSED') {
                $this->audit->record('system', null, 'http_idempotency_conflict', 'request', null, [], $requestId);
            }
            throw $error;
        }
    }

    public static function failure(ApplicationError $error, string $requestId): Response
    {
        $code = $error->errorCode;
        $message = match ($code) {
            'VALIDATION_ERROR', 'BAD_REQUEST' => '请求参数不正确。',
            'AUTH_REQUIRED' => '请先登录。',
            'AUTH_INVALID_CREDENTIALS' => '用户名或密码不正确。',
            'INVALID_PASSWORD' => '新密码须至少包含 6 个字符，最多 72 个 UTF-8 字节，且不能包含空字符（NUL）。',
            'FORBIDDEN', 'ORIGIN_NOT_ALLOWED', 'CSRF_INVALID' => '请求未获授权。',
            'PASSWORD_CHANGE_REQUIRED' => '需要先更新密码。',
            'REAUTHENTICATION_REQUIRED' => '请重新验证密码。',
            'ACTIVE_PLAYER_SESSION' => '当前已登录，请先退出后再创建游客会话。',
            'LAST_ACTIVE_ADMIN' => '必须保留至少一个活跃管理员。',
            'RESOURCE_NOT_FOUND', 'NOT_FOUND' => '未找到该资源。',
            'IDEMPOTENCY_KEY_REUSED' => '请求标识已用于不同的请求。',
            'RATE_LIMITED' => '请求过于频繁，请稍后重试。',
            'DATABASE_BUSY', 'SERVICE_RECOVERING' => '服务暂不可用，请稍后重试。',
            'REQUEST_TOO_LARGE' => '请求内容超过大小限制。',
            'UNSUPPORTED_MEDIA_TYPE' => '请求需要使用 JSON。',
            'HTTPS_REQUIRED' => '请通过 HTTPS 访问。',
            default => '无法完成请求。',
        };
        $details = [];
        foreach (['retry_after', 'current_version', 'minimum', 'maximum'] as $field) {
            if (is_int($error->details[$field] ?? null)) {
                $details[$field] = $error->details[$field];
            }
        }
        $headers = in_array($error->status, [429, 503], true)
            ? ['Retry-After' => (string) max(1, min(3_600, $details['retry_after'] ?? 1))]
            : [];
        return new Response($error->status, [
            'error' => ['code' => $code, 'message' => $message, 'details' => (object) $details],
            'meta' => ['request_id' => $requestId],
        ], headers: $headers);
    }

    /** Use explicit timestamp keys only. User IDs, money and other integers retain their type. */
    private static function utcFields(mixed $data): mixed
    {
        if (!is_array($data) && !$data instanceof \stdClass) {
            return $data;
        }
        $converted = [];
        foreach ((array) $data as $key => $value) {
            $converted[$key] = is_int($value) && in_array($key, [
                'created_at', 'updated_at', 'issued_at', 'expires_at', 'last_seen_at', 'reauthenticated_at',
                'started_at', 'settled_at', 'used_at', 'revoked_at', 'consumed_at', 'committed_at',
            ], true) ? gmdate('Y-m-d\TH:i:s\Z', $value) : self::utcFields($value);
        }
        return $data instanceof \stdClass ? (object) $converted : $converted;
    }
}
