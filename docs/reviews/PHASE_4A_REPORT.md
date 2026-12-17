# MetPoker Phase 4A 生产候选验收

基准 `695babc81282c3949de34807bb7e419e67c4d3a9`。开工时本地 HEAD、`origin/main` 和直接查询的 GitHub main 一致，工作区干净。范围为部署与验收、运行日志路径、SQLite 测试夹具和真实浏览器测试稳定性。核心扑克规则、机器人策略、钱款事务、账号政策和游戏节奏沿用已验收版本。

## 部署交付物

- `deploy/build.py` 从不可变 Git 提交与锁文件构建。包包含 Vue 生产产物、PHP 生产源码、锁定 vendor、迁移、CLI、部署模板和中文手册，附外部 SHA-256 和包内逐文件校验清单。
- `deploy/metpoker` 管理同一台宿主的单一 MetPoker 实例。首次初始化新数据库、密钥、管理员及默认机器人，支持重复安装状态核对、SSL/WSS 诊断、实例排空、加密备份、指定版本更新、兼容回退和显式正式恢复。
- 隔离 Linux 工作流验收真实 PHP 8.2 与完整回归，原生部署专项使用独立 systemd/FPM/Nginx，负载采用 HTTPS/FastCGI/WSS 通信。工作流只在专用候选分支或明确调度时运行。

[宝塔快速安装](../DEPLOYMENT_QUICKSTART.md) · [单实例运维](../OPERATIONS.md)

## Windows 实测

环境为 Windows x64、PHP 8.5.13 NTS、SQLite 3.54.1、Node.js 22.23.4、Python 3.12.3 和 Chromium 160.0.8195.19。

| 项目 | 实际结果 |
| --- | --- |
| 完整 PHPUnit | 351 项、9,777,609 条断言通过。10,000 手原始模拟与 5,000 手边界模拟通过，36,311 次注入非法行动均拒绝 |
| 完整 Vitest 和 Chromium | Vitest 102 项、Chromium E2E 31 项通过。浏览器首轮复现共享测试管理员限流和收尾仍有活动手，夹具按实际 Retry-After 等待一次并用合法动作结束该手后完整通过 |
| 固定场景 | 单挑摊牌、累计不足额全押、多层边池平局等 3 个场景通过 |
| 机器人全牌局 | 1,000 手、8,871 次决策。1,000 次注入非法命令均拒绝，非法策略输出、回退、资金漂移、重复牌、重复派奖及信息泄露均为 0 |
| 原实时档 Windows 对照 | 20 连接、4 房、30 秒预热和 360 秒测量。857 次动作提交，496 次客户端确认。命令 P95 26 ms、P99 36 ms，循环滞后 P99 14 ms，权威 PHP 内存峰值 10 MiB。隐私、资金漂移、重复返还、未确认动作和结束时托管均为 0 |
| 构建、依赖及静态检查 | TypeScript、生产构建、Composer 严格校验与平台要求、PHP 语法通过。Composer 和 npm 审计未报告漏洞 |
| 包验证 | 在独立本地 Git 快照构建并校验包内容，240 个文件，仅 Workerman 和其协程库两项第三方 PHP 生产依赖。坏 SHA-256 和坏内容清单均被拒绝 |

早期两个 Git 标识及其对应的本地包如下。两份包仅用于 Windows 打包自检。

