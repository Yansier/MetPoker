# Phase 2B.1 实时编排审查修复

修复基准为 `7fd302104f0f88bcdb3ac4ac3c2417a5f6fe8dc5`。开工时本地 `main`、`origin/main` 和直接查询的 GitHub `main` 一致，工作区干净。范围为 Met 确认的五项 P2 和一项测试可移植性问题。单一权威进程、扑克规则、机器人策略、永久资金业务键及普通房与练习房隔离沿用 Phase 2B。

## 复现与回归

| 问题 | 修复前证据 | 修复与对应回归 |
| --- | --- | --- |
| P2-01 排队追加 | 基准源码首轮 8 项均失败。真实两人普通房结算后，非房主仅离座时钱包从 99,950 再扣至 97,950，托管从 0 变为 2,000，新增一笔买入并重新入座。提前重入者也承接了旧追加。 | `RoomServiceTest` 验证服务端在入队时固定买入或追加，追加绑定原座位与 `occupied_order`。原入座消失、被占或代际变化时拒绝，不记资金流水。已授权的同请求重放返回已应用或已拒绝结果。 |
| P2-02 待提交机器人动作与断线 | `RealtimeContentionTest` 的普通房和练习房均丢失断线暂停，宽限期内牌局由 PREFLOP 推进到 FLOP。独立 SQLite 连接以 `BEGIN IMMEDIATE` 持写锁。 | 保留尚不能应用的连接变化，在候选提交后优先处理。断线期限从最后一个真实连接断开时开始，在到期前冻结真人行动。重试同一机器人候选，保持已提交结算。 |
| P2-03 开手候选实际参与名单 | `RealtimeContentionTest` 的两种房型中，三个在线真人开手候选均遇真实写锁。第三人断线或登出后，原实现仍把三人写入手牌，并投影第三人的底牌。未改变名单的对照可重试。 | 开手缓存验证确定的参与席位，持久化前用当前连接和会话再次计算实际名单。变化则废弃未提交候选。名单及开手条件保持时复用原候选。测试包含早于周期撤权清扫的登出重试。 |
| P2-04 旁观增量 | 真实 HTTP/WS 基准复现 1 项、49 个断言、1 项失败。收到连续批次并逐一应用后，旁观者仍看到 50/100 盲注、旧密码状态、旧房主或 `closing=false`。权威快照已有新值。 | `RealtimeWireTest` 比对逐批重建的公开字段与当前快照。两者共用公开字段白名单。`viewer_is_owner` 按接收者计算，私有结果继续使用空版本确认，座位变更和缓存缺口使用新快照。 |
| P2-05 房间活动与空闲会话 | 10 项、54 个断言，1 个错误及 5 个失败。每小时 GET 到第 24 小时返回 `AUTH_REQUIRED`。真实 HTTP 和主动 WS 同步、定向游戏行动均未更新 `last_seen_at`。写锁释放后正常请求也未刷新。 | `RealtimeSessionActivityTest` 验证 60 秒节流、日常活动跨过 24 小时、七天绝对到期、真正空闲、登出/撤销/改密、真实写锁及实际 HTTP/WS。后台推送、心跳及失败命令不续期。读请求遇到锁时，下一次活跃授权请求再尝试。写入时重新核对会话期限和授权代际。 |
| P3-01 Unix 故障夹具 | 基准夹具依赖调用者 umask，并把重复启动拒绝限定为 `AUTHORITY_ALREADY_RUNNING`。相同 PID 文件在 Linux 可先由 Workerman 拒绝。 | `RealtimeFaultTest` 显式设置 Unix 临时密钥权限 `0600`，检查第二实例实际退出和原权威 PID 不变，并执行后续开局和两次中断中的部分返还检查。Windows 实测通过，Linux 拒绝路径由锁定版本的源码确认，尚未实跑。 |

P2-02 和 P2-03 合并的基准运行是 8 项、60 个断言、6 项失败。临时数据库、HTTP 入口、权威进程和 WS 客户端均由测试装配创建。

原 `IdentityServiceTest::testSessionRotationOwnershipStatusAndAdminFreshness` 继续用可控时钟覆盖完全空闲 24 小时。P2-05 另验证有活动但写锁未解除的会话到期后也不能恢复。

