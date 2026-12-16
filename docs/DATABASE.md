# 数据库与筹码账目设计

## 1. 原则与运行配置

SQLite 是永久事实源，使用 PDO 参数绑定，持久时间以 UTC Unix 秒存储。每个连接启用 `PRAGMA foreign_keys=ON`；文件库采用 WAL、`synchronous=FULL` 和 `busy_timeout=5000`。关键写事务使用 `BEGIN IMMEDIATE`，SQLite 内部等待和应用退避共享约 10 秒预算，超时返回可重试错误。

迁移使用 SQLite `application_id`、单调版本和 `schema_migrations(version, name, checksum, applied_at)`。校验和包含上行与测试回滚 SQL，按 LF 归一。应用启动只验证已登记的迁移；未知数据库被拒绝，测试回滚仅适用于进程新建的临时库。

余额使用 SQLite 整数存储类，范围为 0 至 `1_000_000_000_000`。有符号流水增量和净盈亏的绝对值及金额中间结果也受该上限约束。目标 PHP 必须为 64 位。应用生成的 ID 使用不可猜测字符串。

## 2. Phase 2A 表结构

内部持久时间使用 UTC Unix 秒，HTTP 用 ISO-8601。存在资金的 `STRICT` 表对金额用 `ANY` 加 `typeof(...) = 'integer'` 与范围检查，拒绝实数和数字字符串。房主访客外键指向 `guest_sessions.id`。`preauth_sessions`、`guest_sessions` 使用有期限并可撤销的独立主体。`reset_credentials` 与 `reset_authorizations` 分别记录原始凭证兑换和受限授权消费，绑定账号及授权代际。`rate_limits` 按作用域和安全摘要持久化计数。

### 身份与配置

| 表 | 关键字段/约束 |
|---|---|
| `accounts` | `id PK`, `username UNIQUE COLLATE NOCASE`, `password_hash`, `role CHECK(admin/player)`, `status`, `must_change_password`, timestamps |
| `players` | `id PK`, `kind CHECK(human/bot)`, `account_id UNIQUE NULL FK`, `display_name`, avatar, `enabled`; human 必须关联账号、bot 必须为空（触发器/应用双重保证） |
| `guest_players` | `id PK`, `guest_session_id UNIQUE`, display_name, `expires_at`; 不关联 wallet |
| `bot_profiles` | `player_id PK FK`, personality, difficulty, strategy_version, JSON 参数、约束版本；仅 bot |
| `sessions` | `id PK`, `account_id FK`, `token_hash UNIQUE`, issued/expires/last_seen/revoked_at, client metadata 摘要 |
| `invitations` | `id PK`, `code_hash UNIQUE`, `max_uses DEFAULT 1`, used_count, `expires_at`（默认创建后 7 天）, revoked_at/created_by；不存明文 |
| `system_settings` | `key PK`, JSON value, revision, updated_by/at；敏感密钥不存此表 |

### 房间、正式筹码与手牌

| 表 | 关键字段/约束 |
|---|---|
| `wallets` | `player_id PK FK`, `balance CHECK>=0`, `version`, updated_at；仅永久 human/bot |
| `rooms` | `id PK`, code UNIQUE, type normal/practice, `owner_account_id NULL FK`, `owner_guest_session_id NULL FK`, status, config_json, version；CHECK 恰有一个 owner；普通房必须 account，bot 不可为 owner |
| `room_seats` | `room_id, seat_no UNIQUE`, player/guest 二选一，status；普通房禁止 guest；对非空 player_id 建 `WHERE status IN (...)` 的部分唯一索引，保证全局最多一个有效座位 |
| `table_escrows` | `room_id, player_id` 复合主键，`balance CHECK>=0`, `version`; escrow 科目唯一定位房间与玩家，仅普通房 |
| `bot_rebuy_decisions` | 普通房机器人 `keep_stack` 或 `leave` 结果及原请求版本，按房间、玩家和操作 ID 唯一且不可变。实际再买入由正式流水记录 |
| `practice_stacks` | `room_id, participant_id UNIQUE`, `balance CHECK>=0`; 与 wallets/正式流水无 FK |
| `hands` | `id PK`, room_id, sequential_no UNIQUE/room, type, status STARTED/SETTLED/VOIDED, config_snapshot, button_seat, started/settled_at |
| `hand_checkpoints` | `hand_id PK`, participant_stacks_json, checksum, created_at；开手事务写入且不可改 |
| `hand_participants` | `hand_id, player_id`，同手玩家、座位分别唯一。记录开局栈、总投入、未跟注退还、净投入、奖励、终局栈及净盈亏。本阶段仅持久化正式手 |
| `pots` / `pot_awards` | 每手各层金额、资格摘要；`hand_id,pot_no,player_id` 唯一，奖励非负 |
| `hand_settlements` | `hand_id UNIQUE`, settlement_key UNIQUE, totals/checksum, committed_at；幂等屏障 |

