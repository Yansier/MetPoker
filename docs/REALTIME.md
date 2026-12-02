# 实时房间服务运行说明

## 本机运行

从 `backend` 使用锁文件安装依赖。先为独立测试库设置 `METPOKER_DB` 和 `METPOKER_KEY_FILE`，使用受控 CLI 初始化，文件目录位于 Web 根目录之外。已有库按运维流程保留备份并运行迁移。[CLI 与本地 SQLite](DEPLOYMENT.md)

```powershell
composer install
php bin/metpoker.php db:migrate
$env:METPOKER_ENV = 'development'
$env:METPOKER_TEST_LOOPBACK = '1'
$env:METPOKER_ORIGIN = 'http://127.0.0.1:8080'
$env:METPOKER_WS_PORT = '8790'
$env:METPOKER_IPC_PORT = '8791'
php bin/realtime.php start
```

另开终端继承相同运行参数并启动 `php -S 127.0.0.1:8080 -t public public/index.php`。使用 `php bin/realtime.php status` 查看就绪和权威 PID。WS 连接使用 `ws://127.0.0.1:8790/ws`，在第一条消息以 `session.authenticate` 兑换 HTTP 签发的票据。以 `php bin/realtime.php drain` 请求安全停止。维护期间拒绝新手，进行中手可按合法 check/fold 收尾。生产运维不得通过热重载切换活跃 worker。进程强制退出后的下一次启动先执行恢复。

## 进程与桥接

Workerman 顶层只有一个 `count=1` 的权威 Worker。其回调取得 SQLite 文件对应的 `flock`，校验迁移并完成恢复，随后在同一个 PID 内建立 WS 与 127.0.0.1 文本帧桥接监听。第二权威不能接管同一个文件。`db:migrate` 和 `hand:void` 也须持有此锁。

HTTP 进程校验 Origin、当前 Cookie 主体、CSRF、请求 ID 和字段，随后在 SQLite 写事务外等待桥接。桥接使用主密钥独立派生的 XChaCha20-Poly1305 认证加密密钥，方向、请求关联号和短期限参与验证。每连接一条请求。worker 再查原会话和业务权限。进程不可用或恢复中返回 `SERVICE_RECOVERING`，HTTP 不直接修改活跃桌。[API 契约](API_CONTRACT.md)

## 命令、版本与投影

同房间命令和计时任务在一条事件循环中同步串行。如果事务忙，写入整体回滚，由后续循环重新尝试可保留的计划。实时连接的单次 SQLite busy 等待为 5 毫秒，应用不在事件循环中休眠重试。HTTP 身份用例和离线 CLI 保留原 SQLite 等待策略。

开手和行动对独立牌局候选执行。终局准备好双向流水、结算与加密负载后才进入短事务，成功后安装权威状态和发送事件。待提交的终局保留原结果与请求，从同一候选重试。回执与状态共用 `rooms.version`。下注行动以 `hand_id`、`turn_id` 和服务端当前玩家为准，旁观加入的版本变化不使有效行动过期。

HTTP 查询返回无私牌的权威概要。在座 WS 只得到本人的底牌，合法动作只在当前行动者视图提供。旁观和管理员旁观收到相同公开信息。每房最多缓存 64 个公开版本，同一旁观连接只有可核对的连续缺口才补发。座位或权限变化以及无法证明连续的情况重新发身份快照。排队申请结果只对发起主体可见。进入进行中手的 `seats` 不使用数据库开手托管冒充实时栈，实际栈以 `hand.players` 为准。

WS 限制 16 KiB 应用帧、JSON 深度 12、每秒 40 条消息、5 秒认证时限、每连接 128 KiB 发送缓冲及最多 128 个客户端。服务器每 20 秒要求心跳，10 秒无响应关闭。每次命令、同步和投影刷新原会话，另有 1 秒周期撤权检查。已认证连接的身份不能由消息指定。

## 手末与恢复

先提交正式结算，再按顺序处理离桌和关房、配置变更、排队申请与再买入。练习栈全程使用独立表。首次入座的真人明确准备，机器人自动准备。断线不同于离桌，保留期按独立时钟计时。单真人断线暂停和主动暂停分别记录，前者可在重连时解除。两名以上在座真人时，断线与弃牌均不产生单真人暂停权。

启动在加锁后扫描旧房间。没有提交检查点的手没有正式记录。已提交 STARTED 的手按原检查点作废，已提交 SETTLED 的手保留原账目及历史。返还使用永久键，可从部分完成处继续。异常房间隔离，练习房只清理临时资源。不同阶段的故障测试用单独的测试入口注入观测点，运行入口没有故障控制接口。

定期清理只涉及关闭满 24 小时且房间回执已过期的练习房，在线终态查看者不受影响。先清理房间引用、座位和临时资源，随后删除失效且无引用的游客会话。一次扫描限制为 4 个练习房和 16 个无引用游客会话，写争用时留给后续扫描。

## HTTPS 和验证

生产配置必须用 HTTPS Origin。原生 WSS 可配置 `METPOKER_WS_CERT` 和 `METPOKER_WS_PRIVATE_KEY`。以 Nginx 终止 TLS 时仅允许可信 loopback 反代，并显式启用 `METPOKER_WS_TLS_TERMINATED=1`。应用不从客户端提供的转发头取得 HTTPS 授权。真实 WSS 测试创建独立临时 CA，客户端开启证书和主机名校验。[部署规划](DEPLOYMENT.md)

```text
composer test
composer test:realtime
composer test:realtime-faults
composer realtime:example
composer realtime:load
```

测试需要启动子进程和监听本机 loopback，使用隔离数据库和临时密钥。负载档位及实测证据见阶段报告。[Phase 2B 实现与验收](reviews/PHASE_2B_REPORT.md)
