# MetPoker 单实例运维

日常命令以 `sudo python3 /opt/metpoker/current/deploy/metpoker` 为前缀。自定义目录时，在子命令前传入 `--base /path/to/metpoker`。工具管理本实例的 `metpoker-authority.service`、`metpoker-gateway.service`、`metpoker-fpm.service`、`metpoker-backup.service` 和对应 timer。所有变更由实例锁串行。Python 3.10+ 可运行生产工具，Python 3.12+ 用于构建。

| 子命令 | 操作 |
| --- | --- |
| `status` | 核对版本、维护状态、迁移、通过网关的实际 FPM 应答和权威就绪。未就绪时返回失败 |
| `doctor --web` | 独立核对 CLI 和 FPM 版本、实际配置、扩展及 SQLite，再检查内存和空间、账目、网关、前端子路由、同源 HTTPS API 与 WSS。TLS 校验域名及证书 |
| `start`、`stop`、`restart` | 控制本实例。停止前关闭入口并命令权威停止新开手，通过既有合法动作收尾。排空超时保留维护状态，供核对日志 |
| `logs` | 查看本实例 systemd 日志和近期运维结果。运维结果按 256 KiB 保留两代，权威文件日志在 `logs/authority.log`，由 Workerman 按 10 MiB 上限轮转 |
| `backup` | 生成独立的加密备份，恢复到临时副本后校验迁移和账目，发布对应 SHA-256 |
| `backup-policy --at 03:40 --retention 7` | 调整本实例的每日本机备份时间和保留天数 |
| `update <包> --sha256 <值>` | 校验候选包、隔离试迁移、备份、排空、迁移和切换，核对独立 FPM、权威和账目 |
| `rollback <完整GitSHA>` | 校验已安装的旧包及当前库兼容性后回退代码，继续使用当前库 |
| `restore <backups/备份>` | 恢复到本实例的隔离文件，验证迁移与账目 |
| `restore <backups/备份> --activate RESTORE` | 显式确认恢复至当前实例。关闭入口，再次备份现库并保留切换前文件，验证后才重新开放 |

## 安装配置及共享服务器影响