| Git 标识 | 对应源码与包 |
| --- | --- |
| `60eb387b4af45ecb91e74416b45d513c6cc71ae8` | 隔离快照仓库的根提交。包 371,505 字节，SHA-256 `b66b24a50212b5e3c7d71e07453a08bb71ab087700b4c5ec35697b150eeb8260` |
| `63022f173a3a12d4bf258a9bc6b4f714118c4db8` | MetPoker 仓库中以本阶段基准为父提交的首个候选。包 372,633 字节，SHA-256 `3df4e5634c19b2c5bf19d0c1622b83416046f72e6205f69de4b8dd3c7731a508`。此源码提交随后触发首轮 Linux 验收，结果见 [首轮 Actions](https://github.com/Yansier/MetPoker/actions/runs/49977015943) |

## SQLite 争用调查

Phase 3B.2 首次并行 PHP 验收的三个调用栈均落在 `RealtimeSessionActivityTest::setUp()`，`MigrationRunner::migrate()` 发下一条 SQL 前调用 `SqliteStore::respectDeadline()`。该路径表明事务预算已用完，与捕获第二写入者 `PDOException` 的分支不同。

同一临时库仅打开一个数据库连接，用时钟回调延迟 120 毫秒，可复现实时连接 100 毫秒事务预算到期。变更夹具按生产顺序迁移，先用既有离线连接完成迁移，再关闭并打开实时连接。新增回归证明实时迁移失败会回滚，离线迁移通过，实时读取完整 schema 时仍用 5 毫秒锁等待。专项在独立临时库连续三轮通过，每轮 11 项、212 条断言，并与完整回归共同运行。生产 SQLite 的忙等待、写预算和恢复重试无需调整。真实第二写入者及实际多进程保护继续由既有测试验证。

## 业务与权限复核

| 边界 | 复核点与现有证据 |
| --- | --- |
| 牌局及机器人 | 服务端规则引擎拥有动作权威，机器人从受限上下文出牌。核心模拟、固定场景及浏览器分别覆盖合法行动、边池、重连和私牌分离 |
| 身份及管理 | FastCGI 根据实际 TLS 注入 HTTPS 标志。Cookie、精确 Origin、CSRF、近期认证、本人历史和管理员权限由既有授权链复核 |
| 资金及恢复 | 正式筹码和练习筹码分表；已结算手保留原回执，未结算手按检查点作废，返还守护永久幂等键。离线迁移由权威锁保护，更新受实例运维锁串行 |
| 运行文件 | Nginx 静态根只包含前端，敏感路径显式拒绝，FPM 仅提供本站入口，桥接端口只监听 loopback。密钥、库、备份及日志均置于独立目录 |

## Linux 部署和稳定性验收状态

所有者授权后，在 `codex/phase-4a-ci` 推送候选，使用 `contents: read` 和固定 Git 提交标识的 Actions 依赖。原生作业仅使用空白实例、临时管理员凭证、本机回环及测试域名 `metpoker.test`。作业用临时 CA 签发服务器证书，浏览器与命令行均验证证书和主机名。

| Linux 验收整改 | 复现及处理 |
| --- | --- |
| PHP 8.2、SQLite 夹具与工作流 | Ubuntu 系统默认源未提供 PHP 8.2 FPM，改用固定版本的 PHP 配置 Action 准备真实 8.2 CLI 与 FPM。回归数据库清理先关闭最后一条测试连接并清除 PHP 文件状态缓存，再按实际 WAL 文件状态判断。CI 的 Bash 用 `pipefail` 保留 `tee` 前的失败退出码 |
| 独立部署配置 | 保留 root 管理的实例路径约束，隔离测试移往其自有父目录。FPM 使用 syslog 适配 systemd 日志套接字，Nginx 使用合法的 `metpoker_nginx` 日志标签，FastCGI 使用固定的后端入口真实路径 |
| HTTPS 登录 | 匿名 `GET /api/v1/auth/me` 返回 401，但 `GET /api/v1/auth/csrf` 返回 400。对无请求体的 GET，Nginx 仅在内容字段有值时才传给 FPM，修复后 Chromium 实际提交登录并取得 HTTP 200。后端请求校验保持原样 |
| 显式更新与回退 | 系统实测在 60 秒内连续启动时触发服务启动限制。显式、持实例锁的离线维护操作只为相关服务清除计数并启动一次。systemd 自身崩溃自动重启继续使用既有限速。故障注入同时校验 FPM 应用探针失败和旧版本已恢复两条证据 |
| Linux 浏览器 | 九人桌 390 px 下 Linux 字体布局使相邻座位重叠约 33 × 4 px。移动端座位卡行距局部收紧。基于权威行动者选择操作页面，测试失败时清理房间，防止占用机器人的失败影响后续用例。继续检查 360、390、1024、1280 和 1440 px，重叠门槛沿用既有值 |
| Linux 负载夹具 | 首次进入负载时，Nginx 在 FPM socket 创建前收到 CSRF 请求，夹具失败收尾一直未退出，最终作业超时，六分钟统计文件为空。改为等待 FPM socket，限制测试子进程收尾及单档总时长，保留原测量时长、最低动作数和验收阈值。[超时运行](https://github.com/Yansier/MetPoker/actions/runs/49980746616) |

部署参数的语义见 [Nginx FastCGI 文档](https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html#fastcgi_param) 和 [systemctl 文档](https://www.freedesktop.org/software/systemd/man/latest/systemctl.html)。

### 全量回归和原生部署

实际环境为 GitHub Actions 的 Ubuntu 24.04.5 LTS x86_64、PHP 8.2.36 CLI 和 PHP-FPM、SQLite 3.45.1、Nginx 1.24.0、Workerman 5.2.4、Chromium 160.0.8195.19。CLI `PHP_INT_SIZE` 为 8，CLI 与 FPM 分别使用 `/etc/php/8.2/cli/php.ini` 和 `/etc/php/8.2/fpm/php.ini`。预检执行 SQLite STRICT 建表与回滚，集成测试验证 WAL、迁移和争用。实际 FPM 验证 PHP 应用入口及 SQLite、mbstring、OpenSSL、sodium 等扩展。

源码 `4036c4522cb9d3c5ccfcc987d6131440a6db3641` 的 Ubuntu 回归已通过。351 项 PHPUnit、9,777,633 条断言，包含 15,000 手核心随机回归和 36,311 次非法行动拒绝。3 个固定牌局、102 项 Vitest、31 项真实 Chromium 通过。Composer 严格校验、锁文件、平台要求、审计、PHP 语法、npm 审计、TypeScript 与生产构建均通过。[Linux 工作流](https://github.com/Yansier/MetPoker/actions/runs/49988442172)

Linux 机器人模拟完成 1,000 手、8,742 次决策，1,000 次注入非法命令全部拒绝。策略原始非法输出、回退、资金漂移、重复牌、重复派奖、未终止及信息泄露均为 0，性格观察和覆盖均通过。决策耗时 P95 6.76 ms，P99 8.36 ms。[模拟统计](https://github.com/Yansier/MetPoker/actions/runs/49988442172/artifacts/17084939918)

同一工作流在原生部署作业从不可变源码构建并安装候选包，验证外部 SHA-256、逐文件清单及篡改拒绝。实际演练首次安装、同版本重复安装、目录与端口冲突保护、Nginx 配置检查、前端子路由、HTTPS API、真实 Chromium 登录及改密、普通和练习房 WSS 游戏。强杀权威进程后 systemd 启动新 PID，真实托管恢复为 0。安装、更新、回退及显式恢复期间使用独立的 systemd 服务，恢复专项比对钱包、托管、账本、牌局、结算和统计，核对账号密码哈希保留和会话失效。

首次及重复安装均为 1 个管理员、12 个默认机器人、13 笔发放和 1,300,000 筹码。浏览器业务、强杀恢复、更新回退和正式恢复后，钱包总额与发放总额均为 1,300,000，托管余额为 0。故意让候选 FPM 返回 503，确认旧代码使用当前兼容数据库重新就绪并保留维护状态。完成 `start`、`restart`、备份策略更新、加密备份、隔离恢复和显式正式切换后，再次通过 `doctor --web`。[原生验收及资源记录](https://github.com/Yansier/MetPoker/actions/runs/49988442172/artifacts/17088168222)

### 生产拓扑负载

两档均使用 Nginx HTTPS、独立 PHP-FPM 和 WSS 到 Workerman，限制在两个逻辑 CPU。沿用 20 连接、4 个六人房、30 秒预热和已有延迟、队列、隐私及账目阈值。

| 测量 | 动作提交 / 客户端确认 | 命令 P50 / P95 / P99 | 循环滞后 P99 | 近期手牌 / 手牌事件 / 帧峰值 | 正式结算 |
| --- | --- | --- | --- | --- | --- |
| 360 秒，门槛 500 次 | 858 / 485 | 6 / 9 / 13 ms | 1 ms | 17 / 37 / 10,603 B | 32 |
| 1,800 秒，门槛 2,500 次 | 2,663 / 1,328 | 6 / 9 / 12 ms | 1 ms | 20 / 40 / 13,995 B | 98 |

两档执行了旁观同步、非法动作拒绝、重连恢复、追加、离座和重新入座，持久命令队列峰值均为 1。隐私错误、合法动作拒绝、未确认动作、异常断开、心跳超时、筹码漂移、重复返还、结算屏障差异均为 0。排空后托管、房间、牌局、有效座位、排队项和练习筹码均为 0。[负载原始 JSON](https://github.com/Yansier/MetPoker/actions/runs/49988442172/artifacts/17088168222)

### 已验收的生产候选包

| 项目 | 实际值 |
| --- | --- |
| 源码提交 | `4036c4522cb9d3c5ccfcc987d6131440a6db3641` |
| 工作流 | [49988442172](https://github.com/Yansier/MetPoker/actions/runs/49988442172)，全量回归、原生部署及负载、制品校验三项通过 |
| 正式候选制品 | [下载 ZIP](https://github.com/Yansier/MetPoker/actions/runs/49988442172/artifacts/17088545993)，含压缩包、同名 `.sha256` 和 `manifest.json`。GitHub 保留 90 天 |
| 实际安装包 | `metpoker-4036c4522cb9d3c5ccfcc987d6131440a6db3641.tar.gz`，372,419 字节 |
| 安装包 SHA-256 | `875ced3cb9a81da0a3cb0fcfc0436f48d4a102bc166266f4947630b0305f2b6a` |
| 清单 SHA-256 | `3875038de0825ec3308d126d4420beef88da38995ed797316b5773cae880ed3d` |

完整文件名和逐文件 SHA-256 见制品中 28,808 字节的 `manifest.json`。包内 240 个文件，清单记录其中 239 个，并由外层包 SHA-256 覆盖清单本身。包含后端源码 121 个，前端 `dist` 12 个，迁移 9 个，CLI 和 HTTP 入口 3 个，部署脚本和模板 7 个，中文手册 2 个，Composer 描述和锁文件 2 个，生产 `vendor` 82 个，版本和清单文件 2 个。两项生产依赖为 Workerman 5.2.4 和 Workerman Coroutine 1.1.7。已核对包内版本戳和下载清单，并验证拒绝错误包摘要和篡改文件。

制品校验作业下载原生验收作业的同一包，复核 SHA-256、Git 版本戳和清单后发布。`main` 交付提交在验收源码之上仅更新文档，包内手册对应验收源码版本。运行代码、部署工具、工作流、迁移和依赖均无后续变更。[制品校验作业](https://github.com/Yansier/MetPoker/actions/runs/49988442172/job/154104287691)

## 2核4GB共享服务器部署兼容性与资源控制

| 项目 | 方案与状态 |
| --- | --- |
| 原生实例实测 | 浏览器冒烟完成时 Workerman 与 FPM 的 cgroup 内存峰值分别为 20.1 MiB、98.6 MiB，累计 CPU 时间为 0.421 s、1.196 s。新装数据约 544 KiB，单版本发布目录约 2.4 MiB。更新和恢复演练完成后，含多个版本、测试库及备份的实例约 13 MiB |
| 推荐初始配置 | 专用 3 个按需 FPM 子进程，PHP 单请求 128 MiB。FPM cgroup 768 MiB、权威 320 MiB。预检至少 768 MiB 可用内存、1 GiB 可用空间，备份另预留 SQLite 主库及伴随文件空间 |
| 宝塔隔离 | 独立 vhost，独立代码、数据、配置、日志、密钥和备份。共享已有 PHP 二进制及 Nginx。独立 FPM socket 与权威单实例，两处 TCP 监听只在 loopback |
| 最少人工操作 | 创建本站 HTTPS，上传并校验候选包，运行一次安装命令并输入首管理员凭证，接入本站片段后验证 Nginx 并平滑重载，最后运行 `doctor --web` |
| 共享影响 | 首装创建专用 nologin 用户与命名 systemd 定义。Nginx 配置验证和平滑重载涉及共享主进程。构建、测试及依赖准备在隔离环境执行。备份周期默认每日及保留 14 天，预检宿主日志空间设置 |
| 4B 预检 | 核对 Ubuntu、宝塔、PHP CLI/FPM 路径、模块及用户、端口占用、实际空闲资源、域名解析与证书。域名 `metpoker.xhimier.com` 只用于部署参数和文档。Ubuntu 22.04 和实际宝塔共租环境待正式预检 |

| 负载资源采样 | 360 秒档 | 1,800 秒档 |
| --- | --- | --- |
| PHP-FPM 峰值 RSS / 累计 CPU / 单核峰值 | 187.5 MiB / 4.70 s / 89.94% | 187.5 MiB / 4.70 s / 89.44% |
| Workerman 峰值 RSS / 累计 CPU / 单核峰值 | 81.5 MiB / 17.13 s / 14.99% | 82.6 MiB / 130.48 s / 15.49% |
| Nginx 峰值 RSS / 累计 CPU / 单核峰值 | 15.9 MiB / 0.68 s / 3.50% | 15.8 MiB / 1.82 s / 3.50% |
| SQLite 及伴随文件峰值 | 5.30 MiB | 6.75 MiB |

每 2 秒对各服务进程组采样，RSS 是该组进程的合计并可能重复计入共享页。单核峰值以一个逻辑 CPU 的满载为 100%。本次 runner 可用内存规模约 16 GiB，负载进程限制为两个逻辑 CPU。两档实例文件系统最少仍有约 83.6 GiB 空间。这些观测支持保留现有轻量初始配置与预检下限，正式机的共享进程压力和长期备份空间需按实测复核。[资源原始 JSON](https://github.com/Yansier/MetPoker/actions/runs/49988442172/artifacts/17088168222)

## Git 交付与阶段状态

基准为 `695babc81282c3949de34807bb7e419e67c4d3a9`。`codex/phase-4a-ci` 保留通过 Linux 验收的源码 SHA，`main` 以普通快进接收该源码及本报告所属的文档提交。交付以本地 HEAD、`origin/main` 和 GitHub `main` 的直接回读为准。[GitHub main](https://github.com/Yansier/MetPoker/commits/main/)

Phase 4A 已交付，等待 Met 最终复审。实际宝塔部署留待 Phase 4B 授权。Windows 试玩入口以只读请求核对返回 HTTP 200，本轮沿用原实例、数据库、账号和密钥。
