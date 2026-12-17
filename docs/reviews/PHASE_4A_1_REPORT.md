# MetPoker Phase 4A.1 运维修正

开发基准为 `91af54d72543346b3bff93b7c5142a9da8e476f7`，Phase 4A 已验收运行源码为 `4036c4522cb9d3c5ccfcc987d6131440a6db3641`。本轮范围为部署工具、原生部署专项和部署文档。

## P2-01 复现与修正

在隔离 Ubuntu 上以原工具更新测试候选。候选的 Nginx 片段新增 `GET /phase-4a-1-probe` 并要求返回 204。工具覆盖了磁盘片段，HTTPS、API 和 WSS 通用探针仍通过，`update` 返回成功。实际在线路由继续返回旧配置的 200。测试据此失败，正式候选作业未运行。[修正前回归证据](https://github.com/Yansier/MetPoker/actions/runs/50023086911/job/154201274001)

`deploy/metpoker` 现在用同一渲染方式核对目标、当前发布和磁盘中的站点片段。普通 `update` 与 `rollback` 发现差异时在备份、维护、停服、迁移和切换前失败，并提示安排独立的本站配置维护。通过包校验的候选可先存入 `releases/`，活动版本仍由 `current` 指定。首次安装生成片段，此后的普通版本切换沿用它。HTTPS/WSS 探针失败继续关闭入口、保留维护状态，并在当前数据库兼容时恢复旧代码。[更新与回退手册](../OPERATIONS.md#更新与异常恢复)

## Linux 原生回归

候选源码 `00beb62b2cf2bbb9d56d1ed503c60b3bcf15cdd1`。[候选工作流](https://github.com/Yansier/MetPoker/actions/runs/50023700994)

Ubuntu 24.04、PHP 8.2.36 CLI/FPM、SQLite 3.45.1。`deploy/tests/native-smoke.sh` 的下列原生部署检查全部通过。[原生回归及负载数据](https://github.com/Yansier/MetPoker/actions/runs/50023700994/artifacts/17103238881)

| 场景 | 判定 |
| --- | --- |
| 模板原文变化、渲染内容相同 | `update` 与反向 `rollback` 成功，站点片段 inode 和 Nginx worker PID 保持一致 |
| 新增有效路由或含无效指令 | 更新返回配置变更错误。版本、站点片段、备份、服务 PID、数据库指纹和密钥一致，在线路由及 HTTPS/WSS 可用 |
| 回退到已暂存的不同配置版本 | 与更新采用同样的拒绝条件及原实例验证 |
| 候选 FPM 探针失败或 HTTPS 证书校验失败 | 兼容旧版本恢复，入口返回 503，旧数据库和密钥保留，手工 `start` 后探针正常 |
| 既有安装与加密恢复 | 保留管理员、默认发放、强杀托管恢复、隔离恢复和显式正式恢复检查 |

同一候选在真实 PHP 8.2.36 上完成 351 项 PHPUnit、9,777,633 条断言、15,000 手核心随机模拟和 3 个固定场景。102 项 Vitest 与 31 项真实 Chromium E2E 通过。机器人完成 1,000 手、8,742 次决策，1,000 次非法命令均被拒绝，覆盖和性格判定全部通过。Composer 和 npm 审计均无报告漏洞，PHP 语法、TypeScript 和生产构建均通过。[全量回归](https://github.com/Yansier/MetPoker/actions/runs/50023700994/job/154203374987) · [模拟统计](https://github.com/Yansier/MetPoker/actions/runs/50023700994/artifacts/17101732190)

两档 Nginx HTTPS/FPM/WSS 负载使用原阈值和 30 秒预热，均为 20 连接、4 个六人房。360 秒档提交 858 次、客户端确认 486 次，1,800 秒档提交 3,038 次、客户端确认 1,518 次。两档命令 P95/P99 均为 5/7 ms，事件循环 P99 为 1 ms。隐私、筹码漂移、重复返还、结算屏障差异、未确认动作及结束托管均为 0。[负载原始 JSON](https://github.com/Yansier/MetPoker/actions/runs/50023700994/artifacts/17103238881)

## 生产候选与 Git 交付

- 安装包 `metpoker-00beb62b2cf2bbb9d56d1ed503c60b3bcf15cdd1.tar.gz`，374,066 字节，240 个文件。[下载包、SHA-256 文件和逐文件清单](https://github.com/Yansier/MetPoker/actions/runs/50023700994/artifacts/17104407145)
- 安装包 SHA-256 为 `b041e042112894ceba04bfd48a07693847e9c8562e1da50e889f4219bff9802b`，清单 SHA-256 为 `1116c5372bb8d6b2791882fbf8c1051ad17a826c2d36812bc7c92a20af3a4e09`。
- 原生部署作业使用上述 Git 源码构建并安装候选。制品作业校验并发布同一包。下载后再次核对摘要、版本戳及清单，包内运维工具和两份手册与该 Git 提交的文件逐字节一致。[制品复核](https://github.com/Yansier/MetPoker/actions/runs/50023700994/job/154227920209)
- 已验收源码保留在 `codex/phase-4a-ci`。`main` 的最终交付在其上追加本报告及阶段状态文档，运行、部署、测试和依赖文件相同。交付 SHA 以本地、`origin/main` 与 GitHub 直接回读为准。[GitHub main](https://github.com/Yansier/MetPoker/commits/main/)

## Phase 4B 实际服务器预检

正式目标为共享宝塔主机。独立的 FPM service 和 Unix socket 是访问控制的一部分，同 UID 进程可获得相同 socket 权限。正式预检须记录实际 Ubuntu 版本、宝塔 Nginx 与 PHP CLI/FPM 版本及路径、Nginx worker 与相关 PHP 项目的有效 UID/GID、MetPoker 专用用户和 socket 属主/权限/ACL、端口占用、磁盘和可用内存，以及域名解析和 SSL 证书状态。发现身份复用与预期边界不符时，必须停止安装并报告，由 Met 和所有者决定方案。[预检清单](../OPERATIONS.md#phase-4b-共享服务器预检)

Phase 4A.1 已交付，等待 Met 最终复审。以上运行数据来自隔离 Ubuntu，实际宝塔服务器预检及安装留待 Phase 4B 另行授权。
