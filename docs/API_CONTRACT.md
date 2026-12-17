# HTTP API 契约

## 1. 通用约定

基址 `/api/v1`，JSON UTF-8，HTTPS only。字段使用 `snake_case`；时间为 UTC ISO-8601；金额为 JSON 整数，禁止浮点和数字字符串。成功响应：`{"data": ..., "meta": {"request_id": "..."}}`；错误响应：`{"error":{"code":"...","message":"中文安全提示","details":{}},"meta":{"request_id":"..."}}`。

修改请求必须带 `X-Request-ID`；去重唯一键为 `(principal_id, request_id)`，资金结算等业务键另行保证全局唯一。影响活跃房间/座位/桌栈的 HTTP 写请求必须转入权威房间命令邮箱，不得直接改表。金额为不超过 `1_000_000_000_000` 的安全整数。

浏览器认证使用 `Secure; HttpOnly; SameSite=Lax` 会话 Cookie；所有非 GET 请求要求 CSRF 双提交令牌/自定义头并校验 Origin。登录、邀请和管理接口限速。WebSocket 通过短时一次性票据连接，不在 URL 长期携带会话令牌。

Phase 2A 要求修改请求使用 `X-CSRF-Token`、精确匹配允许的 Origin，并提交 `X-Request-ID`。POST/PATCH 使用 `application/json` 对象，请求体上限 16 KiB。分页默认 25、最多 100，offset 上限为 100,000。去重绑定当前授权主体，有效 24 小时，复用结果前须重新检查权限。请求指纹用专用密钥 HMAC，涵盖方法、资源和归一化字段。秘密签发重试返回 `{"operation_status":"completed"}`，且不重复设置 Cookie。丢失首次秘密响应时，可撤销邀请或重新签发重置。丢失登录或游客响应可重新获取预认证凭证后以新请求 ID 签发。撤销的旧 Cookie 不能用于重放。

## 2. 权限符号

- `U`：已认证但必须改密的受限账号，只能读取必要自身认证状态、改密和登出。
- `P`：已登录且未禁用、已完成强制改密的普通/管理员账号。
- `A`：管理员，后端逐接口验证；管理员参局仍只拥有 P 的牌局权限。
- `G`：有效游客 principal；仅能在获授权的练习房使用临时资源。
- `O`：服务端验证的房主 principal，可为注册账号或练习房游客，不等于管理员/旁观者。
- `Self`：只能操作/读取当前主体。

## 3. 身份与会话接口

| 方法与路径 | 权限 | 请求/结果要点 |
|---|---|---|
| `GET /auth/csrf` | 匿名/P/G | 建立短期预认证主体并返回主体绑定 CSRF token。已认证主体可获得自己的令牌 |
| `POST /auth/login` | 预认证 | username/password，轮换会话，返回自身账号投影与 CSRF token |
| `POST /auth/logout` | U/P | 撤销当前受限或完整会话 |
| `POST /auth/reset-session` | 预认证 | 用 reset_credential 一次性兑换 U 会话，期限不超过原凭证 |
| `POST /auth/change-password` | U/P | P 提交 current_password/new_password。U 仅提交 new_password，使用已兑换授权。校验失败可在有效期内重试，成功后撤销旧授权并轮换完整会话 |
| `POST /auth/reauthenticate` | P | 提交 `password`，轮换会话并记录近期重新认证 |
| `GET /auth/me` | U/P | 被动检查最小账号状态、must_change_password。P 额外返回自己的非凭证 `session_id` 及 `recent_auth_seconds`，供前端清理和近期认证提示。该检查不刷新空闲期限，U 沿用最小投影 |
| `GET /auth/sessions` | P/Self | 自己的活跃完整会话安全元数据 |
| `DELETE /auth/sessions/{id}` | P/Self | 撤销指定自己的会话 |
| `POST /guest-sessions` | 预认证且开关启用，当前无 P 或 U | `display_name`，创建短时游客会话与临时 Guest Player。已有有效 P 返回 `409 ACTIVE_PLAYER_SESSION`，保留原会话与 CSRF Cookie |
| `GET /guest-sessions/me` | G/Self | 仅返回当前临时 `player_id`、`display_name`、`expires_at`。 |
| `DELETE /guest-sessions/me` | G/Self | 验证游客 CSRF，撤销当前游客会话并清除对应 Cookie。 |
| `POST /registrations` | 预认证及注册开关/有效邀请 | `username`、`display_name`、`password`、可选 `invitation_code`。邀请 7 天/一次，消费与 Account、Human Player 和初始钱包同事务 |

