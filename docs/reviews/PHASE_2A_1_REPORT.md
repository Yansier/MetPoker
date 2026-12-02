# Phase 2A.1 远程审查修复报告

后续状态记录为已通过 Met 最终复审，三个修复项均已关闭。以下保留 Phase 2A.1 交付时的实测和状态。

审查基准为 `12d271996f7b59187c7801147131d32628b29fdd`。开工时工作区干净，本地 `main`、`origin/main` 和直接查询的 GitHub `main` 均在该提交。已知独立基线为 239 项 PHPUnit、9,775,696 个断言，包含 30 项 Phase 2A 集成和 15,000 手核心回归。机器人基线为 1,000 手和 8,871 次决策。原始 Phase 2A 报告保留历史结果。

改动范围为账号状态、游客 HTTP 授权、永久资金操作幂等、对应集成测试与文档。扑克及机器人领域代码、Q-001 至 Q-006 和实时接口范围保持原样。

## P2-01 最后一个活跃管理员

修复前运行新增 HTTP 与独立进程测试。唯一管理员自禁用返回 200，账号进入 `disabled`，活跃管理员变为 0，授权代际从 0 增为 1，既有会话查询返回 401。两名管理员并发自禁用时，两个进程均成功，活跃管理员同样归零。专项共 5 项、41 个断言，出现 2 个预期失败。

`IdentityService::setAccountStatus()` 在原 SQLite 写事务内重新检查管理员授权、目标状态与其他活跃管理员。禁用会移除最后一名 `role=admin`、`status=active` 的账号时返回 `409 LAST_ACTIVE_ADMIN`。拒绝发生在账号、授权代际、会话撤销、成功审计及成功去重写入之前。

`HttpApiTest::testLastActiveAdminDisableIsRejectedWithoutRevokingSessionOrRecordingSuccess` 和 `testLastActiveAdminMayDisableAnOrdinaryAccountAndRevokeItsSession` 验证拒绝后的管理权限、无成功记录及普通账号禁用。`IdentityServiceTest::testIndependentProcessesKeepAnAuthorizedAdminDuringConcurrentDisables` 使用同一文件库的独立 PHP 进程验证两条竞态路径。并发自禁用得到一次成功和一次 `LAST_ACTIVE_ADMIN`，相互禁用得到一次成功和一次 `AUTH_REQUIRED`。`testAdminCanCompleteRecoveryThroughTheExistingCliCommand` 实际调用 CLI 恢复并完成 U 到 P 的改密及登录。专项复测 5 项、53 个断言通过。

## P2-02 P 会话与游客签发

修复前，`HttpLoopbackTest::testFrontControllerOverNativeLoopbackWithRealCookieAndHeaders` 使用同一真实 HTTP Cookie jar，依次观察到签发游客 201、修改昵称 403、登出 403，1 项、45 个断言，出现 1 个预期失败。两项新增 `HttpApiTest` 用例还复现了持 P 登录后重放原游客请求返回 201，合计 2 项、12 个断言及 2 个预期失败。

`Api::authorize()` 在校验预认证 CSRF 后，检测有效 P 并返回 `409 ACTIVE_PLAYER_SESSION`。授权检查同时用于首次处理及写事务内的签发和去重复核。拒绝时不新增 Guest Session、Guest Player 或成功去重记录，不发送 `Set-Cookie`。原 P 与 CSRF 继续有效。U 仍受原白名单限制，匿名预认证仍可签发 G。

`HttpApiTest::testPlayerCannotCreateGuestAndKeepsTheOriginalCsrf`、`testGuestCreationReplayRechecksTheCurrentPlayerSession` 及原登录、重认证、改密和秘密响应重放测试共 5 项、118 个断言通过。真实 loopback 专项 1 项、57 个断言通过。同一 jar 观察到 `409 / 200 / 200`，无需刷新 CSRF。

## P2-03 买入和追加的永久业务键

修复前以同一 `(room_id, player_id, operation_id)` 先买入 5,000、再追加 1,000。第二笔成功，钱包变为 94,000、托管变为 6,000、房间版本增至 3。反向测试在原追加并返还后，以同键买入仍扣款。两个独立进程的并发测试也观察到第二次金额变动。专项共 3 项、9 个断言，出现 3 个预期失败。

