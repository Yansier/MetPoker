# MetPoker

MetPoker 是面向个人和少量朋友的私人网页端无限注德州扑克项目。项目不涉及真实货币、充值、提现、筹码交易或现金兑换；首要目标是规则正确、牌局公平、资金账目可审计，以及长期可维护。

## 当前状态

Phase 4B.0.2 宝塔 Lua 兼容与中断安装恢复待 Met 远程复审。[前端与本地预览](docs/FRONTEND.md) · [宝塔快速安装](docs/DEPLOYMENT_QUICKSTART.md) · [恢复命令、验收与生产候选](docs/reviews/PHASE_4B_0_2_REPORT.md)

## 技术栈

- 前端：Vue 3、Vite、TypeScript、Pinia、Vue Router、Vitest、Playwright
- 后端：PHP 8.2+、Composer、PHPUnit
- 实时服务：Workerman、WebSocket
- 数据存储：SQLite、PDO
- 生产环境：Ubuntu、Nginx、HTTPS/WSS

首版采用单服务器、单权威游戏进程。扑克规则引擎保持纯 PHP、框架无关，不依赖网络、数据库、认证状态或真实系统时钟。

## 目录

```text
backend/                 Composer 项目
  bin/metpoker.php       迁移、管理员、机器人、账目和备份 CLI
  public/index.php       PHP HTTP 入口
  src/Domain/Poker/      框架无关的德州扑克核心引擎
  src/Domain/Bot/        基础策略、评估、配置及再买入计划
  src/Application/Bot/   受限投影及动作提交前校验
  src/Application/       认证、资金、历史、审计和配置用例
  src/Infrastructure/    SQLite、安全随机、时钟和备份适配器
  tests/                 PHPUnit 单元、模拟及 SQLite/HTTP 集成
database/migrations/     版本化 SQLite 迁移
var/                     本地运行数据，Git 忽略，于 Web 根目录之外
frontend/src/            Vue 大厅、牌桌、个人档案及管理后台
docs/                    产品、架构、协议、安全与验收契约
```

## 文档索引

- [产品需求](docs/PRD.md)
- [总体架构](docs/ARCHITECTURE.md)
- [核心引擎使用说明](docs/ENGINE.md)
- [扑克规则](docs/POKER_RULES.md)
- [机器人设计](docs/BOT_DESIGN.md)
- [数据库设计](docs/DATABASE.md)
- [HTTP API 契约](docs/API_CONTRACT.md)
- [WebSocket 协议](docs/WS_PROTOCOL.md)
- [安全设计](docs/SECURITY.md)
- [验收与测试矩阵](docs/ACCEPTANCE.md)
- [开发与部署规划](docs/DEPLOYMENT.md)
- [决策记录](docs/DECISIONS.md)
- [开发路线](docs/ROADMAP.md)
- [Phase 1B 实现与测试报告](docs/reviews/PHASE_1B_REPORT.md)
- [Phase 1B.1 修复与复审报告](docs/reviews/PHASE_1B_1_REPORT.md)
- [Phase 1C 实现与验收报告](docs/reviews/PHASE_1C_REPORT.md)
- [Phase 1C.1 河牌跟弃边界复审报告](docs/reviews/PHASE_1C_1_REPORT.md)
- [Phase 2A 实现与验收报告](docs/reviews/PHASE_2A_REPORT.md)
- [Phase 2A.1 远程审查修复报告](docs/reviews/PHASE_2A_1_REPORT.md)
- [实时运行说明](docs/REALTIME.md)
- [Phase 2B 实现与验收](docs/reviews/PHASE_2B_REPORT.md)
- [Phase 2B.1 实时编排审查修复](docs/reviews/PHASE_2B_1_REPORT.md)
- [Phase 3A 可玩前端与验收](docs/reviews/PHASE_3A_REPORT.md)

## 开发原则

1. 服务端是牌局与资金的唯一权威；客户端只提交意图并展示按身份裁剪后的投影。
2. Account（登录账号）与 Player（游戏身份）分离；机器人没有登录凭证。
3. 普通房永久筹码与练习房临时筹码完全隔离，所有金额均为非负整数。
4. 管理员无牌局内特权，不得查看未公开牌、操纵发牌、底池或机器人行动。
5. 每一阶段达到验收条件并经确认后，才进入下一阶段。

## 本地开发与测试

在 `backend` 目录使用 64 位 PHP 8.2 及以上版本。Phase 2A 需要 PDO SQLite、SQLite3、mbstring、OpenSSL 和 Sodium。安装锁定依赖后可以分别执行以下测试。

```text
composer install
composer test
composer test:unit
composer test:simulation
composer test:phase2a
composer test:http
composer test:recovery
composer test:realtime
composer test:realtime-faults
composer realtime:example
composer realtime:load
composer scenarios
composer bots:simulate
```

`test:simulation` 使用固定种子运行 10,000 手原始回归和 5,000 手强化边界牌局，在活跃行动轮次注入非法命令。`scenarios` 输出三组可重复的验收牌局。Composer 的 `platform.php` 固定为 8.2.0。详细接口与边界见 [核心引擎说明](docs/ENGINE.md)。

本地创建独立 SQLite 库和首管理员见 [开发与部署规划](docs/DEPLOYMENT.md)。HTTP 房间请求经桥接由权威进程处理。多人示例和负载脚本使用真实 HTTP 与 WS。[实时运行说明](docs/REALTIME.md)

本仓库暂不附带开源许可证；许可证选择由项目所有者后续确认。