牌数据分为 `public_revealed_cards` 与 `private_hole_cards_encrypted`。有效正式手只为注册真人保留本人的加密私牌；应用层严格本人授权。机器人未公开牌、作废手私牌和无实际用途的剩余牌堆在结算/恢复后删除。管理员不因角色获得解密权限；但应用权限隔离不声称能够抵御拥有服务器 root 与密钥的操作者。密钥不进仓库或数据库。

Phase 3A 的游客资料和房主机器人名录读取现有表。公开盲注身份来自实时手牌的公开事件。开发预览使用独立库，继续使用原有迁移。

### 流水、统计与审计

| 表 | 关键字段/约束 |
|---|---|
| `ledger_transactions` | `id PK`, `business_type`, `business_key UNIQUE`, actor, reason, created_at |
| `ledger_entries` | wallet 必须含 Player 和余额，escrow 必须含 Player、room 和余额。system 为发行/回收对手方，其 player_id、room_id、balance_after 为空，delta 有符号 |
| `player_stats` | player_id PK, hands_played, hands_won, split_pot_hands, net_game_profit, max_win/loss, peak_assets, admin_grants/deductions, version |
| `hand_type_stats` | player_id, hand_category UNIQUE, count |
| `admin_audit_logs` | id, actor_kind account/cli/system, 可空 actor_account_id, action, target_type/id, summary_json, request_id, created_at |
| `recovery_runs` | id, recovery_key UNIQUE, hand/room, action, result, audit payload, created_at |
| `request_dedup` | `principal_id, request_id` 复合唯一键, 带密钥 fingerprint, 安全 result_code/response_json, expires_at |

手中买入/追加的待处理记录在 `room_pending.payload_json` 保存服务端确定的操作类型。追加另绑定 `room_seats.occupied_order` 与座位号。原入座失效时，边界事务在原去重记录中写入终态并移除队列项。资金业务键和请求指纹继续按原规则生成。旧待处理记录缺少入座依据时拒绝执行。结构仍使用原 `004` 迁移。

Phase 3A.1 沿用现有表和迁移。座位申请在 `request_dedup.response_json` 内标记回执类型，应用、拒绝与恢复清理时原子更新。新节奏字段存入 `rooms.config_json`，旧 JSON 缺字段时读取默认值。公开行动窗口、练习房最近结算和两类等待时钟属于权威进程内状态。

流水 delta 可为有符号，但余额、桌栈和池不得为负。管理员调整通过 system 发行/回收科目解释总量变化；游戏转移的所有分录净和必须为零。

邀请码注册使用单个 `BEGIN IMMEDIATE` 事务：按 code_hash 验证未撤销、未过期、used_count=0，条件更新为已使用，然后创建 Account、Human Player、初始钱包和初始流水；任一步失败全部回滚。唯一/条件更新保证并发只能成功一次。

禁用账号须在同一 `BEGIN IMMEDIATE` 写事务内复核管理员授权和目标状态。若目标为最后一个 `role=admin`、`status=active` 的账号，则返回 `LAST_ACTIVE_ADMIN`，不改变账号、授权代际、会话、成功审计或成功去重记录。

## 3. 守恒式与事务

全局正式筹码：`Σ(wallet.balance) + Σ(table_escrow.balance)`。本手进行中 escrow 保持开手检查点余额，实时桌栈/投入/底池只是同一价值的内存拆分，资产统计不得重复相加。只有 `INITIAL_GRANT` 和 `ADMIN_ADJUSTMENT` 允许改变总量；练习筹码排除。

### 买入/追加

买入和追加共享 `(room_id, player_id, operation_id)` 永久业务键。`BEGIN IMMEDIATE` 内先查询该键下的已提交操作，再校验房间、钱包版本和金额。钱包减 X、escrow 加 X、写一笔事务及两条分录，最后提交。原请求重放返回保存结果；同键换类型、座位、金额、预期房间版本或其他业务参数返回 `IDEMPOTENCY_KEY_REUSED`。余额不足或业务冲突时整笔事务回滚。追加只在两手间计入可用桌栈。

