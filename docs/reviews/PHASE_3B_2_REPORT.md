# MetPoker Phase 3B.2 密码长度策略调整

开发基准为 `ac47563c2451009ee7b5748dfebc2bb4534f92bf`。开工时本地 `main`、`origin/main` 和直接查询的 GitHub `main` 一致，工作区干净。

## 实现与兼容性

基准上的新增边界测试复现两项差异。6 个 ASCII 字符被后端拒绝，5 个共 20 字节的补充平面字符被后端接受。旧后端用字节数作最低门槛，浏览器表单使用 HTML `minlength`，按 UTF-16 代码单元计数。

`Security::passwordHash()` 对注册、P 改密、U 设密和 CLI 首管理员创建校验至少 6 个 Unicode 码点及最多 72 个 UTF-8 字节，禁止 NUL，无字符组合要求。`passwordMatches()` 继续验证既有密码，包括原先合规且少于 6 个字符的多字节密码。登录及近期重新认证在成功验证后由 `rehashVerifiedPassword()` 按既有算法透明升级。HTTP 使用 `400 INVALID_PASSWORD` 及统一中文提示。注册、凭证兑换后的设密和个人档案共享 `frontend/src/utils/password.ts` 的浏览器校验。

沿用 Argon2id 优先与 bcrypt 回退、登录限速、会话和 CSRF、15 分钟近期认证、一次性重置及邀请注册规则。没有数据库迁移或存量密码批量处理。所有改密、创建及恢复验证使用隔离账号和临时数据库。

## 验收

| 用例 | 覆盖 |
| --- | --- |
| 前后端长度边界 | `PasswordPolicyTest` 和 `password.test.ts` 覆盖 5/6 个码点、72/73 字节、NUL 与无效文本 |
| HTTP 注册及改密 | `HttpApiTest::testPasswordPolicyAppliesToNewPasswordsAndKeepsLoginAndSessionRotation` 检查一致错误、成功注册、登录、改密及旧会话撤销 |
| CLI 与旧密码 | `IdentityServiceTest` 使用真实 `admin:create`、`admin:recover`，检查 5 字拒绝、6 字可设及可重新认证。另用旧版允许的 4 个汉字密码验证登录、重新认证和两条透明哈希升级路径 |
| 真实浏览器 | `poker.spec.ts` 的 Phase 3B.2 用例验证注册、登录、档案改密、旧会话撤销、管理员凭证兑换及近期验证 |

实测环境为 Windows x64、PHP 8.5.13 NTS、SQLite 3.54.1、Node.js 22.23.4 和 Chromium 160.0.8195.19。

- 密码专项 PHPUnit 11 项、59 条断言通过。真实 Chromium 密码专项通过。
- 完整 PHPUnit 串行重跑 350 项、9,777,602 条断言全部通过，包含 15,000 手核心随机回归，36,311 次注入非法行动全部拒绝。
- Vitest 102 项、完整真实 Chromium E2E 31 项通过，TypeScript 检查和生产构建通过。
- 3 个固定牌局通过。机器人模拟完成 1,000 手和 8,871 次决策。
- 174 个 PHP 文件语法检查通过。Composer 严格验证、锁文件及平台要求检查通过。Composer 和 npm 审计均未发现漏洞公告。
- Git 差异与暂存差异检查通过。交付文件清单未包含试玩数据、凭证、密钥、日志或依赖锁文件变更。

首次并行验收时，PHPUnit 的三个实时会话用例在创建测试库并运行 SQLite 迁移时报告 `DATABASE_BUSY`，发生在执行用例和密码流程之前。隔离重跑该测试类 10 项、205 条断言全部通过。

本轮保留实时基础回归。实时服务、投影与调度未改动，六分钟负载记录沿用前一阶段。项目最低目标仍为 PHP 8.2。真实 PHP 8.2 和 Ubuntu/PHP-FPM 留待后续验收。

## 试玩与 Git

[本地试玩](http://127.0.0.1:5181) 在原服务实例上由 Chromium 只读检查。核对前后的账号和密码哈希、玩家、钱包、托管、账本、设置、密钥及受保护凭证指纹一致，未使用项目所有者的密码。

交付提交使用 `调整账号密码最低长度至6位并统一校验规则`。最终 SHA、GitHub `main` 的直接查询及工作区核对记录在本轮交付回执中。阶段停在 Phase 3B.2，等待 Met 最终复审。
