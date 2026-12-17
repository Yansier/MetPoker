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

FPM 复用已有匹配主次版本的二进制启动独立 master，使用专用 PHP 池，3 个按需子进程、128 MiB PHP 单请求上限，服务 cgroup 上限 768 MiB。权威服务保留一个 game worker，服务 cgroup 上限 320 MiB。FPM socket 仅允许 Nginx worker 用户连接，两个 TCP 端口只绑定 IPv4 loopback。应用使用专用 nologin 用户。共用 Nginx worker UID 的代码需要由宿主使用自身进程隔离能力约束。[PHP-FPM 配置](https://www.php.net/manual/en/install.fpm.configuration.php)

安装预检要求至少 768 MiB 可用内存和 1 GiB 实例文件系统剩余空间。备份另按 SQLite 主文件与伴随文件大小检查临时空间。更新时 MetPoker 暂停接入，其他站点不随实例服务重启。安装创建专用应用用户和固定名称的四个 systemd 配置，新配置写入实例目录。`daemon-reload` 重读 systemd 定义，宝塔人工平滑重载共享 Nginx。应用 Nginx 日志按 `metpoker_nginx` 标签进入宿主日志，站点访问日志默认关闭。部署前在宿主预检其现行 journal 磁盘上限。

## 更新与异常恢复

先获取本阶段验收通过的指定版本包和校验值。候选库试迁移在隔离备份副本上进行。更新在旧服务退出后再次取得一致性备份，才迁移正式文件。服务就绪和账目通过后验证该域名的本机 HTTPS 与 WSS。Nginx 片段发生变化时在宝塔验证并平滑重载，保持本站以外配置原样。

如果更新失败，入口继续处于维护状态。工具仅在旧版能验证当前 schema 时切回旧代码，从同一数据库运行。由维护人员查明失败原因，核对 HTTPS 和账目后恢复入口。旧 schema 与当前库不兼容时保留当前数据库及备份，按已验证的恢复方案处理。正式恢复可能舍弃备份时间后的业务，须以 `--activate RESTORE` 明确确认。

强制退出、掉电或宿主重启后，权威启动先拿实例锁并恢复。未提交结算的手作废并恢复检查点，已提交结算照常保留，返还按原永久业务键进行。状态检查须显示权威就绪且账目正常。`systemctl` 自动开机启动只针对本实例两个服务及备份 timer。显式维护命令在实例锁内为本次启动清除对应服务的限流计数。systemd 的自动重启继续受服务自身的启动频率限制。

## 备份与密钥

定时备份默认本机时间 03:20，最多随机延迟 15 分钟，保留最近两份且最多 14 份，并清理超过 14 天的常规定时备份。首次安装可用 `--backup-time`、`--retention` 调整。仅校验通过且由工具命名的常规备份参与轮换。隔离恢复文件、正式恢复前保留的 SQLite 文件和旧发布目录应在确认无保留需求后由维护人员处理。磁盘压力下先核对本实例空间。

SQLite 在线备份由业务 CLI 使用 `VACUUM INTO`，纳入已提交 WAL 内容。定期将已验证的加密备份与 SHA-256 存到不同故障域。应用密钥 `data/app.key` 通过单独的受控加密介质保存，并限制访问，恢复时须使用原密钥。不要把生产密钥放入部署包或共享 Web 路径。恢复后重新登录，管理员可用现有 CLI 安全恢复入口。[数据库恢复](DATABASE.md)