Phase 2A.1 在同一事务内查询 `BUY_IN`、`TOP_UP` 及适用的机器人既有决策，继续使用已有的索引键格式。新流水指纹包含具体类型与语义参数。旧指纹仍可用于同类型原请求的重放。若旧库已有同键的买入和追加，两笔原回执仍保留，重放不会新增资金动作。机器人 `keep_stack`、`leave` 也保留原请求版本并占用该键。迁移 001–003 和已提交的流水原样保留。

### 手牌结算

以全局唯一 hand_id/settlement_key 结算。对每人计算 `net_committed = gross_committed - uncalled_returned`，`net_game_profit = pot_awarded - net_committed = final_stack - opening_stack`；未跟注退还不计 pot_awarded。事务断言全体净盈亏之和为零、开手栈和等于终局栈和，再写池/奖励、最终 escrow、战绩和历史并设置 SETTLED。任何一步失败全回滚。

### 离桌返还

只能使用 escrow 当前余额，以唯一 leave operation 执行 wallet +X、escrow -X，并将座位离桌。若有活跃手牌，操作排队到结算/作废后；管理员不能绕过此边界直接编辑 escrow。

### 管理员调整

只改钱包，不改桌托管；请求含目标、正负金额、非空原因和 request_id。事务检查调整后非负、写 system 对手分录、更新管理员累计发放/扣除并追加审计。管理员调整自己使用相同流程。它改变资产但不改变游戏净盈亏。

## 4. 崩溃窗口与幂等恢复

1. **开手事务未提交**：不存在 STARTED/checkpoint，视为从未开手，无恢复动作。
2. **检查点已提交、结算未提交**：扫描到 STARTED 且无 settlement；以 `recovery:<hand_id>` 键将 escrow 恢复到 opening stacks，标 VOIDED，写恢复审计。该手不计战绩。
3. **结算事务提交成功、广播前崩溃**：存在 SETTLED/settlement；不得回滚或再次派奖。客户端重连从数据库快照得到结果。
4. **恢复后关闭旧房间**：对每位玩家用唯一返还键把 escrow 原子返还钱包；重复运行只读取既有结果。

受控命令对指定 STARTED 手牌执行作废前，比对检查点、托管和流水。差异立即阻断该操作，保留事实供审计。实时进程在开始监听前扫描并安全隔离异常房间、收尾旧房间并执行返还。状态和 settlement 屏障须在同一事务提交，实时广播在提交后发送。

文件备份用 `VACUUM INTO` 形成包含已提交 WAL 变更的一致副本，校验完整性、外键、迁移校验和及正式资金。格式 `MPBK1` 以 Sodium XChaCha20-Poly1305 secretstream 认证加密，绑定格式与 key ID。隔离恢复只发布至新文件，保留账目、历史、业务键和请求去重。恢复事务递增账号授权代际，撤销完整和受限会话、重置、预认证、游客及已发行邀请，要求重新登录或签发。

## 5. 并发、备份与恢复

应用服务按固定顺序访问 wallet/escrow，乐观版本检查防止陈旧写入；同房命令仍由内存邮箱串行。数据库忙重试只重放具备业务幂等键的整个事务，不能只重放部分 SQL。

迁移 `004_realtime` 新增房间加入关系、边界排队、房间配置和座位准备状态、票据摘要及回执的房间引用。房间原有 `version` 同时作为权威版本。已有的 001–003 保留校验和。旧版本 3 的加密备份在隔离恢复时先核对原迁移与账目，再应用 004；还原时撤销旧会话并清除实时票据。工作进程启用 5 毫秒 SQLite busy 等待，失败通过事件循环延后，身份和离线连接保留 5 秒 SQLite 等待及原事务预算。

WAL 模式备份使用 SQLite Online Backup API 或 `VACUUM INTO` 到临时文件，经 `integrity_check`、大小/校验和验证后原子归档；禁止直接只复制主 `.db` 而遗漏 WAL。备份加密、限制权限、设保留周期且不提交 Git。恢复演练在隔离环境完成：校验 schema 版本、完整性、外键和全局守恒，再切换服务。

## 6. 数据保留与查询投影

会话到期/撤销后按安全策略清理；去重记录按契约过期，结算/流水/审计长期保留。历史 API 从专用读模型白名单映射，不直接返回表行或加密底牌。游客临时数据、练习栈在房间回收后删除或只保留匿名运营计数，不写正式统计。

后台概览在同一个 SQLite 语句快照内读取全库计数和余额。总资产是 `wallets.balance` 与 `table_escrows.balance` 之和，已归入托管的底池和桌栈不另外相加。练习栈独立。已关闭普通房的正式托管为零时可核对已结清。Phase 3B 的读模型使用既有表和索引。