`registration_open` 默认 `false`，控制省略 `invitation_code` 的请求，关闭时返回 `403 REGISTRATION_CLOSED`。两个开关状态都接受有效邀请。调用方未填写邀请码时 MUST 省略该字段。提供邀请码时 MUST 通过现有校验及原子消费，无效、到期、已使用或撤销的邀请返回 `422 INVALID_INVITATION`。

注册的 `password` 和改密的 `new_password` MUST 至少包含 6 个 Unicode 码点，最多 72 个 UTF-8 字节，禁止 NUL，无字符组合要求。无效的新密码返回 `400 INVALID_PASSWORD`。登录、重新认证及验证 `current_password` 继续接受有效的既有账号密码，包括符合旧规则且少于 6 个字符的密码。

登录失败统一 `AUTH_INVALID_CREDENTIALS`。重置或禁用递增授权代际并撤销旧 HTTP 会话。重复重置撤销旧凭证和旧 U 授权。凭证兑换和成功改密分别只能提交一次。U 仅可查自身认证状态、改密和登出。WS 断连与当前手安全收尾由 Phase 2B 接入。

游客签发在写事务内重新检查当前会话，命中既有成功记录的重试也执行该检查。已有有效 P 时拒绝创建和重放，不发送 `Set-Cookie`。U 仍返回 `403 PASSWORD_CHANGE_REQUIRED`。

P 会话绝对有效 7 天、空闲有效 24 小时；预认证有效 1 小时，游客有效 24 小时，重置凭证有效 15 分钟。P 登录的密码校验开启 15 分钟近期认证窗口。从 U 升级的 P 需要单独重新认证才能调用管理接口。

P 的成功房间查询、合法命令、已授权重放、游戏动作和主动 WS 同步计入在线活动。每会话最多每 60 秒写一次。GET 遇短暂写争用仍可成功，之后的有效请求可再次尝试写入。后台广播、心跳及撤权扫描均不延长会话。绝对有效期、撤销和改密轮换保持原有语义。

持久限速默认每分钟 CSRF 初始化 60 次/IP，登录 30 次/IP 和 8 次/用户名，重置兑换和游客创建各 12 次/IP，重新认证和改密各 12 次/账号。注册 12 次/IP/小时。管理查询及修改共享 120 次/账号/分钟和 300 次/IP/分钟。

## 4. 房间与牌桌接口

房间请求经 HTTP 校验后转给同一权威进程处理。等待桥接响应时 HTTP 不持有 SQLite 写事务。房间命令按 `(principal_id, request_id)` 与其他 HTTP 请求共同查重，房间回执保留到关闭后至少 24 小时。身份和管理请求仍为 24 小时，资金业务键永久保留。

