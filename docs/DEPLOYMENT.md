# 开发与部署规划

本文记录开发配置及生产部署边界。Phase 4A 的宝塔安装、版本包及运维步骤见 [宝塔快速安装](DEPLOYMENT_QUICKSTART.md) 和 [单实例运维](OPERATIONS.md)。

Workerman 运行、桥接、WSS 选项和安全停机命令见 [实时运行说明](REALTIME.md)。开发 HTTP 和 WS 测试只绑定 localhost。Ubuntu 生产拓扑和资源实测状态见 [Phase 4A 报告](reviews/PHASE_4A_REPORT.md)。

## 1. Windows 开发环境

Phase 2A 需要 64 位 PHP 8.2+、Composer 2、PHPUnit 所需扩展，以及 PDO、pdo_sqlite、sqlite3、mbstring、openssl、sodium。SQLite 需支持 `STRICT` 表，版本至少为 3.37。实际运行版本和未覆盖环境见本阶段报告。真实 PHP 8.2 运行验收须在部署前完成。Node/npm 留待前端阶段。

环境检查应先使用 `Get-Command`、`where.exe` 和明确的已安装路径，再运行 `php -v`、`php --ini`、`php -m`、`composer --version`；PATH 未命中不能单独证明未安装。检查不得扫描其他业务项目、修改全局 PATH/PHP 配置或擅自切换 Node 环境。

在 `backend` 目录运行以下检查和测试。

```powershell
composer install
composer validate --strict
composer check-platform-reqs
composer audit
composer test
composer test:phase2a
composer test:http
composer test:recovery
```

Workerman 生产目标为 Linux；Windows 仅作开发/自动化测试。时间统一 UTC 存储，UI 转用户时区。随机/时钟测试通过注入，不改系统时钟。

### 本地 SQLite 和首管理员

以下命令从 `backend` 目录在 PowerShell 7 中执行。选择仅本地当前用户可访问的新运行目录。使用已配置的 PHP/Composer 命令和当前终端环境变量。

```powershell
$metPokerRunDir = (New-Item -ItemType Directory -Path '../var/phase2a-local' -Force).FullName
$env:METPOKER_DB = Join-Path $metPokerRunDir 'phase2a.sqlite'
$env:METPOKER_KEY_FILE = Join-Path $metPokerRunDir 'phase2a.key'
$env:METPOKER_KEY_ID = 'v1'

php bin/metpoker.php key:create
php bin/metpoker.php db:migrate
php bin/metpoker.php db:status
php bin/metpoker.php db:verify
php bin/metpoker.php ledger:verify
```

`key:create` 仅创建新文件。`db:migrate` 会校验既有迁移和数据库状态。现有工作库继续使用原密钥。`db:test-rollback` 自行创建临时数据库完成回滚演练。

Phase 2A 到 Phase 2A.1 为代码升级，SQLite 仍为迁移版本 3。升级前保留已验证备份，切换后执行 `db:verify` 和 `ledger:verify`。同一数据库的资金写入须使用已更新的进程，因为旧版本仍会按买入和追加分别查重。Phase 2A 的加密备份可以直接恢复到隔离新库，并保留精确重放所需的回执和业务键。

首管理员只通过本机 CLI 创建。通过标准输入传入密码，PowerShell 以 UTF-8 向 PHP 传输。以下名称为本地示例，可替换。

```powershell
$previousOutputEncoding = $OutputEncoding
try {
    $OutputEncoding = [System.Text.UTF8Encoding]::new($false)
    Read-Host '本地管理员密码' -MaskInput | php bin/metpoker.php admin:create local_admin '本地管理员'
} finally {
    $OutputEncoding = $previousOutputEncoding
}
```

`admin:recover <username> <reason>` 在本机生成一次性重置凭证并撤销旧授权。凭证只通过安全通道交给目标本人。`bots:init` 从标准输入读取受保护的角色映射文件，支持重复初始化而不重复发放。角色映射保存在 Git 忽略目录。`hand:void <room> <hand>` 用于受控作废与账目核对。

### 本地 HTTP 冒烟

使用独立测试数据库。只将 PHP 内置服务绑定到 loopback。`METPOKER_TEST_LOOPBACK=1` 仅与 `development` 或 `testing` 一起生效，并且内置服务、本地地址和配置 Origin 均须符合 loopback 限制。

```powershell
$env:METPOKER_ENV = 'development'
$env:METPOKER_TEST_LOOPBACK = '1'
$env:METPOKER_ORIGIN = 'http://127.0.0.1:8765'
php -S 127.0.0.1:8765 -t public public/index.php
```

在另一终端向 `http://127.0.0.1:8765/api/v1/auth/csrf` 发起 GET 并保留 Cookie。后续登录、注册、游客创建及重置兑换使用该预认证会话和预认证 CSRF 值，请求必须携带相同 Origin、有效 `X-Request-ID`、`X-CSRF-Token` 和 JSON。登录后改用完整会话绑定的 CSRF。核对 `/api/v1/auth/me` 后停止本次启动的服务。路由和错误码见 [HTTP API 契约](API_CONTRACT.md)。

## 2. Ubuntu 生产拓扑

```text
Internet -> 宝塔 Nginx :443 -> Unix HTTP 网关 -> 专属 Unix FastCGI -> PHP-FPM
                           └-> Workerman WSS service (loopback)
Application user -> SQLite/WAL + logs + encrypted backups
```

外层 Nginx 终止 TLS，代理凭证用于鉴别进入独立网关的转发。外层根据连接写入客户端地址及 HTTPS 状态，网关只允许可信元数据进入 PHP。后端继续通过 `backend/public/index.php` 执行业务授权。Workerman 由 systemd 管理，监听 loopback，起步使用单权威 game worker。服务使用非 root 专用用户，数据库及密钥目录实行最小权限且位于 Web 根目录之外。