默认代码在 `releases/<SHA>`，`current` 是原子切换的版本链接。`config`、`data`、`logs` 和 `backups` 各自独立。外层 Nginx 文档根为 `frontend/dist`，负责 TLS、静态前端和 WSS，并将 `/api/v1/` 转发到 `/run/metpoker-gateway/http.sock`。独立网关复用现有 Nginx 二进制，经 `/run/metpoker-fpm/http.sock` 进入固定 PHP 后端入口。保持宝塔的证书、ACME 和其他站点配置。移除本站重复的 PHP include 前必须备份。共享 Nginx 平滑加载前须通过 `nginx -t`。[Nginx WebSocket 说明](https://nginx.org/en/docs/http/websocket.html)

FPM 复用同主次版本的二进制启动独立 master，使用 3 个按需子进程及 128 MiB 单请求上限，服务 cgroup 上限 768 MiB。权威服务保留一个 game worker，cgroup 上限 320 MiB。HTTP 网关以独立 nologin 身份运行一个 worker，cgroup 上限 48 MiB。两个原有 TCP 端口继续只监听 IPv4 loopback，API 网关无 TCP 监听。[PHP-FPM 权限说明](https://www.php.net/manual/en/install.fpm.configuration.php) · [Nginx Unix HTTP 代理](https://nginx.org/en/docs/http/ngx_http_proxy_module.html#proxy_pass)

FastCGI 目录为 `root:metpoker-gateway`、模式 `0750`，socket 属主为 `metpoker-gateway`、模式 `0600`。网关以 `metpoker-gateway` 专用 UID 运行，`www` 主组仅用于共享 HTTP socket 目录，私有附加组允许读取网关配置和进入 FastCGI 目录。外层共享 `www` 只有 Unix HTTP 网关的连接权限。网关要求独立转发凭证，外层 Nginx 主进程读取 root 专用 include，网关从自己的受限配置读取同一凭证。禁止将配置转储或凭证写入日志和工单。共享 UID 的其他进程可尝试连接 HTTP 网关，访问 FastCGI 和读取凭证应由实际宿主权限验证。这一方案保护本实例的接入链路，整台共享宿主的隔离仍取决于各运行身份和系统约束。

外层 Nginx 用实际 `$remote_addr` 和 `$scheme` 覆盖内部元数据，网关仅接受通过代理凭证核对的 HTTPS 元数据。PHP 收到的 `REMOTE_ADDR` 用于原限流，其它客户端转发头和代理凭证由网关截断。Cookie、Origin、CSRF、请求 ID 和账号上下文继续经既有 API 验证。本机连接不能授予业务权限。若生产站点另有前置代理，先核对实际 `$remote_addr` 与可信源策略。发现所有请求被合并为代理地址时停止上线，交由 Met 与所有者确认可信代理配置。

安装预检要求至少 768 MiB 可用内存和 1 GiB 实例文件系统剩余空间。备份另按 SQLite 主文件与伴随文件大小检查临时空间。更新时 MetPoker 暂停接入，其他站点不随实例服务重启。安装创建专用应用用户和固定名称的四个 systemd 配置，新配置写入实例目录。`daemon-reload` 重读 systemd 定义，宝塔人工平滑重载共享 Nginx。应用 Nginx 日志按 `metpoker_nginx` 标签进入宿主日志，站点访问日志默认关闭。部署前在宿主预检其现行 journal 磁盘上限。

## Phase 4B 共享服务器预检

安装前由获授权的运维人员核对并记录以下各项。

- 实际 Ubuntu 版本和 64 位架构，宝塔 Nginx、PHP CLI 和 PHP-FPM 的实际版本、二进制路径、模块和配置路径。
- Nginx worker 的实际有效 UID/GID，以及与隔离判断有关的 PHP 项目实际运行身份。以进程身份核对面板配置。
- MetPoker 应用和网关的独立 UID、网关的私有附加组，核对私有目录、HTTP 及 FastCGI socket 的属主、模式和 ACL。以相关 PHP worker 的实际权限验证其仅可访问 HTTP 网关。核对代理配置文件不可读，并确认共享身份无法打开可信 Nginx worker 的进程内存。此检查无需读取任何内存内容。
- 已占用端口、MetPoker 两个 loopback 端口和 FPM socket 路径、实例文件系统的剩余空间、备份余量与宿主当前可用内存。
- `metpoker.xhimier.com` 的 DNS 指向、站点证书域名、有效期和证书链，以及现有站点 TLS/ACME 配置归属。

外层 Nginx 和其它 PHP 使用同一 `www` 身份时，专属网关用于隔离 FastCGI。发现 `www` 可以直接连接 FastCGI、可读取网关凭证，或实际访问边界与预期不符时，必须停止正式安装并报 Met 与项目所有者。预检仅核对获授权的运行身份与配置归属。旧直连拓扑若已运行，需另行安排迁移，本安装包面向全新生产实例。

## 更新与异常恢复

先获取本阶段验收通过的指定版本包和校验值。隔离网关实例的更新和回退均使用已校验的 Phase 4B.0.1 或后续经过验收的同拓扑运维工具。候选库试迁移在隔离备份副本上进行。更新在旧服务退出后再次取得一致性备份，才迁移正式文件。服务就绪和账目通过后验证该域名的本机 HTTPS 与 WSS。

普通 `update` 和 `rollback` 要求目标与当前发布渲染后的外层 Nginx 片段相同，并和磁盘上的 `nginx-site.conf` 一致。凭证 include 缺失或漂移也会在备份、维护、停服和切换前拒绝。校验通过的候选包可能已存入 `releases/`，活动版本仍以 `current` 为准。普通切换重启本实例的独立网关，保留共享站点片段及转发凭证。

需要变更片段时，停止普通版本切换，单独安排本站配置维护。由 Met 与项目所有者确认切换和回退顺序。先备份本站配置并在隔离环境验证目标片段，再于获准维护窗口核对宝塔完整配置并执行 `nginx -t`。配置由运维人员通过宝塔平滑加载，随后通过实际 HTTPS/WSS 请求验证变更项已在新请求上生效。成功状态须同时具备该验证和应用账目检查。撤回时恢复本站已验证片段并检查实际加载结果，数据库遵循下述兼容回退边界。[Nginx 配置加载行为](https://nginx.org/en/docs/control.html)

如果更新失败，入口继续处于维护状态。工具仅在旧版能验证当前 schema 时切回旧代码，从同一数据库运行。由维护人员查明失败原因，核对 HTTPS 和账目后恢复入口。旧 schema 与当前库不兼容时保留当前数据库及备份，按已验证的恢复方案处理。正式恢复可能舍弃备份时间后的业务，须以 `--activate RESTORE` 明确确认。

强制退出、掉电或宿主重启后，权威启动先拿实例锁并恢复。未提交结算的手作废并恢复检查点，已提交结算照常保留，返还按原永久业务键进行。状态检查须显示网关、FPM、权威和账目正常。开机启动覆盖本实例三个运行服务及备份 timer。显式维护命令在实例锁内为本次启动清除对应服务的限流计数，自动重启继续受各服务的启动频率限制。

## 恢复本次中断的首次安装

以下流程仅适用于本次 Phase 4B.0.1 首装已经初始化、在独立网关启动失败后保留维护标记的实例。先按报告校验并解压新候选包，再从新解压目录执行。域名和各二进制路径用于核对原持久设置，Lua 库目录作为此次新增设置保存。

```bash
sudo python3 deploy/metpoker --base /opt/metpoker resume-install \
  ../metpoker-<实测源码SHA>.tar.gz --sha256 <本包SHA256> \
  --domain metpoker.xhimier.com --php /www/server/php/82/bin/php \
  --fpm /www/server/php/82/sbin/php-fpm --nginx /www/server/nginx/sbin/nginx \
  --nginx-user www --gateway-lua-dir /www/server/nginx/lib/lua
```

恢复沿用现有数据库、应用密钥、代理凭证、管理员和机器人映射。工具确认原实例未完成、服务归属和停机状态、原版本来源、候选包及磁盘片段，然后验证现有 schema 和账目。成功后按既有流程接入本站配置或复核已接入的 HTTPS/WSS，继续使用原管理员密码。

恢复命令中断且安装完成标记尚未写入时，使用同一个包和同一 Lua 目录重试。恢复记录存在时，工具先安全停止此次恢复遗留的 MetPoker 服务。若完成标记已写入但入口仍在维护，运行普通 `status` 并用当前版本的 `start` 重新检查和开放。安装完成的实例使用正常更新或回退流程。

排查网关启动可用 `sudo journalctl -u metpoker-gateway.service -n 80 --no-pager`。网关路径由 root 管理，库目录、祖先和文件须拒绝非 root 写入，服务身份需要读取匹配的 `resty.core` 及相关库。具备 `-e stderr` 的 Nginx 将启动日志交给 journal，旧版兼容路径也会准备独立的运行日志目录。[Nginx 启动参数](https://nginx.org/en/docs/switches.html) · [Lua 库配置](https://github.com/openresty/lua-resty-core)

## 备份与密钥

定时备份默认本机时间 03:20，最多随机延迟 15 分钟，保留最近两份且最多 14 份，并清理超过 14 天的常规定时备份。首次安装可用 `--backup-time`、`--retention` 调整。仅校验通过且由工具命名的常规备份参与轮换。隔离恢复文件、正式恢复前保留的 SQLite 文件和旧发布目录应在确认无保留需求后由维护人员处理。磁盘压力下先核对本实例空间。

SQLite 在线备份由业务 CLI 使用 `VACUUM INTO`，纳入已提交 WAL 内容。定期将已验证的加密备份与 SHA-256 存到不同故障域。应用密钥 `data/app.key` 通过单独的受控加密介质保存，并限制访问，恢复时须使用原密钥。不要把生产密钥放入部署包或共享 Web 路径。恢复后重新登录，管理员可用现有 CLI 安全恢复入口。[数据库恢复](DATABASE.md)