| 方法与路径 | 权限 | 说明 |
|---|---|---|
| `POST /rooms` | P；练习房可 G | G 只能创建练习房并成为 guest owner；普通房 owner 必须为 P |
| `GET /rooms/{id}` | P/G 且有邀请/密码权限 | 返回不含私牌及个人历史净额的房间概要。在座申请人还收到自己的 `seat_generation`。 |
| `GET /rooms/{id}/hands/{hand_id}/presentation` | 有该房间当前访问权限的 P/G | 读取该房间最近 20 手之一的有效结算。结算详情只读，采用 `Cache-Control: no-store`。 |
| `PATCH /rooms/{id}` | O | 更新配置；响应标注 `effective_immediately` 或 `effective_next_hand` |
| `POST /rooms/{id}/join` | P/G | 加入成员/旁观；普通房拒绝 G |
| `POST /rooms/{id}/seats/{seat}/requests` | 具备入座资格的房间成员 P/G | 有入座权限的成员可申请。G 仅限练习房。手牌中排队。 |
| `GET /rooms/{id}/seat-requests/{request_id}` | 申请主体本人 P/G | 返回 `room_id`、`state_version`、`outcome` 和适用的 `seat_no` 或 `code`。不授予房间读取或 WS 票据权限。 |
| `DELETE /rooms/{id}/seats/{seat}` | Self 或 O 管理他人 | 请求离桌/踢出；公平相关操作延迟到手末 |
| `POST /rooms/{id}/bots` | O | 添加启用机器人，手牌边界生效 |
| `GET /rooms/{id}/bots` | O | 返回启用机器人的 `player_id`、`display_name`、`avatar`、`difficulty`、`available`。可用性会随有效占座和普通房最低买入而变动，添加仍以权威命令的结果为准。 |
| `DELETE /rooms/{id}/bots/{player_id}` | O | 移除机器人，手牌边界生效 |
| `POST /rooms/{id}/buy-ins` | P/Self 或 G/Self | P 普通房永久买入。P/G 练习房仅使用临时筹码。追加表单 MUST 带创建表单时自己的 `expected_seat_generation`。 |
| `POST /rooms/{id}/pause` | 当前唯一在座真人 P/G | 即时冻结当前手；旁观/未入座 owner 无权，房主暂停下一手使用配置命令 |
| `POST /rooms/{id}/resume` | 发起/恢复该单真人暂停的在座 P/G | 恢复当前手；旁观者无权 |
| `POST /rooms/{id}/close` | O/A | 正常关闭排队到当前手安全结算后；仅系统故障恢复能受审计作废，不得用关房撤销亏损 |
| `POST /rooms/{id}/ws-tickets` | P/G 且有房间资源授权 | 旁观权限可签发仅对应旁观投影的票据。返回最长 30 秒、绑定房间、主体及原会话的一次性票据 |
| `POST /rooms/{id}/ready` | 在座 P/G | 提交 `ready`。取消准备影响下一手，与 WS `room.ready` 共用查重 |

实时动作不走 HTTP，统一使用 WS。房间密码只在 join 时验证，存储安全哈希，任何响应不返回密码/哈希。

手中买入和追加可返回 `outcome: queued`。服务端在入队时确定资金操作类型。追加只适用于原入座代际。原入座失效或被另一席位关系替代时，请求终态为 `outcome: rejected`，原因 `code: SEAT_ADMISSION_CHANGED`。关房或恢复清理未执行请求时，拒绝原因为 `ROOM_STATE_CONFLICT`。原请求仍获授权时，终态重放沿用成功受理接口的 HTTP 200 状态，响应体给出 `applied` 或 `rejected`。重入座须使用新请求。

服务端在写事务内核对 `expected_seat_generation` 与当前主体有效原席位。不匹配返回 409 `SEAT_ADMISSION_CHANGED`，资金与座位不变。关闭旁观的申请人可使用原 `request_id` 查询自己的 `queued`、`applied` 或 `rejected` 回执。无此回执、主体不同或已到期时返回 404。目标座位已被占用、关房或恢复清理拒绝时返回 `ROOM_STATE_CONFLICT`。查询不会提交新资金操作。

房间可设置整数毫秒 `action_observation_ms`（0–2000，默认 1000）和 `settlement_display_ms`（0–8000，默认 4000）。当前手沿用开手节奏，手中变更在安全边界生效。暂停操作覆盖当前行动和尚有剩余时间的结算展示。

