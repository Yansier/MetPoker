# MetPoker 前端与本地联调

`frontend` 使用 Vue 3、Vite、TypeScript、Pinia 和 Vue Router。HTTP 封装在 `src/api`，用户身份在 `src/stores`，实时连接和状态投影在 `src/realtime`。表单、牌桌及行动按钮在 `src/views` 和 `src/components`。[界面规范](UI_DESIGN.md)

## 本地开发

用满足 `frontend/package.json` 的 Node 和 npm 安装锁定依赖。PHP 和 Composer 使用后端现有配置。从仓库根目录运行以下命令。

```powershell
Set-Location backend
composer install
Set-Location ../frontend
npm ci
npx playwright install chromium
Set-Location ..
./scripts/dev-start.ps1
```

当前 PowerShell 的 Node 或 PHP 未在 PATH 时，用 `-NodeExe` 和 `-PhpExe` 指定已安装的可执行文件。默认回环端口依次为前端 5173、HTTP 8080、WS 8790 和本机 IPC 8791。端口冲突时，可用 `-FrontendPort`、`-HttpPort`、`-WebSocketPort`、`-BridgePort` 选择空闲端口。启动器把实际浏览器 Origin 传给后端，Vite 同源代理转发 `/api` 和 `/ws`。

首次运行会在受 Git 忽略的 `var/frontend-preview` 创建独立开发库、生成密钥、运行迁移，并用既有 CLI 初始化管理员和 12 个机器人。机器人映射只保存在该目录，每组性格两个。管理员使用生成的随机密码，保存为由当前 Windows 用户保护的 DPAPI 文件。需登录普通房时，在本机执行 `./scripts/dev-start.ps1 -ShowAdmin` 读取首管理员凭证。游客可直接从登录页进入练习房。

邀请其他真人玩普通房时，运行 `./scripts/dev-start.ps1 -CreateInvite`，把一次性邀请码交给受邀者。该命令通过现有已鉴权的本机邀请接口生成邀请码。受邀者使用登录页的注册表单创建账号，再通过房间码或邀请链接加入。

用 `./scripts/dev-stop.ps1` 发送关闭请求。启动器仅处理自己持有的子进程，先向权威进程发送 drain。重复启动保留预览数据库，已用房间的恢复和返还适用原有权威规则。[实时运行说明](REALTIME.md)

## 浏览器契约

| 流程 | 实际入口与字段 |
| --- | --- |
| P/U 身份 | `GET /auth/me` 返回 `must_change_password`。P 再从 `GET /players/me` 读取昵称和钱包，U 使用 `POST /auth/change-password`。登录、注册和一次性兑换使用预认证 CSRF Cookie。 |
| 游客 | `POST /guest-sessions`、`GET /guest-sessions/me`、`DELETE /guest-sessions/me`。游客资料只含临时 Player ID、昵称和有效期。 |
| 房间 | `POST /rooms` 创建后返回 `room_id`。房间查询和加入接受房间码，页面根据返回的 ID 签发 WS 票据。 |
| 房主机器人 | `GET /rooms/{id}/bots` 返回公开名录。一次性填充逐席调用现有添加命令。可随机或优先单档，短缺时从其他难度补齐。创建时选择的填充计划在创建者确认买入后执行。 |
| 牌桌 | 进行中实时栈由 `hand.players` 提供。手间按权威 `seats` 显示当前筹码，结算区保留终局筹码。跟注显示 `actual_call_amount`，普通下注/加注目标至多 `maximum_target - 1`。独立全押按钮发送 `all_in`。 |
| 命令结果 | HTTP 或 WS 按原请求 ID 重试。追加表单绑定房间、身份和 `seat_generation`。牌桌申请可通过私有 `queued_results` 或申请人 GET 回执查询终态。 |

完整快照替换先前视图。仅旁观身份稳定且版本连续时使用 `room.events` 补发。版本不连续时主动请求快照。页面切换及会话失效时关闭旧连接并撤销私有牌面操作权限。新连接使用新票据。会话存储仅保存可安全重放的资金或动作请求数据，分享 URL 仅包含房间码。

