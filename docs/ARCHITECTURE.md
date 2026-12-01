# 总体架构

## 1. 架构目标

首版部署为一台服务器、一个权威实时游戏进程和一个 SQLite 数据库。设计优先保证同房串行、规则可测试、资金原子性和私有信息隔离；不引入微服务、Redis、MySQL 或分布式共识。

## 2. 逻辑模块与依赖

```text
Vue Web ── HTTPS ──> HTTP/API ─────┐
   └───── WSS ────> Realtime/WS ──┼─> Application ─> Domain
Admin Web ─ HTTPS ─> Admin API ────┘         │           ▲
                                             v           │
                                      Infrastructure ────┘
                                      (SQLite, clock, RNG)
```

- **Domain**：牌、牌型、桌状态、动作合法性、状态机、底池构造、结算、领域命令/事件；纯 PHP，无 I/O。
- **Application**：房间/账号/钱包用例、事务边界、幂等键、授权策略、投影编排；依赖领域端口。
- **Infrastructure**：PDO 仓储、密码哈希、安全随机、系统时钟、审计和备份适配器。
- **Realtime**：Workerman 连接、房间邮箱、计时器、机器人调度、WS 协议；只调用应用用例。
- **HTTP**：登录、配置、管理、历史查询；不直接修改领域或数据库表。
- **Vue**：Pinia 保存服务端投影与本地 UI 状态，绝不自行裁决动作或结算。

依赖只能指向内层。Domain 定义 `RandomSource`、`Clock`、`IdGenerator` 等接口；生产适配器使用 `random_int`/安全洗牌与 UTC 时钟，测试适配器使用明确种子/脚本时间。生产配置不得接受固定牌堆或调试种子。

## 3. 权威牌局运行模型

每个房间有一个逻辑邮箱/命令队列；Workerman 单进程事件循环中同一房间一次只处理一个命令，不跨回调共享可变操作。不同房间可交错执行。首版若采用多个 worker，房间必须固定路由到唯一权威 worker；在实现并验证路由前，游戏 worker 数固定为 1。

所有影响活跃房间、座位或桌上筹码的 HTTP 与 WS 写操作都转换为命令并进入该房间的同一权威邮箱；HTTP 进程不能绕过邮箱直接改表。处理流程：验证服务端绑定的 principal → 检查 `(principal_id, request_id)`、hand/turn 身份和普通版本条件 → 加载房间状态 → 调用领域命令 → 原子持久化必要账目/事件 → 增加版本 → 按身份生成投影 → 广播。提交失败不改变内存权威状态。

定时器不直接修改状态，只向同一邮箱提交 `ActionTimedOut` 或 `BotDecisionReady`。任务携带 `hand_id + turn_id + acting_player_id + timer_generation`；旁观者加入、资料变化等无关 `state_version` 变化不取消或重置有效行动。暂停时保存剩余毫秒、递增 generation 并取消旧任务；恢复用新 generation 重建。动作完成、行动者变化或手牌结束同样使旧任务失效，同一 turn 最多接受一次动作。

## 4. 状态机

房间状态：`LOBBY -> WAITING_FOR_PLAYERS -> HAND_ACTIVE <-> PAUSED -> BETWEEN_HANDS -> CLOSED`。手牌状态：`POSTING_BLINDS -> PREFLOP -> FLOP -> TURN -> RIVER -> SHOWDOWN -> SETTLED`，也可从任一下注轮进入 `UNCONTESTED -> SETTLED`，或异常恢复进入 `VOIDED`。

命令表达意图（如 `JoinSeat`、`StartHand`、`Act`、`Disconnect`、`Pause`）；事件表达已发生事实（如 `PlayerSeated`、`HandStarted`、`ActionAccepted`、`PotAwarded`、`HandSettled`）。合法动作是服务端根据当前状态生成的值对象，包含动作类型、跟注额、最小/最大目标总下注额及是否会构成完整加注。

`state_version` 每个已接受房间事件批次递增，用于客户端同步与普通陈旧写冲突；它不替代 turn 身份。`hand_id` 在开手前生成；请求去重键是 `(principal_id, request_id)`，结算/返还等业务键仍全局唯一。相同主体和 request_id 重试返回原结果，内容不同则冲突。

## 5. 数据与一致性边界

