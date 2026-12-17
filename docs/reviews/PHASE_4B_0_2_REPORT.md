# MetPoker Phase 4B.0.2 宝塔 Lua 兼容与中断恢复

基准为 `fbdc352c3f03710692ada1a015ba6b5e9d3650a5`。出现问题的生产包源码为 `8c675f04924d5d4a21e5528559473701d5e375f1`，包 SHA-256 为 `6db90c6c258c1b97923db9138bec1e4f6cca4475f6ebda01736b3ea972a7f258`。

## 所有者提供的故障证据

实际宝塔 Nginx 1.30.4 自带 ngx_lua，原宝塔配置给 `resty.core` 和 `resty.lrucache` 配置了 `/www/server/nginx/lib/lua`。旧独立网关完全使用自己的最小配置，真实启动找不到 `resty.core`，并报告其默认前缀下的日志目录缺失。原安装工具先完成迁移、管理员创建和机器人初始化，再写维护标记并启动 FPM。网关先于权威进程启动。启动失败后旧工具停止并禁用相关实例服务，保留原发布、业务数据和维护标记，安装完成标记尚未写入。

## 修复

- 可显式指定现有 Lua 目录，实启时由独立网关读取。配置仅生成 Lua 搜索路径。目录、祖先和库文件须由 root 拥有，拒绝可写路径、符号链接和不规则文件，并实测网关身份的读取权限。无 Lua 配置时 Ubuntu 原生 Nginx 沿用普通模板。
- 独立运行目录建立私有日志子目录。支持 `-e stderr` 的二进制将早期日志交给 journal。首装在建立数据库和管理员之前实际启动 Unix HTTP 网关，向独立进程发送探针。配置报错或初始化失败可查阅独立 systemd unit 日志。[Nginx 启动参数](https://nginx.org/en/docs/switches.html)
- `resume-install` 在原操作锁中验证旧候选身份和文件清单、失败记录、维护状态、未完成标记、服务归属、空白业务边界及现有账目。校验目标包与 schema 后保留原发布，只持久补充 Lua 路径及恢复收据。恢复沿用数据库、管理员、密钥、代理凭证和角色映射。恢复收据记录唯一目标和参数，处于维护状态的已授权尝试可清理自己遗留的服务后重试。
- 外层 Nginx 片段仍按既有保护核对。安装完成后，使用普通维护命令。已经启用 Lua 配置的实例在停服前拒绝切换到缺少 Lua 持久化能力的旧候选。

## 验收

同一 Git 候选进入普通 Ubuntu 22.04 和 24.04 原生流程，并在 Ubuntu 22.04 增加真实 Lua Nginx 的专项作业。该作业使用源自原候选 Git 提交的部署包，验证真实启动失败、保留数据、再次中断和受控重试。入口为 `deploy/tests/native-smoke.sh`，旧版本中断及恢复专项在 `deploy/tests/lua-resume.sh`。

Lua 专项实际使用 Ubuntu 22.04、Python 3.10.12、PHP 8.2.36 CLI/FPM、SQLite 3.37.2 和 OpenResty 1.31.9.1。隔离环境重新构建的旧候选包 SHA-256 为 `59ce1bea2e22dcaa2a6cff07027ad40712ce9bed50d4bf1feb88479dddc74d8a`。它使用同一旧源码和部署工具，独立构建的字节摘要与当时发布包不同。[Lua 原生作业](https://github.com/Yansier/MetPoker/actions/runs/50057116118/job/154318386515)

旧工具真实启动时因 `resty.core` 缺失退出，留下未完成实例。新工具拒绝缺失、可写和符号链接形式的 Lua 目录。恢复写入收据后，在 systemd 实际启动网关期间用 SIGKILL 中断恢复进程，再以同一包和参数重试成功。比较了 SQLite 文件 inode、账户及密码哈希、机器人配置、钱包和流水，以及密钥、代理凭证、角色映射的文件摘要。管理员使用原用户名和密码登录成功。已完成实例再次调用恢复入口被拒绝，启用 Lua 的实例也拒绝回退到缺少 Lua 配置能力的旧候选。[恢复、TLS 及资金核对日志](https://github.com/Yansier/MetPoker/actions/runs/50057116118/artifacts/17118986526)

同一 Lua 作业继续通过 Unix socket 权限、跨进程接入、HTTPS/WSS、Cookie、Origin、CSRF、IP 限流、管理员及游客验证，随后完成正常更新、回退、网关和权威故障恢复、加密备份及正式恢复。OpenResty 1.31.9.1 是隔离测试版本，宝塔 Nginx 1.30.4 的实际恢复结果须由所有者在获准后核对。

PHP 8.2.36 全量回归通过 351 项 PHPUnit、9,777,633 条断言、15,000 手核心模拟和 3 个固定场景。机器人完成 1,000 手、8,742 次决策，原始非法决策、正常 fallback、信息越界、筹码漂移、重复牌、重复派奖和无法终止均为 0。前端通过 102 项 Vitest、31 项 Chromium E2E、类型检查和生产构建。Composer 严格校验、锁文件、平台要求、PHP 语法检查、Composer 与 npm 审计通过。[Linux 全量回归](https://github.com/Yansier/MetPoker/actions/runs/50057116118/job/154318091618)

Ubuntu 22.04.5 实际使用 Python 3.10.12、SQLite 3.37.2 和 Nginx 1.18.0。Ubuntu 24.04.5 实际使用 Python 3.12.3、SQLite 3.45.1 和 Nginx 1.24.0。两套 CLI 与 FPM 分别加载各自配置，均实跑 PHP 8.2.36。普通 Nginx 的首装、重复安装、隔离接入、HTTPS/WSS、更新回退、故障恢复和备份恢复全部通过。[Ubuntu 22.04 原生证据](https://github.com/Yansier/MetPoker/actions/runs/50057116118/artifacts/17120174164) · [Ubuntu 24.04 原生证据](https://github.com/Yansier/MetPoker/actions/runs/50057116118/artifacts/17121018276)

两种 Ubuntu 均通过 360 秒和 1,800 秒生产拓扑负载。每档限制为两个逻辑 CPU、20 个连接、4 个六人房及 30 秒预热，保留原有至少 500 / 2,500 次提交动作的门槛及延迟、队列、投影和资金检查。

| 普通 Nginx 环境 | 测量 | 提交动作 / 客户端确认 | 命令 P95 / P99 | 网关峰值 RSS | 网关单核峰值 CPU |
| --- | --- | --- | --- | --- | --- |
| Ubuntu 22.04 | 360 秒 | 874 / 497 | 10 / 13 ms | 8.91 MiB | 0.50% |
| Ubuntu 22.04 | 1,800 秒 | 3,150 / 1,591 | 11 / 13 ms | 8.91 MiB | 0.50% |
| Ubuntu 24.04 | 360 秒 | 850 / 476 | 6 / 15 ms | 10.43 MiB | 0.50% |
| Ubuntu 24.04 | 1,800 秒 | 3,139 / 1,621 | 6 / 8 ms | 10.41 MiB | 0.50% |

四档的事件循环 P99 均为 1 ms。隐私错误、资金漂移、重复返还、结算差异、未确认动作和结束托管均为 0。网关 RSS 按父子进程组每 2 秒采样，可能重复计入共享页。数值来自 GitHub Actions 隔离环境。[完整验收工作流](https://github.com/Yansier/MetPoker/actions/runs/50057116118)

## 候选包

实测源码为 `5c1a6222a93e49cba6eff1897cb96f8eee0a9f4f`。归档 `metpoker-5c1a6222a93e49cba6eff1897cb96f8eee0a9f4f.tar.gz` 为 381,890 字节，含 242 个文件。SHA-256 为 `ce4f35e828db9102d44335f3574b9e3e3f6fc395372b1b2f744a1a309d301ac9`。归档含前端产物及两项 PHP 生产依赖。逐文件清单记录其余 241 个文件的摘要，清单本身的 SHA-256 为 `50e891268fa70c2f7271ce5566ce8e75cd192d791bf1bb5f04969793bb9a5f1b`。验收验证了错误包摘要和被修改的文件均会被拒绝。[归档构建和完整性作业](https://github.com/Yansier/MetPoker/actions/runs/50057116118/job/154318091984)

通过完整工作流后发布的 ZIP 内含归档、归档校验文件和逐文件清单 `manifest.json`。三项文件与实际受测的暂存制品逐字节一致。包内 `version.json` 指向实测源码，包内清单与外置清单一致。[下载已验收候选及清单](https://github.com/Yansier/MetPoker/actions/runs/50057116118/artifacts/17121942360) · [发布校验作业](https://github.com/Yansier/MetPoker/actions/runs/50057116118/job/154344146595)

`codex/phase-4a-ci` 保留实测提交。`main` 在实测源码之后只补充本报告及阶段状态，部署工具、配置、应用、依赖及验收工作流均与实测提交一致。[GitHub main](https://github.com/Yansier/MetPoker/commits/main/)

## 本次实际服务器的恢复命令

Met 复审及项目所有者授权后，把候选 ZIP 内的 `.tar.gz` 上传到 `/root/metpoker-install`，由项目所有者在已创建宝塔站点的服务器执行。命令先使用本报告的摘要验证，再从该归档执行恢复。

```bash
cd /root/metpoker-install &&
archive=metpoker-5c1a6222a93e49cba6eff1897cb96f8eee0a9f4f.tar.gz &&
digest=ce4f35e828db9102d44335f3574b9e3e3f6fc395372b1b2f744a1a309d301ac9 &&
printf '%s  %s\n' "$digest" "$archive" | sha256sum -c - &&
tar -xzf "$archive" &&
sudo python3 "${archive%.tar.gz}/deploy/metpoker" --base /opt/metpoker resume-install \
  "$archive" --sha256 "$digest" --domain metpoker.xhimier.com \
  --php /www/server/php/82/bin/php --fpm /www/server/php/82/sbin/php-fpm \
  --nginx /www/server/nginx/sbin/nginx --nginx-user www \
  --gateway-lua-dir /www/server/nginx/lib/lua
```

恢复沿用原管理员和原密码，保留已有数据库、密钥和宝塔站点。恢复成功后，按快速手册核对本站 HTTPS 配置接入及 `doctor --web` 结果。恢复途中再次中断时，按运维手册使用同一包和同一参数继续。[快速安装](../DEPLOYMENT_QUICKSTART.md) · [恢复边界和中断处理](../OPERATIONS.md#恢复本次中断的首次安装)

Phase 4B.0.2 已通过隔离验收，等待 Met 远程复审。未在正式服务器执行恢复。