`FundsService` 在现有 `BEGIN IMMEDIATE` 内通过 `Ledger::replayTableMove()` 查询两种账目索引，并核对适用的机器人决策。手动资金指纹包含具体操作类型、座位、金额和预期房间版本。自动再买入按其操作意图和预期房间版本查重，金额由首次执行时的计划计算。原请求重放返回已保存回执，变更任何语义参数或改用另一操作类型返回 `409 IDEMPOTENCY_KEY_REUSED`。机器人正栈 `keep_stack` 与钱包不足 `leave` 的既有重放保持无资金转移。冲突前后钱包、托管、座位、房间版本和完整流水一致，无需 HTTP 去重记录。

Phase 2A.1 继续读取旧的类型化索引键及旧指纹，SQLite 迁移 001–003 和旧账本原样保留。对基准代码已分别成功提交的同键买入、追加，更新后的代码仍可精确返回两份历史回执，禁止以该键提交新的交易。额外使用审查基准的生产代码生成磁盘版本 3 数据库及认证加密备份。将库交给更新后的服务并从旧备份隔离恢复，共验证 6 次旧成功操作重放和 4 次冲突。源库和恢复库的完整流水、房间、座位及迁移校验信息均一致。两库的总钱包 93,000、托管 7,000、正式发行 100,000、流水事务 4 笔。

`FundsServiceTest` 的对应方法为 `testBuyInBlocksTopUpWithSamePermanentOperationWithoutHttpDedup`、`testTopUpBlocksBuyInWithSamePermanentOperationAfterVacatingSeat`、`testRobotBuyInAndNoTransferDecisionShareTheOperationKey`、`testLegacyTableMoveReceiptsStillReplayAfterOpeningAndBackupRestore`、`testConcurrentBuyInAndTopUpWithSameOperationCommitOnlyOneTransfer`。最终资金专项 14 项、196 个断言通过。自动化测试按 V3 格式在临时 SQLite 中构造旧流水，覆盖旧机器人买入和同键 `keep_stack` 在恢复后的各自重放。并发测试以独立进程和同一文件库验证恰好一次资金转移。

## 验收环境与交付核对

实测 Windows x64、PHP 8.5.13 NTS、SQLite 3.54.1、Composer 2.11.2 和 PHPUnit 11.5.58。Composer 配置与锁定依赖保持原样。最低目标仍为 PHP 8.2，真实 PHP 8.2 与 Ubuntu/PHP-FPM 留待后续环境验收。

| 命令或检查 | 实际结果 |
| --- | --- |
| `composer test` | 251 项、9,775,877 个断言通过，141.465 秒。保留原有 239 项，新增 12 项。 |
| `composer test:phase2a` | 42 项、734 个断言通过，50.129 秒。 |
| `composer test:http` | 11 项、245 个断言通过，18.477 秒。含真实 loopback HTTP Cookie jar。 |
| `composer test:recovery` | 6 项、102 个断言通过，14.537 秒。旧资金记录与旧加密备份兼容在 `FundsServiceTest` 和单独的基准版本演练中验证。 |
| 核心随机模拟与 `composer scenarios` | 15,000 手、36,311 个非法动作均被拒绝，筹码漂移、重复牌、重复派奖及无法终止均为零。三组固定场景通过，1.447 秒。 |
| `composer bots:simulate` | 1,000 手、8,871 次决策、73,740 次采样，43.875 秒。性格对照通过，非法策略、异常降级、筹码漂移、重复牌、重复派奖、无法终止及私有信息泄露计数均为零。 |
| Composer 与提交前检查 | `validate --strict`、`install --dry-run --no-interaction`、`check-platform-reqs` 和 `audit` 全部通过。未发现依赖安全公告。134 个 PHP 文件通过语法检查，敏感文件、凭证模式和 `git diff --check` 检查通过。 |

自动化命令从 `backend` 运行。完整和 HTTP 专项会启动仅绑定 loopback 的临时 PHP 服务。隔离演练只使用合成账号和临时数据库。管理员保护适用于账号禁用事务，已处于零活跃管理员状态的旧库保留原记录。

交付提交是首次加入本报告的提交，可用 `git log -1 --format=%H -- docs/reviews/PHASE_2A_1_REPORT.md` 查询。发布验收以普通快进推送、`git rev-parse HEAD origin/main` 和直接查询 `git ls-remote origin refs/heads/main` 的三个 SHA 一致、`main` 工作区干净为准。实际 SHA 与远程查询结果随交付回执记录。

Phase 2A.1 已交付，待 Met 最终复审。Phase 2B 需项目所有者另行授权。