SQLite 是账号、永久 Player、钱包、正式桌托管、手牌检查点、结算、战绩和审计的最终事实源。实时内存状态负责低延迟，但不能成为永久筹码唯一记录。

- 普通房买入/追加/返还：一个数据库事务同时修改钱包、桌托管和不可变流水。
- 开手检查点：事务冻结参与者开手栈、配置快照和唯一 hand_id，标为 `STARTED`。
- 本手进行中，持久化 `table_escrow.balance` 保持开手检查点口径；实时桌栈、承诺额和底池只在权威内存状态变化，结算事务一次性写入最终 escrow，禁止把实时底池再与 escrow 重复计入资产。
- 正常结算：以 hand_id 为幂等键，在一个事务内写底池/奖励、更新托管余额、战绩和 `SETTLED` 状态。
- 崩溃恢复：`STARTED` 且无结算提交的手恢复到开手检查点并记 `VOIDED`；`SETTLED` 不回滚、不重放。
- 对外事件采用“提交后发布”。如果客户端漏掉广播，通过版本检测和新快照恢复，不依赖消息恰好一次送达。

详细表与守恒式见 `DATABASE.md`。

## 6. 读模型与隐私投影

内部状态包含牌堆和所有底牌，严禁直接序列化。投影器接受观察者身份及当前阶段：

- 当前玩家：可见自己的底牌、公开牌和公开动作。
- 其他在座者/旁观者：仅见公共牌及已在摊牌中公开的底牌。
- 管理员：与其当前观察身份完全相同，不额外获得牌局秘密。
- 机器人策略：独立的 `BotDecisionContext`，只含自身私有信息和公开状态。

历史将实际公开牌与注册真人本人的加密私有牌分开保存。本人可读取自己的有效正式手私牌；管理员只有自己作为参与者时才有相同本人权限。机器人未公开牌、作废手私牌和完整剩余牌堆不保留。日志、异常和遥测不记录私牌，也不使用可由有限牌面枚举反推的普通哈希。

## 7. 房间、连接与恢复

HTTP 会话完成认证，WS 连接使用短时一次性票据。连接绑定 account/guest principal、player 和 room，服务端不信任客户端声明。新连接或重新认证总是先获得当前身份裁剪快照；同一已认证连接的短暂缺口只有在缓存批次连续且能按当前接收者重新投影时才补发，否则再次快照。仅包含他人私有事件的版本发送空投影批次确认，使版本安全前进。

普通网络断线不销毁房间内状态。单真人桌在 120 秒可配置保留期内自动暂停；超期则退出暂停、自动 check/fold 安全收尾并在结算后返还。多人桌继续计时。主动离桌/关房不能作废正常亏损手牌。进程崩溃属于不同故障域：启动恢复任务在接受新流量前扫描未完成手牌，幂等作废并恢复检查点，然后关闭旧房间、返还托管余额。

同一永久 Player 同时最多存在一个有效座位占用记录，跨房间命令也必须检查；旁观不受限制。普通房 owner principal 必须引用 Account，练习房可引用 Guest Session；机器人不能成为 owner。

## 8. 机器人扩展点

`BotDecisionContextFactory` 通过只读接口构造当前行动者的白名单投影。`BotStrategy::decide(BotDecisionContext): BotDecision` 只返回动作意图。`BotDecisionRunner` 可对策略失败安全降级为合法过牌或弃牌，并在转换为 `PlayerAction` 前再次校验行动身份。Phase 2B 将把意图延迟随机 1–3 秒后以普通 `Act` 命令提交。任务身份使用 `hand_id + turn_id + acting_player_id + timer_generation`，无关版本变化不取消有效任务。

## 9. 可观测性与运维

结构化日志包含 request_id、room_id、hand_id、state_version 和错误码，排除密码、会话令牌与私有牌。关键指标包括活跃连接/房间、命令延迟、非法/过期动作、SQLite busy、结算/恢复次数和守恒校验失败。守恒失败属于阻断性事件：停止受影响房间新开手并提示管理员检查，绝不自动补币。

## 10. 扩展边界

未来可拆分只通过现有端口进行：持久化适配器、策略适配器和连接层可以替换，领域规则不变。首版不为假想分布式场景引入消息总线、缓存集群、事件溯源平台或跨节点锁。
