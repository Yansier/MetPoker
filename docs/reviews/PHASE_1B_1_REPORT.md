# Phase 1B.1 核心引擎边界修复与测试报告

基准为 `288d77d08ca2709d429a71ca2ad60880502bebc0`。原始 Phase 1B 核心引擎提交为 `3ed21bcbb5d6775f9683add853013ef9c00aa921`。开工时本地和 GitHub 的 `main` 均在基准提交，工作区干净。基线复跑在 PHP 8.5.13 上通过 48 项测试、6,711,438 项断言，耗时 38.614 秒。

## 审查问题与复现结果

新增回归测试先在原实现上执行。六项审查问题均复现，修复后全部通过。

| 编号 | 修复前实测 | 修复与源码 |
|---|---|---|
| P1-01 | 三人桌短小盲全押后 A 弃牌，C 仍被要求行动，牌局停在翻牌前。 | `Game/PokerHand.php` 的 `continueAfterAction()` 先处理只剩一名未弃牌者，再检测是否还有可匹配义务。C 自动退还 50，底池 100，正常烧牌并发完公共牌。 |
| P1-02 | 80 对 60 的单挑中，小盲剩 30 且只欠 10，原实现接受投入全部 30。 | `Game/PokerHand.php` 的 `allInCategory()` 以可匹配总额区分短跟和足额跟注。超过实际义务且无人可回应时拒绝，正常跟注 10 后底池为 120，余下 20 从未投入。 |
| P1-03 | 净贡献 100/200/200/400 产生了只由 D 投入的 200 边池。 | `Pot/PotBuilder.php` 拒绝单一投入者贡献层。退款后合法净额 100/200/200/200 生成 400 和 300。多个贡献者、只有一位合格赢家的边池仍正常支付。 |
| P2-01 | `"0"`、`"1"`、`"1001"` 等开局后，整数数组键传入结算构造器导致类型错误。 | `Table/Seat.php` 界定字符串格式。`Pot/PotBuilder.php` 与 `Settlement/SettlementService.php` 以字符串身份值构造结果。`DomainEvent.php`、`SettlementResult.php`、`PotAward.php` 将 JSON 中的身份映射编码为对象。 |
| P2-02 | 原实现接受已消费牌堆。开手后外部再发牌可改变公共牌，两个手牌也会共用游标。 | `Game/PokerHand.php` 的 `start()` 验证完整未消费牌堆后进行防御性复制。不可变牌面可共享，每个牌堆的消费游标独立。生产每手使用独立安全洗牌结果。 |
| P2-03 | 直接重复调用已造成二次派奖，之后才抛出守恒异常。不一致的账本也在失败前被修改，零奖状态可反复结算。 | `Settlement/SettlementService.php` 在校验和计算全部结果后才写入。`Game/PlayerState.php` 为包括零奖在内的每个已结算状态记录一次性标记。手牌的结果读取仍为幂等。 |

## 新增或调整的回归测试

以下测试文件均在 `backend/tests`，方法名可传给 PHPUnit 的 `--filter`。

| 文件 | 方法与验收点 |
|---|---|
| `Unit/HandBoundaryTest.php` | `testFoldLeavesMatchedBigBlindWithoutExtraTurn` 验证无需过牌、唯一初始行动事件、退款、标准跑牌与守恒。 |
| `Unit/HandBoundaryTest.php` | `testShortBlindCannotTurnUnmatchableExcessIntoAllInCall` 验证非法全押被拒且保持状态，随后正常跟注且无虚构退款。 |
| `Unit/HandBoundaryTest.php` | `testAllInCallWithinMatchableAmount` 验证短于及恰好等于真实义务时的全押分类、跟注前不跑牌和退款。 |
| `Unit/HandBoundaryTest.php` | `testRespondingPlayersKeepNominalCallAndWaitForBothActions` 验证仍可回应时保留名义跟注，并在仅剩一位能行动时重新计算实际义务。 |
| `Unit/HandBoundaryTest.php` | `testUncontestedHandDoesNotRunOutAndSettlementReadIsStable` 验证弃至一人即结算、公共牌不推进和重复读取稳定。 |
| `Unit/HandBoundaryTest.php` | `testThreeWayAllInRefundPrecedesSettlementAndOnlyMatchedPotsPay` 验证 1,000/600/300 筹码的完整牌局在结算前退 400，并构造 900 和 600 两池。 |
| `Unit/HandOwnershipTest.php` | `testRejectsPartiallyConsumedDeckWithoutConsumingMoreCards`、`testExternalDrawsDoNotAlterInProgressHand`、`testHandsStartedFromSameUnconsumedFixtureHaveIndependentCursors` 验证开手牌堆状态、发牌烧牌顺序与跨手隔离。 |
| `Unit/HandOwnershipTest.php` | `testPlayerIdentityStaysDistinctAndJsonMapsAreObjects` 覆盖连续数字 ID、`"1001"` 与 `"01001"`、UUID 与带前缀 ID。`testInvalidPlayerIdsAreRejectedAtSeatCreation` 验证空 ID、控制字符和无效 UTF-8。 |
| `Unit/PotBuilderTest.php` | `testAllInAndFoldedContributionsBuildMainAndSidePots` 改用已退款的合法输入。`testRejectsUnreturnedSingleContributorLayer` 保留原非法输入并断言拒绝。`testRejectsLayerWithoutEligibleWinner` 验证独立的资格约束。 |
| `Unit/SettlementTest.php` | `testSingleEligiblePlayerWinsMatchedSidePot` 验证合格者可以独赢已匹配边池。`testRepeatedSettlementRejectsWholeRosterBeforeAnyMutation`、`testFailedSettlementLeavesStateIntactForCorrectedRetry`、`testZeroAwardRosterStillCannotBeReused` 验证重复、失败后重试和零奖结算。 |
| `Simulation/BoundaryHandsTest.php` | `testFiveThousandBoundaryHandsAndIllegalCommands` 覆盖新筹码分布及活跃轮次非法命令。 |
| `Simulation/TenThousandHandsTest.php` | `testTenThousandSeededRandomLegalHandsPreserveCoreInvariants` 保留原种子、初始筹码分布、手数和断言，并增加独立核对及非法命令注入。 |

