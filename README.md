# 个人碎片笔记站（Memos 风格，多用户）

部署在香港 PHP 虚拟主机上的个人碎片笔记站：访客公开只读、注册用户可发布并管理自己的笔记、站长（owner）由**网页安装向导**创建并拥有最高权限。需求与验收以仓库内的 [`SPEC.md`](SPEC.md)（v1.0）为准。

> **当前进度：M1（网页安装向导、账号、权限、可见性与发布闭环）**
> 本站按 SPEC v1.0 重构：**站点根目录直出**（根 `index.php` + 根 `.htaccess` + `assets/`，没有 `public/`）；**没有 `.env`、没有 `SETUP_TOKEN`**；部署包解压到站点根目录即可使用，首次访问自动进入 `/install` 网页安装向导，填表后自动生成 `data/config.php`、建库并创建站长账号。
> 后续里程碑：M2 图片/受控媒体路由/RSS、M3 表情反应/管理后台/成员管理/导出/恢复页、M4 MD3 视觉与动效/动态取色/多端、M5 安全与流量验收；v1.5 功能见 SPEC §3.13。

## 技术栈

- PHP ≥ 8.2（CI 使用 8.3），Slim 4 + Twig 3 + PDO SQLite（WAL）
- 运行数据全部位于 `data/`：`config.php`（安装向导生成）、`app.sqlite`、`logs/`、M2 起的 `uploads/`、`private_uploads/`
- 依赖由 Composer 管理；GitHub Actions 负责代码检验与含 `vendor/` 的部署包构建

## 目录结构

```
index.php                入口（未安装时进入安装向导，已安装时运行 Slim 应用）
.htaccess                重写规则 + 拒绝访问 data/、src/、templates/、vendor/、tests/ 等
assets/                  静态资源（app.css / app.js）
src/                     应用代码（PSR-4: App\）
templates/               Twig 模板（含安装向导、站长密码恢复）
tests/                   HTTP 级自动化验收（php tests/run.php）
data/                    运行时数据（Git 忽略；安装时自动创建，整目录备份）
vendor/                  生产依赖（不进 Git，部署包内含）
composer.json / composer.lock
.github/workflows/       CI（语法 + 验收测试）与 Release（部署包）
```

## 部署与安装（面板 / FTP，无需 SSH 与命令行）

### 1. 获取部署包

- **方式 A（推荐）**：到 GitHub **Releases** 下载 `memos-site-deploy.zip`（或 Actions 的 `Release package` 工作流产物）。部署包**含 `vendor/`，不含 `data/`、不含任何配置文件与数据库**。
- **方式 B（主机有 SSH + Composer）**：`git pull` 后执行 `composer install --no-dev --optimize-autoloader`。

### 2. 主机准备

1. 面板把 PHP 版本切到 **8.2 或 8.3**；确认扩展：`pdo_sqlite`、`mbstring`、`fileinfo`、`openssl`；图片功能（M2 起）另需 `gd`（含 WebP）或 `imagick`；如可用建议同时启用 `zip`。`memory_limit ≥ 128M`。
2. **推荐 Apache / LiteSpeed**：会读取 `.htaccess`，自动拦截 `data/` 等敏感目录。若是 **Nginx 等不读 `.htaccess` 的服务器**，必须按下方向你站点配置添加 `location` 拒绝规则（安装向导检测到非 Apache 环境也会显示警告和片段，请务必配置，否则 `data/app.sqlite` 可能被直接下载）。
3. 确认域名指向的站点根目录（如 `public_html`）**就是上传目录**——不需要改文档根、不需要 `public/` 子目录。

### 3. 上传解压

1. 把 `memos-site-deploy.zip` 直接解压到站点根目录（解压后根目录下应能看到 `index.php`、`.htaccess`、`assets/`、`src/`、`templates/`、`vendor/`）。
2. 权限：站点根目录 PHP 进程可写，或预先创建 `data/` 并设为可写（安装时会在其中创建 `config.php`、`app.sqlite`、`logs/`、`.htaccess`）。
3. 开启 HTTPS（Let's Encrypt 自动续期）；域名已能正常访问。

### 4. 网页安装向导 `/install`

