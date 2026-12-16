# Phase 3A.2 牌桌行动表现与沉浸式结算体验

开发基准为 Phase 3A.1 的 `52bf12fd070989398dbc26ea5338fa924c6c5405`。开工核对本地 `main`、`origin/main` 与 GitHub `main` 一致，工作区干净。范围为牌桌行动与近期结算显示。

## 行动表现与默认设置

真人与机器人共用一个权威行动席标记。真正开放行动时显示暖金高亮和座位进度条，观察与暂停用独立状态。旧的行动文字和记录保留。动作提示从提交后 `hand_id` 和事件序号消费，普通加注显示累计目标，跟注性全押显示本次投入。宽桌将单条提示放在行动者旁边，七至九人桌或空间不足时显示在桌内。恢复快照和非相邻版本同步只更新记录。减少动效模式仍显示提示。

详细结算默认自动打开，房间右栏可以设为简洁面板，也可在任一模式下从「游戏记录」回顾最近一手或更早的近期结算。设置仅保存在当前浏览器。查看旧手时，WS 与行动条仍使用当前权威时钟，房间照常开手和处理超时。旧结果以手牌标识固定，新结果以独立入口打开。Esc、关闭和返回牌桌只修改视图。原 1000 ms 观察、4000 ms 展示及既有音效行为继续生效。

## 数据结构与访问边界

权威进程在提交有效终局后捕获由值组成的 `SettledHandPresentation`，每房保留至多 20 手。公共值包括 `hand_id`、结束原因、已经发出的公牌、赢家公开底牌、各池实际派奖及总额。本人的两张底牌和资金细目单独按真人 Player ID 存放。快照不持有牌局、领域结算对象或未公开机器人牌。房间关闭或权威重启后，近期值随实时缓存释放。

详情由 `GET /rooms/{room_id}/hands/{hand_id}/presentation` 按手读取。HTTP 和桥接验证当前会话，权威核对房间访问权与本人当前占用的有效席位，再检查该手参与身份。旁观者和未参与的管理员只能读取公开部分。未公开赢家显示「未公开底牌」。呈现层复用引擎 `HandEvaluator` 对获准的已知牌评价，返回真实最佳五张和有序比较点数。弃牌者的本人牌型标明参考用途；不足五张时保留实际发牌并解释无法成型。

净投入取权威 `gross_committed - uncalled_returned`，净盈亏取权威 `pot_awarded - net_committed`。主池、边池、平分和奇数筹码直接采用结算分配。正式历史与加密私牌沿用原存储。客户端的详情请求按当前选择和身份失效，断线先释放私有详情，重连后重新读取原选手牌。

## 修改文件

| 范围 | 文件 |
|---|---|
| 实时应用层 | `GameService.php`、`HandPresentation.php`、`RoomAuthority.php`、`SettledHandPresentation.php` |
| HTTP 与通信 | `RoomRoute.php`、`BridgeServer.php`、`WebSocketServer.php` |
| 前端页面与组件 | `RoomView.vue`、`PokerTable.vue`、`HandRecords.vue`、`SettlementDialog.vue`、`RankDisplay.vue`、`main.css` |
| 前端数据与展示 | `types.ts`、`realtime/settlement.ts`、`utils/handRank.ts`、`utils/handRecords.ts` |
| 测试与负载 | `SettledHandPresentationTest.php`、`RealtimeGameTest.php`、`RealtimeWireTest.php`、`run-realtime-load.php`、`settlement.test.ts`、`e2e/poker.spec.ts` |
| 文档与阶段 | `AGENTS.md`、`README.md`、`UI_DESIGN.md`、`FRONTEND.md`、`API_CONTRACT.md`、`WS_PROTOCOL.md`、`REALTIME.md`、`SECURITY.md`、`DECISIONS.md`、`ACCEPTANCE.md`、`ROADMAP.md`、本报告 |

## 自动化验收