| 问题 | 修复后的用例和实测 |
| --- | --- |
| P2-01 | `RoomServiceTest::testQueuedTopUpCannotChangeTheOriginalAdmission` 覆盖仅离座、离房、被踢、座位易主与重新入座。`testQueuedTopUpWithUnchangedAdmissionReplaysItsTerminalReceipt`、`testQueuedBuyInNeverBecomesATopUp` 与 `testQueuedTopUpDoesNotAcceptClientSelectedAdmissionOrOperation` 验证正常追加、反向类型变更、服务端座位及原请求重放。旧队列、关房与启动恢复分别由 `testQueuedTopUpWithoutRecordedAdmissionFailsClosed`、`testClosingRoomTerminatesQueuedTopUpBeforeRetainedReceiptCanBeReplayed`、`testRecoveryRejectsQueuedTopUpAndPreservesOriginalFunds` 覆盖。专项 12 项、120 个断言通过。 |
| P2-02 | `RealtimeContentionTest::testBotWriteRetryStillPausesUntilOriginalDisconnectDeadline`、`testBusyBotRetryHonorsLastConnectionAndTimelyReconnect`、`testBusyBotRetryHonorsExactExpiryDespiteLateReconnect`、`testExplicitLeaveFinishesThePreparedBotActionBeforeSafeDefaults`、`testBusyTerminalBotActionCommitsOnceAfterDisconnect`。覆盖两种房型、锁中重连、旧连接关闭、原期限到点、显式离座及终局只提交一次。 |
| P2-03 | `RealtimeContentionTest::testBusyStartChecksAttendeesAgainBeforeCheckpoint` 和 `testBusyStartKeepsOneShuffleWithUnchangedAttendees`。覆盖真实断线、登出、进入写事务前的撤销和名单不变的对照。P2-02/P2-03 合计 18 项、223 个断言通过。 |
| P2-04 | `RealtimeWireTest::testSpectatorEventsReconstructCurrentPublicRoomStateAfterHttpMutations` 和 `testSpectatorReplayFallsBackAtCacheGapAndRoleChanges`。验证 65 版本缺口、旁观与在座互转、私有队列结果与空投影推进。 |
| P2-05 | `RealtimeSessionActivityTest::testHourlyRoomTrafficCrossesIdleBoundaryWithoutExtendingAbsoluteExpiry`、`testOnlyExplicitSyncRefreshesAndIsThrottled`、`testSuccessfulGameActionAndAuthorizedReplayRefreshButRejectedActionDoesNot`、`testBusyRoomReadRemainsResponsiveAndNextLiveRequestRefreshes`、`testIdleSessionCannotBeRevivedAfterABusyActivityWrite`、`testInvalidatedSessionCannotRefreshThroughOldConnection`、`testAuthorizedHttpReadAndWebSocketSyncRefreshThroughRealWorkers`。专项 10 项、205 个断言通过。 |
| P3-01 | `RealtimeFaultTest::testRestartAfterFirstRefundFinishesSecondAndRejectsDuplicateAuthority`。验证同一原 PID 在第二实例退出后仍可开局，以及部分返还后再次中断和恢复。两名玩家最终钱包各 100,000，托管为零。 |

## 持久化兼容

沿用迁移 `001`–`004` 和已有列。新入队记录把服务端资金意图和原入座代际放在 `room_pending.payload_json`。旧格式待处理买入/追加缺少安全判别依据，返回 `SEAT_ADMISSION_CHANGED` 或随关房明确拒绝。已执行的旧资金流水和去重指纹保持原值。队列终态在原请求记录内持久化，普通关房和启动恢复在移除尚未执行的请求前写入拒绝结果。重放仍须通过当前房间授权。

## 命令与复现实测

从 `backend` 运行。实时和故障测试需要启动独立的 loopback 进程。

```text
composer test
composer test:realtime
php vendor/bin/phpunit tests/Integration/RealtimeWireTest.php
composer test:realtime-faults
composer test:recovery
composer scenarios
composer bots:simulate
composer realtime:load -- --warmup=30 --seconds=360 --min-actions=500 --seed=20261202
```