1. 打开站点，任何页面都会自动跳转到 `/install`。页面会先做**环境自检**：PHP 版本、必需扩展、GD/Imagick 提示、`data/` 可写性、Web 服务器类型（非 Apache 时给出 Nginx 规则及警告）。有阻止项时安装按钮禁用、提交会被拒绝。
2. 填写：**站点地址**（按当前访问地址预填，可改为最终域名，如 `https://notes.example.com`；不要带路径/参数）、**站长用户名**（2–20 位）、**显示名**（可选，留空用用户名）、**密码**（8–72 位，两次确认）。
3. 提交后系统自动：生成随机 `session_secret` 写入 `data/config.php` → 写入 `data/.htaccess`（拒绝直接访问）→ 建库并初始化所有表 → 创建 `role=owner` 的站长账号 → 自动登录 → 跳转首页（Flash 提示安装完成）。
4. 安装完成后 **`/install` 的 GET 与 POST 一律返回 404**。之后对外只有登录/注册；站长登录后可看到「后台」入口（M1 为占位页，管理功能在 M3 提供）。

> **安全提示（重要）**：安装向导没有口令保护——**谁先完成安装，谁就是站长**。上传部署包后请立刻打开站点完成安装；在安装完成前不要把域名发给别人。如果已被别人抢注：**删除整个 `data/` 目录**即可回到未安装状态重新安装（已有数据会一并清空）。
>
> 建议安装时直接填写最终 HTTPS 域名；若先用 HTTP 安装、之后才切 HTTPS，请把 `data/config.php` 中的 `app_url` 改成 `https://...`。此后（`app_env=production` 且 `app_url` 为 https）HTTP 请求会 301 跳转到 HTTPS，并发送 HSTS。

### 5. 配置文件 `data/config.php`

安装向导自动生成，是 PHP 文件（直接访问只会执行、不泄露源码；同时被 `data/.htaccess` 与根 `.htaccess` 拒绝访问）：

```php
<?php
return [
    'app_env' => 'production',
    'app_url' => 'https://notes.example.com',
    'session_secret' => '（安装时自动生成的 64 位十六进制随机串）',
    'recovery_token' => '',   // 默认空 = 禁用站长密码恢复；启用时填 ≥24 位随机口令，用后清空
    'trusted_proxy' => '',    // 仅在可信反向代理后填写代理 IP/CIDR，如 '127.0.0.1'；默认空
];
```

- 不需要 `.env`、不需要 `SETUP_TOKEN`、不需要 `APP_URL`/`SESSION_SECRET` 环境变量。
- `config.php` 与整个 `data/` 一起备份、一起恢复；不要提交到 Git、不要贴到聊天或截图。
- 轮换 `session_secret` 只会使访客 Cookie / CSRF / Flash 失效，**不会**使已登录会话失效（会话存于数据库 `sessions` 表，只保存 `sha256(token)`）。需要全端强制登出时可清空 `sessions` 表。

## 站点初始化与账号流程（M1）

1. **站长账号由安装向导创建**（不是首个注册者），`role=owner`，不可被禁用、删除或降级；数据库触发器 + 唯一索引兜底（仅允许一名 owner，并发安装也只能成功一次）。
2. 安装完成后默认开放注册（`registration_open=1`，M3 后台可关闭）：用户名 2–20 位中英文/数字/下划线/连字符（唯一、不区分大小写）；密码 8–72 字符；无邮箱验证，忘记密码需站长重置。后续注册用户均为 `user`。
3. 登录使用数据库会话：Cookie `memos_session` 为 256-bit 随机令牌（`HttpOnly`、`SameSite=Lax`，HTTPS 下带 `Secure`），30 天绝对有效期；重启浏览器仍保持登录。
4. 账户设置 `/account`：修改显示名（所有笔记卡片通过 JOIN 实时同步作者名）；修改密码 `/account/password` 需验证当前密码，成功后吊销本人全部会话（包括当前会话）并轮换当前设备会话。
5. 强制改密：`must_change_password=1` 的用户（后台重置临时密码后）登录时，除 `/account/password` 与 `/logout` 外的请求都被拦截到改密页，改密成功后解除。
6. 退出登录 `POST /logout`（带 CSRF）吊销当前会话并清除 Cookie。
7. 普通用户忘记密码：由站长在后台重置临时密码（成员管理在 M3；服务层 `AuthService::resetUserPassword` 已实现，重置即时吊销该用户全部会话）。
8. 其他安全基线：所有 POST 校验 CSRF（签名双提交 Cookie）+ `Origin` + `Sec-Fetch-Site`；登录连续失败 5 次/IP 锁 15 分钟；注册 3 次/IP/小时；发帖 20 条/小时/用户；未配置 `trusted_proxy` 时忽略 `X-Forwarded-For` / `Forwarded`。