- `composer test` 通过 336 项、9,777,482 个断言。15,000 手核心随机回归的 36,311 个注入非法动作全部拒绝，筹码漂移、重复牌、重复派奖和无法终止均为 0。
- 三个固定场景通过。1,000 手机器人模拟完成 8,871 次决策，非法策略输出、fallback、筹码漂移、重复派奖、无法终止及信息隔离问题均为 0。
- `composer test:realtime` 通过 74 项、1,504 个断言，涵盖 HTTP、WS、真实证书校验的 WSS 和近期结算访问边界。`composer test:realtime-faults` 通过 6 项、312 个断言，`composer test:recovery` 通过 7 项、131 个断言。
- `npm ci` 使用原锁文件，安装 95 个依赖包。Vitest 通过 86 项，包含六类动作及全押口径、真实排名字段展示、偏好和过期详情请求。前端类型检查和生产构建通过。Composer 严格校验、平台要求及锁定依赖审计通过，Composer 与 npm 审计无漏洞公告。
- 真实 Chromium 全套 17 项通过，保留原 15 项。两项新对局验证默认弹窗、下一手继续行动、观察期和真人计时、关窗后正常动作、原有超时、旧结果固定、暂停和重连授权。三人全押场景在 1440×900、1280×720、1024×768、390×844 和 360×800 检查主边池弹窗、关闭与返回按钮边界。原满座回归检查 2–9 席位、6/9 满座、长昵称和 500,000,000 临时桌栈，9 人活动手另检查中置提示在五种视口不与牌面、座位或操作按钮重叠。1280 px 初次检测发现原提示锚点遮挡，改为公牌上方的独立行并复验。机器人对局校验减少动效后提示仍可见。
- 172 个 PHP 文件通过语法检查，`git diff --check`、敏感信息与无关产物扫描通过。音效代码、素材及依赖锁文件保持原样。

## 基准负载

原 `composer realtime:load` 使用种子 `20261202`，20 个连接、4 个六人房，预热 30 秒，正式测量 360 秒。保留 Phase 3A.1 的节奏及阈值。

| 指标 | Phase 3A.1 | Phase 3A.2 | 阈值 |
|---|---:|---:|---:|
| 已提交动作 | 867 | 805 | ≥ 500 |
| 客户端行动回执 | 513 | 450 | — |
| 命令 P95 | 58 ms | 25 ms | ≤ 250 ms |
| 命令 P99 | 104 ms | 32 ms | ≤ 1000 ms |
| 事件循环 P99 | 20 ms | 14 ms | ≤ 100 ms |

单房近期结算峰值 20 手，当前手事件峰值 34 条，版本缓存峰值 64。WS 帧峰值 11,181 字节，发送缓冲峰值 0。隐私问题、非法动作被接受、合法动作被拒或无回执、筹码漂移、重复返还、结算屏障差异及异常断连均为 0。房间清理后托管和待处理队列为 0。

独立详情读取档 `--warmup=10 --seconds=90 --min-actions=100 --detail-reads` 保持相同并发规模。598 次在座及旁观详情读请求的 P95/P99 为 41/52 ms，详情最大 933 字节。同期完成 211 次行动，命令 P95/P99 为 16/21 ms，事件循环 P99 为 15 ms。该短档独立记录，不用于替代原 360 秒基准。

## 本地试玩与环境限制

试玩地址为 `http://127.0.0.1:5181`。Windows 正在运行的预览占用 npm 原生依赖，先按现有安全关停脚本释放，再完成 `npm ci` 与重启。关停前后无托管、待处理申请或进行中的手牌。原库 1 个账号、13 个 Player、13 个钱包、13 笔账本事务、钱包合计 1,300,000。原库没有正式已结算记录。重启恢复关闭一间闲置房，账号、钱包及正式结算数据的只读摘要一致。管理员登录验证通过，凭证文件及加密密钥摘要一致。

实测使用 Windows x64、PHP 8.5.13、SQLite 3.54.1、Node 22.23.4 和 Playwright Chromium。最低目标仍是 PHP 8.2。真实 PHP 8.2、Linux/PHP-FPM 和生产部署留待后续环境验收。近期结算在房间权威缓存内有效；正式历史保留按既有系统处理。Phase 3B 需另行授权。

## Git 与阶段状态

交付沿用 `main`，基准 `52bf12fd070989398dbc26ea5338fa924c6c5405` 为交付提交的父提交。提交消息为「优化牌桌行动反馈与沉浸式手牌结算体验」。通过验收后正常快进推送到 `origin/main`，用 `git ls-remote origin refs/heads/main` 对照本地 HEAD 和追踪分支。最终 SHA 见交付回执。

Phase 3A.2 已交付，等待 Met 远程架构与代码审查及项目所有者实际游戏体验验收。