近期结算详情返回 `room_id`、`hand_id`、`status`、`reason`、实际 `board`、`total_pot`、`winners` 及 `pots`。赢家含姓名、总获奖和实际公开底牌 `revealed_cards`。每池包含 `pot_no`、`amount` 和分配列表 `payouts`，实际金额已包含奇数筹码。`hand_rank` 提供引擎的 `category`、`royal_flush`、有序 `tiebreak` 和 `best_five`；未亮牌或已知牌不足时为 `null`。

只有当前有效在座且参加过该手的认证真人或游客收到 `personal`，含本人底牌、弃牌标识、牌型口径 `rank_basis`、毛投入、未跟注退还、净投入、派奖与净盈亏。接口从当前会话推导主体，MUST NOT 接受目标玩家参数。已批准旁观只返回公开详情，管理员同样遵循席位及参与条件。缓存过期、未结算和其他房间的手牌返回 404；无当前房间访问权返回授权错误。此缓存只涵盖活动权威进程内的有效结算，正式历史继续使用既有接口。

## 5. 玩家、钱包和历史

| 方法与路径 | 权限 | 说明 |
|---|---|---|
| `GET /players/me` | P | 自己的资料、钱包/托管合计和正式统计 |
| `PATCH /players/me` | P | 仅可改展示昵称等白名单字段并审计；登录用户名和 Player ID 不可改 |
| `GET /players/{id}/public-profile` | P | 公开展示资料和游戏统计白名单，牌型来自实际亮牌。机器人公开 difficulty；管理增减与内部版本仅在授权的正式统计视图可见 |
| `GET /wallet/me/transactions` | P | 自己的正式资金流水；不混入练习筹码 |
| `GET /hands` | P | 自己参与的正式手历史，cursor 分页，包含本人实际 `net_committed`、派奖和净盈亏 |
| `GET /hands/{id}` | 注册真人参与者；A 仍按参与关系 | 公共事件、实际公开牌，以及请求者本人加密保存的私牌；A 未参与时无他人私牌 |

历史将 `public_revealed_cards` 与 `my_private_hole_cards` 分离投影。后一字段仅对该有效正式手的注册真人本人解密；机器人未公开牌、作废手私牌和剩余牌堆不存在可查询记录。

## 6. 管理接口

全部要求 A 和 15 分钟内重新认证。修改额外要求 CSRF、限速和审计。前端路由不构成授权。

| 方法与路径 | 说明 |
|---|---|
| `GET /admin/overview` | 单次一致查询返回全库账号与机器人计数、开放的普通房和练习房计数、永久钱包余额、正式托管和总资产 |
| `GET/POST /admin/accounts` | 查询/创建账号。列表带 `wallet_balance`。创建接受 `username`、`display_name`、`role`，首次响应包含一次性 `reset_credential` |
| `PATCH /admin/accounts/{id}/status` | 禁用/解禁，要求理由。禁用会撤销会话。试图禁用最后一个 `status=active` 的管理员时返回 `409 LAST_ACTIVE_ADMIN`，账号、授权和既有会话保持有效 |
| `POST /admin/accounts/{id}/password-reset` | 生成一次性重置流程，撤销全部旧会话，置 must_change_password |
| `GET/POST /admin/invitations` | 查询安全元数据或签发单次邀请，原始码只在首次签发返回 |
| `DELETE /admin/invitations/{id}` | 撤销指定邀请 |
| `GET/POST /admin/bots`, `PATCH /admin/bots/{id}` | 查看/创建/配置 Bot。PATCH 提交 `expected_version`。有活跃手时配置版本待生效，由 Phase 2B 在手末调度 |
| `POST /admin/wallet-adjustments` | player_id、amount（正/负）、reason；只改钱包、不可改 escrow |
| `GET /admin/players/{id}/wallet` | 管理确认所需的永久玩家标识、昵称、类型及钱包、托管和总资产 |
| `GET /admin/ledger-transactions` | 按 player/type/time 查询正式流水 |
| `GET /admin/player-stats` | 真人/机器人正式统计，包含展示昵称与玩家类型，按 player_id 及 offset 分页 |
| `GET /admin/rooms` | 经权威进程提供活跃房与在线人数只读投影 |
| `GET /admin/rooms/{id}` | 已持久化的房间状态、房主、有效座位、容量、是否有密码保护及正式托管余额。练习房托管为 null。关闭后仍可核对结果 |
| `POST /admin/rooms/{id}/close` | 必须提交 `reason`。已认证管理员，包括同时担任房主的管理员，提交受审计的安全关闭请求，已有手牌继续结算 |
| `GET/PATCH /admin/settings` | 白名单为 `registration_open`、`guests_enabled`、`initial_chips` |
| `GET /admin/audit-logs` | 只读管理员审计 |

