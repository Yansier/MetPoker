# MetPoker Phase 4B.0.1 共享运行身份适配

开发基准为 `457a9619342ddc7d04f0a17d73338499ade215e2`，Phase 4A.1 已验收运行源码为 `00beb62b2cf2bbb9d56d1ed503c60b3bcf15cdd1`。本轮范围为部署脚本、部署模板、部署及负载验证和运维文档。

## 目标环境与接入边界

所有者提供的生产只读预检显示，Ubuntu 22.04.1 x86_64 与宝塔共用宿主，Python 3.10.6、PHP CLI/FPM 8.2.35、SQLite 3.37.2、Nginx 1.30.4。Nginx 与现有 PHP worker 共用 UID/GID 1000（`www`），因此原先由 `www` 直接连接 MetPoker FastCGI 的部署方案不适用。新实例从空库初始化，使用所有者另行输入的管理员凭证。

目标为 `metpoker.xhimier.com`，2 核、3.8 GiB 内存，预检时可用 2.8 GiB，磁盘剩余 22 GB，18790 和 18791 无发现监听。拟复用 `/www/server/php/82/bin/php`（CLI 配置 `/www/server/php/82/etc/php-cli.ini`）、`/www/server/php/82/sbin/php-fpm` 和 `/www/server/nginx/sbin/nginx`。这些值来自所有者预检，安装前仍需复核。

外层宝塔 Nginx 继续负责 TLS、静态前端和 WebSocket。API 经 Unix HTTP socket 转到独立 Nginx 网关，网关使用专用 UID 连接模式为 `0600` 的 FastCGI socket。FastCGI 目录限制为 `root:metpoker-gateway` 和 `0750`。网关的共享主组仅用于 HTTP socket 目录，私有附加组用于读取本站配置和进入 FastCGI 目录。外层配置通过 root 专有 include 持有转发凭证，网关拒绝缺少有效凭证的本机请求。部署工具负责网关的安装、启动检查、更新、回退、停止及日志，保留 Phase 4A.1 的外层 Nginx 变更前置保护。

外层为每个 API 请求覆盖内部地址和 TLS 元数据，PHP 收到该连接的真实 `REMOTE_ADDR`。网关仅转交业务使用的 Cookie、Origin、CSRF、请求 ID 及账号上下文等字段，PHP 沿用现有授权与限流。正式预检还须确认外层网关所见地址真实可信，现有 PHP worker 无法读取转发凭证或打开可信 Nginx 进程内存。该控制限定于 MetPoker 接入链路。共享主机的完整安全边界须按实际环境核对。[运维与预检](../OPERATIONS.md)

## Linux 回归与兼容性

隔离作业使用 Ubuntu 22.04 与 24.04，构建和打包夹具使用 Python 3.12+，运维命令在系统 Python 下执行。原生 `doctor --web` 独立读取 PHP CLI 与 FPM 的版本、配置、SQLite 和扩展。迁移依赖已有的 SQLite STRICT、JSON1 和事务能力，备份沿用 `VACUUM INTO` 和加密恢复流程。

