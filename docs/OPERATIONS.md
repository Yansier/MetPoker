# MetPoker 单实例运维

日常命令以 `sudo python3 /opt/metpoker/current/deploy/metpoker` 为前缀。自定义目录时，在子命令前传入 `--base /path/to/metpoker`。工具只管理 `metpoker-authority.service`、`metpoker-fpm.service`、`metpoker-backup.service` 和对应 timer。所有变更由实例锁串行。

| 子命令 | 操作 |
| --- | --- |
| `status` | 核对版本、维护状态、迁移、FPM 实际应答和权威就绪。未就绪时返回失败 |
| `doctor --web` | 检查 CLI、FPM、内存和空间、SQLite、守恒、前端子路由、同源 HTTPS API 与 WSS。TLS 和域名均校验，浏览器入口只连接本机反代 |
| `start`、`stop`、`restart` | 控制本实例。停止前关闭入口并命令权威停止新开手，通过既有合法动作收尾。排空超时保留维护状态，供核对日志 |
| `logs` | 查看本实例 systemd 日志和近期运维结果。运维结果按 256 KiB 保留两代，权威文件日志在 `logs/authority.log`，由 Workerman 按 10 MiB 上限轮转 |
| `backup` | 生成独立的加密备份，恢复到临时副本后校验迁移和账目，发布对应 SHA-256 |
| `backup-policy --at 03:40 --retention 7` | 调整本实例的每日本机备份时间和保留天数 |
| `update <包> --sha256 <值>` | 校验候选包、隔离试迁移、备份、排空、迁移和切换，核对独立 FPM、权威和账目 |
| `rollback <完整GitSHA>` | 校验已安装的旧包及当前库兼容性后回退代码，继续使用当前库 |
| `restore <backups/备份>` | 恢复到本实例的隔离文件，验证迁移与账目 |
| `restore <backups/备份> --activate RESTORE` | 显式确认恢复至当前实例。关闭入口，再次备份现库并保留切换前文件，验证后才重新开放 |

## 安装配置及共享服务器影响