钱包调整可随原请求带 `X-Expected-Account-ID`。管理界面 MUST 发送首次确认该操作的 Account ID。服务端按 Cookie 实际认证主体复核该标识，不一致时返回 `403 FORBIDDEN`。此复核同时适用首次执行和重放。标识不参与原 HTTP 指纹，永久业务键仍由实际管理员 Account ID 与请求编号确定。

## 7. 关键请求示例

Phase 2B 普通房买入示例：

```json
POST /api/v1/rooms/r_123/buy-ins
{"kind":"permanent","amount":10000,"expected_room_version":7}
```

成功返回钱包与桌托管的新余额、事务 ID 和 queued 状态。相同 X-Request-ID、相同 payload 重试返回相同事务；相同 ID 不同 payload 返回 `409 IDEMPOTENCY_KEY_REUSED`。

普通房买入与追加在资金应用层共享永久业务键 `(room_id, player_id, operation_id)`。原请求重放返回已保存结果；以同键提交不同操作类型或参数返回 `409 IDEMPOTENCY_KEY_REUSED`。这项保护独立于 HTTP 去重的有效期。

管理员扣除：

```json
POST /api/v1/admin/wallet-adjustments
{"player_id":"p_123","amount":-5000,"reason":"纠正经审计确认的错误发放"}
```

若目标可用钱包不足，返回 `409 INSUFFICIENT_WALLET_BALANCE`；不得从其桌上余额扣除。

## 8. 状态码与错误码

| HTTP | 代码示例 | 含义 |
|---:|---|---|
| 400 | `VALIDATION_ERROR` | 格式/范围错误 |
| 400 | `INVALID_PASSWORD` | 新账号密码不满足字符数、字节数或有效文本要求 |
| 401 | `AUTH_REQUIRED`, `AUTH_INVALID_CREDENTIALS` | 未认证/登录失败 |
| 403 | `FORBIDDEN`, `ACCOUNT_DISABLED`, `PASSWORD_CHANGE_REQUIRED` | 身份有效但无权 |
| 403 | `REAUTHENTICATION_REQUIRED` | 管理员需要重新验证密码 |
| 404 | `RESOURCE_NOT_FOUND` | 不存在或为防枚举而隐藏 |
| 409 | `VERSION_CONFLICT`, `ROOM_STATE_CONFLICT`, `INSUFFICIENT_WALLET_BALANCE`, `IDEMPOTENCY_KEY_REUSED` | 状态冲突 |
| 409 | `LAST_ACTIVE_ADMIN` | 禁用会使活跃管理员数降为零 |
| 409 | `ACTIVE_PLAYER_SESSION` | 当前有效 P 会话与游客签发冲突 |
| 422 | `RULE_VIOLATION`, `INVALID_BUY_IN` | 语义合法但违反领域规则 |
| 429 | `RATE_LIMITED` | 限速，带 Retry-After |
| 503 | `DATABASE_BUSY`, `SERVICE_RECOVERING` | 有界重试后不可用 |

错误 details 只含安全字段（如当前版本、合法范围）；非法动作不得泄露牌堆或他人状态。
