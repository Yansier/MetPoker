# 宝塔快速安装

MetPoker 的正式域名计划为 `metpoker.xhimier.com`。安装包通过域名参数适配其他站点。以下命令面向实际获准部署时使用，Phase 4A 在隔离环境验证。

1. 先完成共享服务器预检，再在宝塔创建独立网站并配置 HTTPS。复用兼容的 64 位 PHP 8.2+、现有 Nginx 和 Python 3.10+。选择由 root 管理且未使用的应用目录，默认 `/opt/metpoker`。网站可用目录为 `/opt/metpoker/current/frontend/dist`。[共享服务器预检](OPERATIONS.md#phase-4b-共享服务器预检)
2. 从验收记录指定的 GitHub Actions 制品下载 ZIP，取出其中的 `.tar.gz` 和同名 `.sha256`，上传到仅你可管理的目录。核对源码 SHA 与报告一致，在包目录执行 `sha256sum -c metpoker-<SHA>.tar.gz.sha256`，通过后解压。候选包含前端、PHP 生产依赖及维护工具。[候选验收及校验值](https://github.com/Yansier/MetPoker/blob/main/docs/reviews/PHASE_4B_0_2_REPORT.md)
3. 通过 SSH 在已校验的解压目录运行以下安装命令。使用现有 PHP，BaoTa 路径以实际预检为准。终端提示输入首管理员登录名、昵称和不回显的初始密码。首次安装生成新库、新密钥及默认机器人。

   ```bash
   sudo python3 deploy/metpoker install ../metpoker-<SHA>.tar.gz \
     --sha256 <经核对的SHA256> --domain metpoker.xhimier.com \
     --php /www/server/php/82/bin/php --fpm /www/server/php/82/sbin/php-fpm \
     --nginx /www/server/nginx/sbin/nginx --nginx-user www \
     --gateway-lua-dir /www/server/nginx/lib/lua
   ```

   使用原生无 Lua 模块的 Nginx 时省略 `--gateway-lua-dir`。宝塔 Lua 版复用现有匹配的库。安装器在创建数据库和管理员前先实际启动网关并检查 Unix HTTP socket。

4. 在**该网站的 HTTPS `server` 块**接入 `include /opt/metpoker/nginx-site.conf;`，保留本站证书、TLS 及 ACME 配置。先在宝塔保存本站备份，再替换重复的 `root`、`index`、日志、PHP include 和 `location /`。片段把 API 转给独立 Unix HTTP 网关。按预检确认外层主进程可读本站受保护的代理 include，再用现有宝塔 Nginx 执行 `nginx -t`，成功后由面板平滑重载。失败时撤回此次本站修改，复检后重载。
5. 运行以下检查，然后在浏览器使用刚创建的管理员账号登录。数据与试玩环境独立，当前正在使用的其他站点沿用原服务。

   ```bash
   sudo python3 /opt/metpoker/current/deploy/metpoker doctor --web
   ```

如需换内部端口，安装时传入 `--ws-port` 和 `--ipc-port`，默认 18790、18791。已有实例重复安装同一版本会核验状态。后续更新和回退仅在渲染后的 Nginx 片段一致时走普通流程，片段变更需单独安排本站配置切换。[运维、备份和回退](OPERATIONS.md)

若已用 Phase 4B.0.1 候选初始化管理员并在网关启动时中断，请核对新包后使用 `resume-install`。宝塔网站、证书和原管理员继续沿用。[恢复命令与使用边界](OPERATIONS.md#恢复本次中断的首次安装)