正式目标是多项目共享的宝塔服务器。与其他 PHP 共享 UID 的外层 Nginx 可以连接网关的普通 HTTP socket。独立网关的专用 UID 才能直接连接 MetPoker FastCGI，且验证外层转发凭证。宿主实际身份、访问控制及进程隔离须在安装前核对，发现与预期不符时停止并报告。[Phase 4B 预检清单](OPERATIONS.md#phase-4b-共享服务器预检)

## 3. 配置与秘密

Phase 2A 由受控环境注入 `METPOKER_DB`、`METPOKER_KEY_FILE`、`METPOKER_ORIGIN`、`METPOKER_ENV`，可选 `METPOKER_KEY_ID` 默认为 `v1`。密钥文件为 32 字节的十六进制表示，在 POSIX 上必须禁止组与其他用户读取，在 Windows 上须由运行目录 ACL 限制访问。应用从主密钥分别派生认证、请求指纹、私牌和备份密钥。注册、游客与初始筹码的默认值由数据库迁移写入，管理接口只操作此白名单。

生产配置使用 `METPOKER_ENV=production` 和精确的 HTTPS Origin。HTTP 启动校验迁移校验和及密钥，不自动执行迁移。数据库、密钥、日志、备份及恢复目标必须位于 Web 根目录外。访问控制、TLS 和 WSS 的上线验收按对应阶段执行。

## 4. 部署顺序与版本包

在有 Python 3.12+、PHP、Composer 和 Node.js 的构建环境运行 `python3 deploy/build.py --ref <GitSHA> --out <输出目录>`，使用 Git 提交快照和锁文件生成生产 tar.gz、文件清单及外部 SHA-256 文件。隔离 Linux 工作流提供候选包下载。生产共享服务器使用 Python 3.10+ 运行安装工具。

1. 在预发布环境从锁文件构建前后端，运行测试、依赖审计和 secret scan，生成不可变发布包及校验和。
2. 备份并验证数据库；进入维护/禁止开新手，等待进行中手安全结束。
3. 停止应用，执行经审查的迁移；迁移失败按预案恢复备份，不能继续带错版本启动。
4. 原子切换 release 软链接，启动 HTTP，再运行崩溃恢复/守恒检查，最后启动 Workerman 接流量。
5. 执行登录、练习房、普通房只读/小额受控冒烟和 WS 重连检查；观察错误、busy 和守恒指标。
6. 失败则停止新流量，按数据库兼容性选择代码回滚或数据库恢复；所有操作记运维记录。

普通 `update` 和 `rollback` 在备份或停服前核对目标、当前版本及本站磁盘上的 Nginx 片段。出现差异时返回失败，转入独立的本站配置变更流程。[站点配置变更与版本切换](OPERATIONS.md#更新与异常恢复)

## 5. Nginx 与 systemd 要点

Nginx 配置 TLS 1.2+、HSTS（确认全站 HTTPS 后）、CSP、nosniff、frame-ancestors、请求体/速率限制；WS 转发 Upgrade/Connection，设置合理读超时但依赖应用心跳发现死连接。敏感路径、`.env`、数据库和备份永不可由静态服务器访问。

systemd 设置 `Restart=on-failure`、受限文件系统/能力、明确工作目录和环境文件权限；停止时先下线健康检查、拒绝新手、给予当前命令短暂完成窗口。强杀后的恢复遵循 `DATABASE.md`，不尝试从不可信内存续局。

## 6. 健康、日志与监控

存活检查只判断进程；就绪检查验证 schema、恢复任务完成、数据库可读写和权威 worker 可用，但不返回秘密。指标/告警：登录失败峰值、WS 连接/重连、房间命令延迟、事件版本错误、SQLite busy、结算/作废/恢复、备份失败、磁盘空间、守恒差异。

结构化日志脱敏并轮转，字段含 request/room/hand/version，不含密码、Cookie/ticket、私牌、牌堆或真实数据库行。服务器时间通过受控 NTP 同步；牌局倒计时仍用单调时钟适配器。

## 7. 备份、恢复与维护

`backup:create <encrypted-file>` 使用 `VACUUM INTO` 获取一致 SQLite 副本，对迁移校验和、完整性、外键和账目完成验证后，用 Sodium XChaCha20-Poly1305 secretstream 加密。不能仅复制主 SQLite 文件而忽略 WAL。备份带格式版本和密钥 ID，备份目录需限制访问。备份用的明文临时文件在操作结束后清理。

`backup:restore <encrypted-file> <new-db>` 只发布通过密钥、结构和账目验证的新文件。源库保持原样。目标文件及 SQLite 伴随文件均须不存在，目标文件系统须支持硬链接以原子发布新文件。恢复会提升账户授权代际并撤销恢复库中的会话、重置、预认证、游客及邀请码。账号、资金、私牌密文和业务幂等屏障保留，恢复读取私牌仍需匹配的密钥。用独立进程将 `METPOKER_DB` 指到恢复库，再执行 `db:verify` 和 `ledger:verify`。

按实际游戏频率制定加密在线备份及 WAL 检查点策略。备份保留多代，并存放在与主机故障域不同的位置。按期在隔离环境进行恢复演练。

升级/关机先禁止新手并等待手末；无法等待时停止后由启动恢复作废 STARTED 手。旧房间在恢复后关闭并幂等返还 escrow。数据库手工编辑禁止作为常规修复手段。

## 8. 上线门槛

只有 Phase 4A 无阻断缺陷、HTTPS/WSS 和权限审计通过、备份恢复成功、异常重启三窗口演练通过、真实多人体验验收及回滚预案确认后，才能进入 Phase 4B。上线不改变“私人、无真实货币”的产品边界。