### 站长密码恢复（`/owner/recover`）

默认禁用（`recovery_token` 为空）。需要时：

1. 编辑 `data/config.php`，把 `recovery_token` 设为一串自己记牢的随机口令（**至少 24 位**）。
2. 访问 `/owner/recover`，输入该口令与新密码（8–72 位）。成功后站长旧密码立即失效、**站长全部登录会话立即吊销**。
3. 使用后请把 `recovery_token` 清空（恢复页重新禁用）。恢复接口按 IP 限流（5 次/小时），禁用与口令错误返回统一提示。

## 权限与可见性（M1 已生效，验收重点）

- **三档可见性**（每篇笔记）：`public` 公开（访客/登录用户可见）、`login` 仅登录、`private` 仅自己（**站长也不可见他人私密笔记，访问 `/m/{id}` 返回 404**）。
- 唯一可见性作用域：`App\Domain\MemoVisibility::visibleTo($viewerId)`；时间线、标签筛选、搜索、用户主页、永久链接均复用它。
- 不可见资源统一返回 **404**，不泄露存在性与内容；搜索结果同样不会泄露不可见笔记。
- 写接口全部校验归属：普通用户只能编辑/删除/置顶自己的笔记；站长可删除**可见范围内**（公开 / 仅登录）的他人笔记，但不能编辑、置顶或删除他人「仅自己」笔记（返回 404）。
- 发布/编辑/删除/置顶、三档可见性选择、时间线（置顶区 + 日期分组 + 20 条/页分页）、永久链接 `/m/{id}`、复制链接、用户主页 `/u/{username}`、搜索 `/search`、标签筛选 `/?tag=` 均可用。
- 站长「后台」`/admin` 在 M1 仅为占位页；站点设置、成员管理、配额、ZIP 导出在 M3。

## 安全响应头与数据目录保护

- CSP：`default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'`（无内联脚本）。
- 响应头：`X-Content-Type-Options: nosniff`、`Referrer-Policy: strict-origin-when-cross-origin`、`X-Frame-Options: DENY`、`Cross-Origin-Resource-Policy: same-origin`、`Permissions-Policy`、HSTS（HTTPS 下）。
- 代码与数据均位于站点根目录内，靠拒绝规则保护：
  - **根 `.htaccess`**（仓库自带，Apache/LiteSpeed 生效）：拒绝 `data/`、`src/`、`templates/`、`vendor/`、`tests/`、`.git*`、`composer.*`、`README.md`、`SPEC.md`、点文件等；仅放行 `/assets/` 静态文件，其余重写到 `index.php`。
  - **`data/.htaccess`**（安装向导/首次加载自动写入）：`Require all denied` / `Deny from all`。
  - **Nginx（不读 `.htaccess`）**：必须手动在站点 `server` 块添加拒绝规则（安装向导检测到非 Apache 时同样会显示）：

```nginx
location ~ ^/(?:data|src|templates|vendor|tests|\.git|\.github)(?:/|$) {
    deny all;
}
location ~ /\.(?!well-known) {
    deny all;
}
location ~ ^/(?:composer\.(?:json|lock)|README\.md|SPEC\.md)$ {
    deny all;
}
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```

- `php -S` 内置服务器（仅 CI）下由 `index.php` 路由脚本拒绝上述路径并直接返回 403。
- `display_errors=Off`（`index.php` 强制设置）；错误日志写入 `data/logs/app.log`，错误页不泄露堆栈/路径/SQL。

## 备份与恢复

备份范围固定为**整个 `data/` 目录**（含 `config.php`、`app.sqlite` 及 `-wal`/`-shm`、`logs/`，以及 M2 起的 `uploads/`、`private_uploads/`），加站点源码/部署包。备份文件请放到 Web 不可访问的位置并异地留存；建议每月至少一次，重要内容更频繁。

恢复步骤：

1. 停止站点或选择低峰期；把部署包解压到站点根目录。
2. 将备份的整个 `data/` 目录放回站点根目录（与 `index.php` 同级），确认其中的 `config.php` 的 `app_url` 与当前域名/HTTPS 一致（不一致就改 `app_url`）。
3. 确认根 `.htaccess` 与 `data/.htaccess` 存在，且 Web 服务器拒绝直接访问 `data/`、`src/` 等目录。
4. 访问站点首页，确认笔记、账号完整；`/install` 应为 404（因为已有 `config.php` 且库中有 owner）。
5. SQLite 使用 WAL 模式，备份/恢复时请把 `data/app.sqlite` 与同目录 `-wal`、`-shm` 一起处理，或先停站再复制。