默认代码在 `releases/<SHA>`，`current` 是原子切换的版本链接。`config`、`data`、`logs` 和 `backups` 各自独立。Nginx 文档根必须指向 `frontend/dist`，PHP 只经本站 FastCGI socket 调用后端入口。保持宝塔的证书、ACME 和现有其他站点配置。若站点依赖默认 PHP 配置，先保留本站配置备份，再移除本站的重复 PHP include。针对同一个 Nginx 进程，必须通过 `nginx -t` 后才允许平滑重载。[Nginx WebSocket 说明](https://nginx.org/en/docs/http/websocket.html)

FPM 复用已有匹配主次版本的二进制启动独立 master，使用专用 PHP 池，3 个按需子进程、128 MiB PHP 单请求上限，服务 cgroup 上限 768 MiB。权威服务保留一个 game worker，服务 cgroup 上限 320 MiB。FPM socket 的属主为 Nginx worker UID，模式为 `0600`。两个 TCP 端口只绑定 IPv4 loopback，应用使用专用 nologin 用户。共享宿主上的同 UID 进程可获得同样的 socket 权限，独立服务与 socket 权限仅覆盖本实例的访问边界。跨站点进程隔离还取决于实际运行身份、ACL 和宿主约束。[PHP-FPM 权限说明](https://www.php.net/manual/en/install.fpm.configuration.php) · [Nginx worker 用户](https://nginx.org/en/docs/ngx_core_module.html#user)

安装预检要求至少 768 MiB 可用内存和 1 GiB 实例文件系统剩余空间。备份另按 SQLite 主文件与伴随文件大小检查临时空间。更新时 MetPoker 暂停接入，其他站点不随实例服务重启。安装创建专用应用用户和固定名称的四个 systemd 配置，新配置写入实例目录。`daemon-reload` 重读 systemd 定义，宝塔人工平滑重载共享 Nginx。应用 Nginx 日志按 `metpoker_nginx` 标签进入宿主日志，站点访问日志默认关闭。部署前在宿主预检其现行 journal 磁盘上限。

## Phase 4B 共享服务器预检

安装前由获授权的运维人员核对并记录以下各项。

- 实际 Ubuntu 版本和 64 位架构，宝塔 Nginx、PHP CLI 和 PHP-FPM 的实际版本、二进制路径、模块和配置路径。
- Nginx worker 的实际有效 UID/GID，以及与隔离判断有关的 PHP 项目实际运行身份。以进程身份核对面板配置。
- MetPoker 独立应用 UID/GID、私有目录权限、FPM socket 与父目录的属主、模式和 ACL。确认哪些进程拥有访问权限，包括共用 Nginx UID 的情形。
- 已占用端口、MetPoker 两个 loopback 端口和 FPM socket 路径、实例文件系统的剩余空间、备份余量与宿主当前可用内存。
- `metpoker.xhimier.com` 的 DNS 指向、站点证书域名、有效期和证书链，以及现有站点 TLS/ACME 配置归属。

发现运行身份复用、ACL 或宿主隔离与预期边界不符时，必须停止正式安装，记录实际边界并报 Met 与项目所有者决定处理方案。预检只需核对获授权的运行身份及配置归属。

## 更新与异常恢复

先获取本阶段验收通过的指定版本包和校验值。从 Phase 4A 工具迁移或应用回退后，继续用从已校验的 Phase 4A.1 或更新运维包中取得的工具执行版本切换。候选库试迁移在隔离备份副本上进行。更新在旧服务退出后再次取得一致性备份，才迁移正式文件。服务就绪和账目通过后验证该域名的本机 HTTPS 与 WSS。

普通 `update` 和 `rollback` 要求目标与当前发布渲染后的 Nginx 片段相同，并和磁盘上的 `nginx-site.conf` 一致。遇到模板变更、片段缺失或磁盘内容漂移时，命令在备份、维护、停服和切换前退出失败。校验通过的候选包可能已存入 `releases/`，此时仍以 `current` 为准。普通版本切换保留现有站点片段，且无共享 Nginx 重载步骤。

需要变更片段时，停止普通版本切换，单独安排本站配置维护。由 Met 与项目所有者确认切换和回退顺序。先备份本站配置并在隔离环境验证目标片段，再于获准维护窗口核对宝塔完整配置并执行 `nginx -t`。配置由运维人员通过宝塔平滑加载，随后通过实际 HTTPS/WSS 请求验证变更项已在新请求上生效。成功状态须同时具备该验证和应用账目检查。撤回时恢复本站已验证片段并检查实际加载结果，数据库遵循下述兼容回退边界。[Nginx 配置加载行为](https://nginx.org/en/docs/control.html)

如果更新失败，入口继续处于维护状态。工具仅在旧版能验证当前 schema 时切回旧代码，从同一数据库运行。由维护人员查明失败原因，核对 HTTPS 和账目后恢复入口。旧 schema 与当前库不兼容时保留当前数据库及备份，按已验证的恢复方案处理。正式恢复可能舍弃备份时间后的业务，须以 `--activate RESTORE` 明确确认。

强制退出、掉电或宿主重启后，权威启动先拿实例锁并恢复。未提交结算的手作废并恢复检查点，已提交结算照常保留，返还按原永久业务键进行。状态检查须显示权威就绪且账目正常。`systemctl` 自动开机启动只针对本实例两个服务及备份 timer。显式维护命令在实例锁内为本次启动清除对应服务的限流计数。systemd 的自动重启继续受服务自身的启动频率限制。

## 备份与密钥

定时备份默认本机时间 03:20，最多随机延迟 15 分钟，保留最近两份且最多 14 份，并清理超过 14 天的常规定时备份。首次安装可用 `--backup-time`、`--retention` 调整。仅校验通过且由工具命名的常规备份参与轮换。隔离恢复文件、正式恢复前保留的 SQLite 文件和旧发布目录应在确认无保留需求后由维护人员处理。磁盘压力下先核对本实例空间。

SQLite 在线备份由业务 CLI 使用 `VACUUM INTO`，纳入已提交 WAL 内容。定期将已验证的加密备份与 SHA-256 存到不同故障域。应用密钥 `data/app.key` 通过单独的受控加密介质保存，并限制访问，恢复时须使用原密钥。不要把生产密钥放入部署包或共享 Web 路径。恢复后重新登录，管理员可用现有 CLI 安全恢复入口。[数据库恢复](DATABASE.md)