第一轮原生安装在 FPM socket 打开前的权限核对中暴露 systemd 重新设置运行目录属组的问题。修正后由服务自己的组配置建立目录边界，网关正常通过 FPM 探针。[首轮诊断](https://github.com/Yansier/MetPoker/actions/runs/50042535246)

| 原生验证 | 通过条件 |
| --- | --- |
| 共享身份与 Unix 接入 | 外层 Nginx worker 和模拟其他站点的 PHP-FPM worker 使用同一 `www` UID。隔离网关以不同 UID 运行。模拟 PHP 直接连接本站 FastCGI 失败，缺少代理凭证的 Unix HTTP 请求返回 403，且 `www` 无法读取配置凭证或打开外层 worker 内存 |
| 真实来源和业务授权 | 不同本机源地址各经 TLS 连接。首个地址的第 31 次登录请求触发原 IP 限流，改变公开转发头无法改变结果，第二个真实源地址保有自己的额度。另验证安全 Cookie、Origin、CSRF、匿名及游客管理员接口拒绝和游客会话读取 |
| 真实 Chromium 与 WSS | 管理员登录、管理接口授权、改密、正式及练习混合牌局、游客练习及账目检查。保留全量 E2E 的公开/私有投影验证 |
| systemd 及故障隔离 | 首装、重复安装、停止和重启管理三个本实例服务。强杀网关后自动恢复，权威 PID 及原资金保留。模拟网关配置无效时，原版本回退，外层模拟站点继续服务 |
| 版本、资金与恢复 | 同片段更新和回退成功，外层片段变更、无效配置或跨配置回退提前拒绝。原有 FPM/TLS 探针故障、权威强杀资金恢复、加密备份、隔离恢复与正式恢复继续验证 |

候选源码 `8c675f04924d5d4a21e5528559473701d5e375f1` 在 Ubuntu 22.04 与 24.04 的原生部署步骤均通过。完整回归在 Ubuntu 24.04 的 PHP 8.2.36 上通过 351 项 PHPUnit、9,777,633 条断言、102 项 Vitest、31 项 Chromium E2E、15,000 手核心随机回归及 3 个固定场景。机器人实跑 1,000 手、8,742 次决策，注入的 1,000 次非法命令全部拒绝，资金漂移、重复发牌和信息泄露为 0。PHP 语法、TypeScript、生产构建和依赖审计通过。[完整候选工作流](https://github.com/Yansier/MetPoker/actions/runs/50044222857) · [机器人统计](https://github.com/Yansier/MetPoker/actions/runs/50044222857/artifacts/17110383703)

| 实测环境 | 系统 Python | PHP CLI 和 FPM | CLI/FPM SQLite | Nginx |
| --- | --- | --- | --- | --- |
| Ubuntu 22.04.5 x86_64 | 3.10.12 | 8.2.36 | 3.37.2 | 1.18.0 |
| Ubuntu 24.04.5 x86_64 | 3.12.3 | 8.2.36 | 3.45.1 | 1.24.0 |

两套作业用各自系统 Python 进行安装、更新、回退、备份及正式恢复部署操作。Ubuntu 22.04 实际运行 SQLite 3.37.2 完成迁移、资金事务、加密备份、隔离及正式恢复。CLI 和 FPM 实际加载的配置分别为 `/etc/php/8.2/cli/php.ini`、`/etc/php/8.2/fpm/php.ini`，两套作业均记录独立预检结果。[Ubuntu 22.04 原生证据](https://github.com/Yansier/MetPoker/actions/runs/50044222857/artifacts/17113958286) · [Ubuntu 24.04 原生证据](https://github.com/Yansier/MetPoker/actions/runs/50044222857/artifacts/17115297602)

## 双平台负载与网关开销

每档 20 个连接、4 个六人房、30 秒预热，仍采用 500/2,500 次动作及原延迟、队列、投影和资金门槛。负载进程限制在两个逻辑 CPU，使用 HTTPS 到外层 Nginx、Unix HTTP 到网关、FastCGI 到 PHP-FPM，WebSocket 由外层转发到 Workerman。

| 环境 | 测量 | 提交动作 / 客户端确认 | 命令 P95/P99 | 网关峰值 RSS | 网关单核峰值 CPU |
| --- | --- | --- | --- | --- | --- |
| Ubuntu 22.04 | 360 秒 | 872 / 507 | 11/15 ms | 8.79 MiB | 0.50% |
| Ubuntu 22.04 | 1,800 秒 | 2,852 / 1,522 | 11/13 ms | 8.91 MiB | 0.50% |
| Ubuntu 24.04 | 360 秒 | 866 / 485 | 5/8 ms | 10.70 MiB | 0.50% |
| Ubuntu 24.04 | 1,800 秒 | 2,642 / 1,451 | 5/8 ms | 10.55 MiB | 0.50% |

四档事件循环 P99 均为 1 ms，隐私错误、筹码漂移、重复返还、结算差异、未确认动作及结束托管均为 0。网关资源按 2 秒对父子进程组采样，RSS 可能重复计入共享页。数值来自隔离运行器；实际宝塔二进制、生产身份、可用资源和配置加载仍属正式预检范围。

## 候选包与交付

- `metpoker-8c675f04924d5d4a21e5528559473701d5e375f1.tar.gz`，377,052 字节，242 个文件。SHA-256 为 `6db90c6c258c1b97923db9138bec1e4f6cca4475f6ebda01736b3ea972a7f258`。[下载候选包、校验文件和完整清单](https://github.com/Yansier/MetPoker/actions/runs/50044222857/artifacts/17116496988)
- 两个 Ubuntu 原生作业使用同一包。发布后复核包摘要、版本戳、241 项逐文件清单、网关模板和运维手册。清单 SHA-256 为 `c66ff375c0ffcd6bfa388d761d0b914f9a982b812eabb4142d5e233ac33afc40`。[验收制品作业](https://github.com/Yansier/MetPoker/actions/runs/50044222857/job/154298585401)
- `codex/phase-4a-ci` 保留实测源码。`main` 的交付提交只补充验收报告、阶段状态和运维工具版本说明，部署脚本、配置、运行、测试和依赖文件一致。包内《运维》沿用构建版本，更新和回退的工具版本要求以本次更正为准，隔离网关使用 Phase 4B.0.1 或后续经过验收的同拓扑运维工具。[更新与回退说明](../OPERATIONS.md#更新与异常恢复) · [GitHub main](https://github.com/Yansier/MetPoker/commits/main/)

Phase 4B.0.1 已交付，等待 Met 定向复审。隔离验收与生产预检分属不同环境，实际宝塔站点接入、运行身份复核及安装留待另行授权。