原有 48 项测试全部保留。原有的短全押不重开、累计短全押重开、正常大盲免费过牌/加注、盲注全押直接跑牌、底池合并与奇数筹码测试均通过。

## 随机模拟

强化模拟覆盖 2–9 人稀疏座位和 20/50/100 三档大盲。开手筹码包含低于小盲、等于小盲、介于两种盲注、等于大盲、略高于大盲、非盲注倍数、奇数筹码和深短栈混合。

两组模拟均通过 `Support/SimulationAudit.php` 从公开行动记录和玩家实际投入推导下注义务、加注权、下注范围与全押可用性。从净投入重建每层的贡献者及获胜资格，检查各池派奖、奇数筹码的座位顺序以及全桌守恒。检查完整牌堆、底牌、烧牌和公共牌共 52 张且无重复。非法命令拒绝后比较当前玩家、轮次、街道、筹码、公共牌、完整牌堆位置和可见事件，然后继续执行合法动作。

| 指标 | 原始回归 | 强化边界 |
|---|---:|---:|
| 手数 | 10,000 | 5,000 |
| 主随机种子 | 20261124 | 20261201 |
| 实际耗时（秒） | 42.460 | 14.196 |
| 不足额小盲次数 | 0 | 758 |
| 不足额大盲次数 | 0 | 2,248 |
| 实际全押次数（含发布盲注与跟注耗尽筹码） | 30,764 | 16,655 |
| 其中因跟注耗尽筹码 | 20,751 | 9,827 |
| 有边池的手牌 | 7,305 | 3,941 |
| 有两个或更多边池的手牌 | 4,946 | 2,897 |
| 至少一池平分的手牌 | 707 | 423 |
| 分配奇数筹码的底池 | 178 | 181 |
| 自动跑完剩余公共牌 | 8,781 | 4,938 |
| 无需摊牌而结算 | 1,127 | 47 |
| 活跃轮次非法动作注入 | 28,100 | 8,211 |
| 活跃轮次非法动作拒绝 | 28,100 | 8,211 |
| 活跃轮次非法动作错误接受 | 0 | 0 |
| 筹码漂移 / 重复牌 / 重复派奖 / 无法终止 | 0 / 0 / 0 / 0 | 0 / 0 / 0 / 0 |

非法注入使用独立随机流，种子为主种子按位异或 `0x51A7`。分类统计如下。结算后的拒绝测试与下表分开。

| 注入类型 | 原始回归 | 强化边界 |
|---|---:|---:|
| 错误手牌 ID | 3,025 | 1,243 |
| 过期轮次 ID | 8,398 | 2,094 |
| 非当前行动者 | 2,936 | 1,195 |
| 超出最大目标 | 6,899 | 1,903 |
| 不足最低加注 | 3,565 | 595 |
| 面对跟注义务时过牌 | 3,095 | 1,163 |
| 无加注权却试图全押提高最高额 | 182 | 18 |

不足额盲注统计不含恰好等于应付盲注。模拟失败会输出种子、手牌编号、按钮、盲注、座位初始栈和截至失败的命令。

## 完整验收

| 项目 | 实际结果 |
|---|---|
| 运行环境 | PHP 8.5.13 x64 NTS、Composer 2.11.2、PHPUnit 11.5.58 |
| `composer validate --strict` | 通过 |
| `composer install` | 按现有锁文件通过，依赖无需变更 |
| `composer check-platform-reqs` | 通过 |
| `composer audit` | 通过，未发现安全公告 |
| `composer test` | 69 项通过，0 失败、0 跳过，9,773,181 项断言，56.716 秒 |
| `composer scenarios` | 单挑摊牌、累计短全押、多层边池平局三组通过 |
| PHP 语法与 Git 差异格式 | 50 个 PHP 文件语法检查通过，`git diff --check` 通过 |

## 修改文件

- 领域引擎（`backend/src/Domain/Poker`）的 `Event/DomainEvent.php`、`Game/PlayerState.php`、`Game/PokerHand.php`、`Pot/PotBuilder.php`、`Settlement/PotAward.php`、`Settlement/SettlementResult.php`、`Settlement/SettlementService.php`、`Table/Seat.php`。
- 测试（`backend/tests`）的 `Simulation/BoundaryHandsTest.php`、`Simulation/TenThousandHandsTest.php`、`Support/HandInspector.php`、`Support/SimulationAudit.php`、`Unit/HandBoundaryTest.php`、`Unit/HandOwnershipTest.php`、`Unit/PotBuilderTest.php`、`Unit/SettlementTest.php`。
- 文档为 `AGENTS.md`、`README.md`、`docs/ACCEPTANCE.md`、`docs/DECISIONS.md`、`docs/ENGINE.md`、`docs/POKER_RULES.md`、`docs/ROADMAP.md` 及本报告。

## 复审条件与剩余事项

六项审查问题已由定向测试及强化模拟验证。当前未发现本轮范围内的阻断缺陷，具备 Phase 1B 最终复审条件。

PHP 的 Composer 目标与平台配置仍为 8.2。本机现有工具仅有 PHP 8.5.13，因此真实 PHP 8.2 运行时尚待在正式部署前验收。Phase 1C 的进入以项目所有者明确指令为准。
