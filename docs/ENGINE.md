# 德州扑克核心引擎

## 1. 范围与依赖边界

Phase 1B 引擎位于 `backend/src/Domain/Poker`，是 PHP 8.2+ 的框架无关领域模块。它不读取数据库、HTTP、WebSocket、账号身份、机器人配置或系统时钟。调用方提供玩家 ID、座位、筹码、按钮、盲注和牌堆；房间层以后负责判断是否允许开手。

生产洗牌通过 `Contracts/RandomSource` 注入，`Infrastructure/Random/SecureRandomSource` 使用 `random_int()`。固定牌堆和可重复伪随机源只存在于测试代码中，不是生产配置入口。

调用方必须为生产环境的每一手新建安全洗牌结果。`PokerHand::start()` 要求完整且未消费的 52 张牌，并为该手复制牌堆。牌面是不可变值，两个牌堆各自推进游标。

Player ID 是非空、无 ASCII 控制字符的 UTF-8 字符串。数字字符串和前导零按原值区分。PHP 键控数组照常按 ID 访问，身份值始终采用原始字符串。结算结果和事件编码为 JSON 时，按玩家 ID 索引的映射使用对象，包括空映射。

## 2. 模块职责

| 模块 | 职责 |
|---|---|
| Card | 不可变牌、点数、花色、52 张标准牌堆、Fisher–Yates 洗牌、发牌与烧牌 |
| HandEvaluation | 从 5–7 张牌选最佳五张，输出稳定牌型及逐项破平键 |
| Table | 稀疏座位顺时针顺序、初始按钮与非 dead-button 轮换 |
| Betting | 动作枚举、目标额、合法动作集合、全押实际类别 |
| Game | 盲注、发牌、下注轮、逐玩家加注权、街道推进、自动跑牌与事件 |
| Pot | 原始贡献层、获胜资格、相同资格集合的实际结算池合并 |
| Settlement | 逐池牌型、平分/奇数筹码、退款、奖励、净盈亏和守恒检查 |
| Event | 公开事件与指定玩家私有发牌事件 |

## 3. 最小调用方式

```php
<?php

declare(strict_types=1);

use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\PlayerAction;
use MetPoker\Domain\Poker\Card\Deck;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Infrastructure\Random\SecureRandomSource;
use MetPoker\Domain\Poker\Table\Seat;

$hand = PokerHand::start(
    handId: 'hand-1',
    seats: [
        new Seat('player-a', 1, 1_000),
        new Seat('player-b', 5, 1_000),
    ],
    buttonSeat: 1,
    smallBlind: 50,
    bigBlind: 100,
    deck: Deck::shuffled(new SecureRandomSource()),
);

$legal = $hand->legalActions();
$hand->act(new PlayerAction(
    $hand->handId(),
    $hand->turnId(),
    $hand->currentPlayerId(),
    ActionType::Call,
));

$result = $hand->settlement(); // 未结算时为 null
```

引擎只接受当前 `hand_id + turn_id + player_id` 的动作。`bet`/`raise` 的金额是本轮累计目标额；`all_in` 的目标由服务端按当前投入加剩余筹码计算。

等待动作时，`legalActions()` 返回 call 名义额、实际可跟额、最小下注/加注目标、最大目标、逐玩家重开权、可回应对手和全押类别。手牌无需行动或已经结算时没有合法动作，调用该方法会拒绝。

## 4. 事件与信息隔离

- `publicEvents()` 只返回公开事件；私有底牌不会出现。
- `eventsVisibleTo($playerId)` 返回公开事件及该玩家自己的私有发牌事件。
- 牌堆和烧牌保留在内部；没有生产查看剩余牌面或指定未来牌面的接口。
- 全押且下注结束后公开所有仍有资格者；普通摊牌只公开获奖牌，明确输家和弃牌者不进入公开结算牌面。
- `SettlementResult` 是稳定结果对象，不是内部 `PokerHand` 状态的序列化。

未来网络层仍必须按已认证身份重新构建投影，不能把领域对象不加裁剪地广播。

## 5. 筹码与结算

每位玩家分别记录 `opening_stack`、`round_committed`、`gross_committed`、`uncalled_returned`、`net_committed`、`pot_awarded` 和最终筹码。结算强制检查：

```text
net_committed = gross_committed - uncalled_returned
final_stack = opening_stack - net_committed + pot_awarded
sum(opening_stack) = sum(final_stack)
```

无法匹配的轮内最高投入先返还，再按净贡献构造原始层。相邻且获胜资格集合相同的原始层合并为一个实际结算池，每个实际池只进行一次平分与奇数筹码分配。

`PotBuilder` 只接受已退款的净贡献，每个非空原始层都必须至少有两名实际贡献者，并且至少有一名合格赢家。`SettlementService` 在校验整个账本并算好全部奖励后统一写入玩家状态。每组玩家状态只结算一次，失败时可在纠正输入后重试。调用方通过 `PokerHand::settlement()` 重复读取同一结果。

## 6. 测试与验收命令

从 `backend` 目录运行：

```text
composer validate --strict
composer install
composer check-platform-reqs
composer audit
composer test
composer test:unit
composer test:simulation
composer scenarios
composer bots:simulate
```

测试固定牌序只通过测试辅助类构造。生产应用不得接受客户端牌序或种子。策略与引擎回归数据见 [Phase 1C.1 河牌跟弃边界复审报告](reviews/PHASE_1C_1_REPORT.md)。

## 7. Phase 1B 稳定接口

- `PokerHand::start()`：创建并推进到首个动作或自动结算。
- `PokerHand::legalActions()` / `act()`：查询并提交权威动作。
- `PokerHand::publicEvents()` / `eventsVisibleTo()`：读取领域事件边界。
- `PokerHand::settlement()`：读取幂等的结构化结算结果。
- `HandEvaluator::evaluate()`：独立牌型比较。
- `ButtonSelector` / `SeatOrder`：房间层下一手按钮与座位顺序计算。

这些接口不承诺网络 DTO、持久化 schema 或跨进程幂等；相应职责属于后续 Application、Realtime 与数据库阶段。

## 8. 机器人调用

应用层以 `PokerHand::publicSeats()`、`blinds()` 及已有只读接口构造当前行动者的 `BotDecisionContext`。`RuleBasedBotStrategy` 返回意图后，由 `BotDecisionRunner` 复验行动身份和最新合法边界并转换为 `PlayerAction`，最终通过 `PokerHand::act()` 执行。详细字段和离线模拟见 [机器人设计](BOT_DESIGN.md)。