关闭旁观的房间允许受邀者先以成员身份加入，再直接提交受控座位申请。前端在当前标签页保存本人请求 ID，刷新后恢复结果查询。只有入座授权生效后才读取牌桌或签发票据。

桌边显示提交后的行动标签，右栏折叠区含本手公开记录和最近 20 手结算，窄屏排列在行动区下方。新结算即时显示本人净额和底池奖励。连接未同步、版本不连续及手牌切换时清除上一个动态提示。恢复快照更新静态记录，动态提示、声音和结果通知从之后的新事件开始。空间不足时使用中央提示，移动端在牌桌上方预留居中提示区。音效可静音并调节音量，默认 35%，在用户交互后解锁，后台标签页静默。[素材来源](ASSET_LICENSES.md)

在房间信息栏的「手牌结算展示方式」选择「详细结算弹窗」或「简洁结算面板」。默认详细，仅在本人参与的有效新结算自动打开。两种模式都可从「游戏记录」手动查看最近 20 手。按 Esc、关闭或返回牌桌均可退出详情。查看期间牌局继续，轮到本人时弹窗底部显示现有真实时限。弹窗从当前授权的近期记录识别更新的结果，可主动切换。正在查看的手牌移出缓存时清除详情、显示到期提示，并可选择查看最近结算。

浏览器只持久化结算模式。详情按需读取并在内存中保存，断线先清理详情，再按当前授权读取仍在近期记录中的原手。切换身份或房间、关闭弹窗、选择别的手牌或原手移出缓存都会使先前请求失效。[Phase 3A.2.1 报告](reviews/PHASE_3A_2_1_REPORT.md)

## 管理后台和个人档案

注册账号通过顶栏「我的档案」进入 `/profile`。概览展示永久钱包、正式托管、总资产及正式统计。「正式对局历史」读取本人已提交历史，可离开房间后查看公牌、已公开赢家底牌、本人底牌及分池账目。「筹码流水」和「账号与会话」提供分页、昵称、改密和撤销本人会话。

服务端确认的管理员可通过顶栏进入 `/admin`。工作台含概览、玩家、邀请、机器人、筹码、房间、正式战绩、系统设置和审计。近期验证过期后在当前页面重输密码，浏览器接收新的会话和 CSRF Cookie。账号列表标记当前账号，管理员从「我的档案 → 账号与会话」修改本人密码，忘记密码时使用既有管理员恢复流程。为其他账号签发的重置凭证只在当前页面内存中短暂显示，可复制并关闭。

钱包调整在首次发送前，将请求编号、目标、金额与原因保存在当前标签页的会话存储，以管理员 Account ID 隔离。原管理员重新通过服务端授权后可手动核对原请求。服务端已处理时返回原回执，未处理时可以原参数执行。接收回执或明确拒绝后释放记录。更换身份或授权失效时界面隐藏相应记录，后续同一管理员重新授权才可恢复。浏览器储存被清理或换用其他浏览器时，可利用已知编号在账本及审计中核对。

系统默认关闭无邀请码公开注册。注册表单支持留空并省略邀请码字段。关闭公开注册时，持有效邀请码仍可注册。

注册、档案改密及兑换重置凭证后的设密使用同一前端校验。新密码至少 6 个 Unicode 码点，最多 72 个 UTF-8 字节，禁止 NUL。浏览器与服务端显示相同的中文规则提示。登录、当前密码及管理员近期验证沿用既有凭证。[Phase 3B.2 报告](reviews/PHASE_3B_2_REPORT.md)

本地试玩继续使用管理员当前密码。`./scripts/dev-start.ps1 -ShowAdmin` 读取初始化时保存的凭证，用户自行修改后的密码由用户持有。[Phase 3B.1 报告](reviews/PHASE_3B_1_REPORT.md)

## 验证

从 `frontend` 运行 `npm run typecheck`、`npm test`、`npm run e2e`、`npm run build` 和 `npm audit`。Playwright 启动独立的 SQLite、PHP HTTP、Workerman 和 Vite。未启用 PHP PATH 时给测试进程设置 `METPOKER_PHP`，指向实际 PHP 可执行文件。测试库与预览库独立。完整实测见 [Phase 3A 报告](reviews/PHASE_3A_REPORT.md)。