| 检查 | 实测结果 |
| --- | --- |
| `composer test` | 323 项、9,777,229 个断言通过，331.970 秒。保留原有 281 项，增加 42 项。 |
| `composer test:realtime` | 68 项、1,303 个断言通过，151.562 秒。 |
| `php vendor/bin/phpunit tests/Integration/RealtimeWireTest.php` | 4 项、223 个断言通过。使用独立 HTTP、Workerman、WS 客户端和临时 CA 验证真实 WSS。 |
| `composer test:realtime-faults` | 5 项、273 个断言通过，45.067 秒。 |
| `composer test:recovery` | 7 项、131 个断言通过，14.737 秒。 |
| `composer scenarios` | 3 个固定牌局通过。 |
| `composer bots:simulate` | 1,000 手、8,871 次决策、73,740 次假设采样。1,000 个非法命令全部拒绝，性格与覆盖验收无缺项，非法策略输出、异常 fallback、筹码漂移、重复牌、重复派奖、无法终止和隐藏信息泄漏均为零。 |
| Composer 检查 | 严格清单校验、锁文件安装预检、平台要求及安全公告审计均通过。 |
| PHP 语法 | 168 个 PHP 文件通过语法检查。 |
| Git 内容与差异 | 23 个交付文件通过包含范围、凭证模式和 `git diff --check` 检查。原迁移、Composer 锁文件、领域代码及负载脚本保持原样。 |

首轮全量 PHPUnit 与实时负载并行时触发 Composer 的默认 300 秒进程超时。之后在正式负载结束时重启全量验证，使用执行进程局部的 `COMPOSER_PROCESS_TIMEOUT=900`。仓库 Composer 配置保持原样。

全量套件完成核心随机回归 15,000 手。种子 `20261124` 的 10,000 手耗时 78.911 秒，种子 `20261201` 的 5,000 手边界回归耗时 16.517 秒。36,311 个注入非法动作全部拒绝。筹码漂移、重复牌、重复派奖和无法终止均为零。

## 正式负载

沿用 Phase 2B 脚本及阈值。两个普通房、两个练习房，每房 3 名真人和 3 个独立机器人。共 12 个在座 WS 和 8 个旁观 WS。预热 30 秒后测量 360 秒，客户端种子 `20261202`，机器人延迟 1–3 秒。最终源码上的正式采样与同机回归测试有部分并行时间。

| 指标 | 实测 | 原目标 |
| --- | --- | --- |
| 权威已提交动作 | 1,333 次，含真人 WS 回执 746 次 | ≥ 500 次 |
| 命令延迟 P50 / P95 / P99 | 16 / 31 / 43 ms，746 个样本 | P95 ≤ 250 ms，P99 ≤ 1,000 ms |
| 事件循环 P50 / P95 / P99 | 7 / 14 / 19 ms，11,040 个样本 | P99 ≤ 100 ms |
| 峰值 | 20 个 WS，单房公开缓存 64 个版本，持久队列 1 项，内存用户终局待提交 0 项，发送缓冲 0 字节，worker PHP 分配峰值 10 MiB | 有界并完成清理 |

旁观同步、非法旁观行动拒绝、断线重连、合法手末追加、离座及重新入座均完成。关停前结算 52 手正式牌局，安全收尾后共 54 手。隐藏信息泄漏、非法动作误接受、合法动作拒绝、遗漏确认、意外掉线、心跳超时、筹码漂移、结算屏障差异和正式重复返还均为零。最终钱包与发行量各为 3,200,000，托管余额为零，共 111 笔资金流水事务。关停后开放房间、STARTED 手牌、有效座位、排队请求、练习栈和托管均为零。

## 环境与发布核对

实际运行 Windows x64、PHP 8.5.13 NTS、SQLite 3.54.1、Composer 2.11.2、PHPUnit 11.5.58、Workerman 5.2.4，事件循环为 `select`。最低目标为 PHP 8.2。Windows 本机没有可用的 WSL 运行环境。真实 PHP 8.2、Linux Workerman 故障夹具、Ubuntu/PHP-FPM 和生产 HTTPS/WSS 仍待对应环境验收。真实本机 WSS 使用测试 CA，保留主机名和证书校验。

首次加入本报告的交付提交可用 `git log -1 --format=%H -- docs/reviews/PHASE_2B_1_REPORT.md` 查询。正常快进发布后，对照 `git rev-parse HEAD origin/main`、`git ls-remote --exit-code origin refs/heads/main` 与干净的 `main` 工作区。完整 SHA 和直接查询结果随交付回执记录。

Phase 2B.1 已交付，等待 Met 最终复审。