## 本地开发与验证

默认验证链路是 GitHub Actions（PHP 8.3 + `composer validate --strict` + `composer install --no-dev` + 全量 `php -l` + HTTP 级验收）。本地有 PHP 8.2+/Composer 时也可自检（需要**全新的 `data/`**，测试结束会删除 `data/`）：

```bash
composer install
find src tests index.php -name '*.php' -print0 | xargs -0 -n1 php -l
rm -rf data
php -S 127.0.0.1:8080 -t . index.php
# 另一个终端：
TEST_BASE_URL=http://127.0.0.1:8080 php tests/run.php
```

## M1 主机手测清单（部署后逐项确认）

- [ ] 解压到站点根目录即可访问；根目录有 `index.php`、`.htaccess`、`assets/`，**没有** `public/` 子目录、没有 `.env`。
- [ ] 未安装时访问 `/`、`/login`、`/register`、任意路径均 302 跳转到 `/install`；`/assets/app.css` 正常加载。
- [ ] `/install` 显示环境自检（PHP、扩展、`data/` 可写、服务器类型）；非 Apache 主机能看到 Nginx 拒绝规则警告与片段。
- [ ] 提交安装后自动跳首页并显示站长标识与安装完成提示；再次访问/提交 `/install` 返回 404。
- [ ] `data/config.php`、`data/.htaccess`、`data/app.sqlite` 已自动生成；`config.php` 含 `app_url` 与 64 位随机 `session_secret`，无明文密码；默认 `recovery_token` 为空。
- [ ] **直接访问** `/data/app.sqlite`、`/data/config.php`、`/src/Support/Config.php`、`/templates/layout.html.twig`、`/vendor/autoload.php`、`/composer.json`、`/README.md`、`/.htaccess` 均被拒绝（403/404），拿不到数据库、配置或源码（Nginx 主机尤其要点检）。
- [ ] 关闭浏览器重开仍保持登录；30 天内会话有效。
- [ ] 第二个账号注册后为普通用户，无法进入 `/admin`（403）、无法编辑/删除/置顶他人笔记。
- [ ] 三档可见性：访客看不到「仅登录/仅自己」笔记的正文与链接；访客访问其 `/m/{id}` 均 404；站长访问他人「仅自己」也是 404；时间线、搜索、标签筛选、用户主页均不泄露。
- [ ] 公开时间线按日期分组显示作者名；复制链接指向 `站点地址/m/{id}`；改名后卡片作者名同步更新。
- [ ] 修改密码后：当前设备仍登录，另一设备/浏览器会话立即失效；旧密码无法登录。
- [ ] 站长恢复：在 `data/config.php` 填入 ≥24 位 `recovery_token` → `/owner/recover` 重置成功 → 旧会话失效、新密码可登录；用后清空 `recovery_token`。
- [ ] 开启 HTTPS 且在 `config.php` 设置 `https://` 的 `app_url` 后：HTTP 请求 301 跳转 HTTPS，响应带 HSTS。
- [ ] （可选，会清空数据）删除整个 `data/` 后访问首页重新回到 `/install`。

## M1 说明与已知边界

- M1 正文为纯文本转义 + 换行 + `#标签` 链接；CommonMark 安全渲染、图片上传/受控媒体路由 `/media/...`、RSS、用户主页增强等在 M2。
- `/admin` 在 M1 为占位页；站点设置、成员管理（重置密码/禁用/配额）、ZIP 导出在 M3；MD3 视觉与动效在 M4。
- 日期分组默认按浏览器时区（无 JS 时为 `Asia/Shanghai`）。
- 若主机使用 Nginx 等不读 `.htaccess` 的服务器，**`.htaccess` 不生效**，务必按上方片段配置拒绝规则；这是站点根直出方案唯一的部署前提。
- 安装向导无口令保护，抢注风险由「部署后立即安装 / 被抢注则删除 `data/` 重装」兜底；`data/config.php` 是 PHP 文件，被直接执行时不会输出内容，但仍必须配置拒绝规则避免 `app.sqlite` 被下载。
