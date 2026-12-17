# 个人碎片笔记站（Memos 风格，多用户）

部署在香港 PHP 虚拟主机上的个人碎片笔记站：访客公开只读、注册用户可发布并管理自己的笔记、首位注册者为站长（owner）。需求与验收以仓库内的 [`SPEC.md`](SPEC.md) 为准。

> **当前进度：M1（账号、权限、可见性与发布闭环）**
> 已完成：首用初始化、注册/登录/登出（数据库会话）、账户设置与改密、强制改密、三档可见性（公开 / 仅登录 / 仅自己）、时间线（置顶 + 日期分组 + 分页）、永久链接与复制链接、发布/编辑/删除/置顶、标签筛选、搜索、用户主页、基础安全基线、CI 自动化验收。
> 后续里程碑：M2 图片/受控媒体路由/RSS、M3 表情反应/管理后台/导出/恢复页、M4 MD3 视觉与动效/动态取色/多端、M5 安全与流量验收；v1.5 功能见 SPEC §3.13。

## 技术栈

- PHP ≥ 8.1（推荐 8.2/8.3；CI 使用 8.3），Slim 4 + Twig 3 + PDO SQLite
- 无构建步骤、无外部 CDN、无对象存储；所有页面与静态资源同源
- 首次请求自动建表/迁移（`schema_migrations`），**运行不依赖命令行**
- 依赖由 Composer 管理；本地不要求安装 PHP/Composer，由 GitHub Actions 完成检验与部署包构建

## 目录结构

```
public/                  Web 根目录（唯一对外入口）
  index.php              前端控制器（内置服务器下也负责静态文件放行）
  .htaccess              Apache 重写规则
  assets/                app.css / app.js（本地静态资源）
src/
  Application.php        容器组装、路由、中间件、错误处理
  Domain/                可见性作用域 MemoVisibility::visibleTo()
  Http/Controllers/      页面与表单控制器
  Http/Middleware/       CSRF / 认证 / 强制改密 / 管理员 / Flash
  Repository/            SQLite 数据访问
  Service/               AuthService（注册、初始化、登录、改密、重置、禁用）
  Support/               Env、Config、Database、Migrator、Settings、Password、RateLimiter、ClientIp 等
  View/                  View、Twig 扩展、错误页
templates/               Twig 模板
tests/                   HTTP 级自动化验收（tests/run.php）
.github/workflows/       CI（语法 + 验收测试）与 Release（含 vendor 的部署包）
.env.example             环境变量模板（不含真实密钥）
.htaccess                项目根目录防直接访问规则（纵深防御）
```

## 环境变量（`.env`）

复制 `.env.example` 为 `.env` 后填写（`.env` 被 `.gitignore` 排除，**不要提交到 Git**）：

| 变量 | 必填 | 说明 |
|---|---|---|
| `APP_ENV` | 是 | `production` 或 `testing`（`testing` 关闭 HTTPS 强制跳转） |
| `APP_URL` | 是 | 站点对外地址，不带末尾斜杠；生产环境使用 `https://...` |
| `SESSION_SECRET` | 是 | ≥ 32 位随机串（用于 CSRF 与 Flash 签名）；生成：`openssl rand -hex 32` |
| `SETUP_TOKEN` | 首次初始化必填 | ≥ 24 位随机串；仅空库首次初始化使用，完成后通道自动关闭 |
| `OWNER_RECOVERY_TOKEN` | 否 | 站长找回密码用（≥ 24 位，留空禁用；恢复页在 M3 提供） |
| `DB_PATH` | 否 | SQLite 文件路径；留空为 `./data/app.sqlite`；数据库所在目录同时作为数据目录（上传目录、日志） |
| `TRUSTED_PROXY` | 否 | 仅当站点位于可信反向代理后时填写代理 IP/CIDR；留空时只信任 `REMOTE_ADDR`，转发头一律忽略 |

数据目录（默认 `data/`，**位于 `public/` 之外**）包含：`app.sqlite`（SQLite）、`logs/app.log`、`.htaccess`（拒绝直接访问），以及 M2 起的 `uploads/`、`private_uploads/`。

## 部署到虚拟主机

### 1. 推送到 GitHub（用户操作）

仓库已初始化并提交（分支 `main`）。创建好 GitHub 仓库后：

```bash
git remote add origin git@github.com:<你的账号>/<仓库名>.git
git push -u origin main
```

推送后 GitHub Actions 自动运行 `CI` 工作流；页面 Actions 里应看到绿色通过。**不要把真实 `.env`、`data/` 提交到仓库。**

### 2. 获取部署包（两种方式任选）

- **方式 A（推荐，无 SSH 也可用）**：在 GitHub 上打 tag（如 `v0.1-m1`）或手动运行 `Release package` 工作流，Actions 会用 PHP 8.3 安装 `composer install --no-dev`，产出 `memos-site-deploy.zip`（**含 `vendor/`，不含 `.env`、`data/`**）。在 Actions 运行的 Artifacts 或 GitHub Release 中下载。
- **方式 B（主机支持 SSH + Composer）**：在主机上 `git pull` 后执行 `composer install --no-dev --optimize-autoloader`。此时主分支不需要 `vendor/`。

### 3. 上传与站点根目录

1. 在主机面板把 PHP 版本切到 **8.2 或 8.3**，确认扩展：`pdo_sqlite`、`gd`（含 WebP）、`mbstring`、`fileinfo`、`openssl`、`zip`；`memory_limit ≥ 128M`。
2. 上传并解压部署包到主机目录（例如 `~/memos-site`）。**不要把 `data/` 或 `.env` 一起打包上传**（`.env` 在主机上手工创建）。
3. **把站点（域名）根目录指向 `public/`**（强烈推荐，这是整个 `data/` 位于 Web 根外的关键）。若面板无法修改文档根，至少确认 Nginx/Apache 规则拒绝访问 `data/`、`src/`、`templates/`、`vendor/`、`tests/`、`.env`、`.git/` 等目录与文件（仓库根目录的 `.htaccess` 为 Apache 提供兜底拒绝规则；Nginx 需自行配置 `location` 拒绝）。
4. 在项目根目录按 `.env.example` 新建 `.env` 并填写（`SETUP_TOKEN` 建议用 `openssl rand -hex 32`，至少 24 位）。
5. 目录权限：项目目录只读 + `data/` 可写（`755`/`775`，以主机实际用户为准）。
6. 开启 HTTPS（Let's Encrypt 自动续期），将 `APP_URL` 设为 `https://你的域名`。`APP_ENV=production` 且 `APP_URL` 为 https 时：HTTP 请求 301 跳转到 HTTPS，并发送 HSTS。
7. 首次访问站点，进入 `/register` 完成「站点初始化」。因为 `APP_ENV=production`，不要用明文 HTTP 做初始化。

> **安全提示**：写好后不要把 `.env` 贴到聊天、Issue 或截图中；若曾泄露，立即轮换 `SESSION_SECRET` 与 `SETUP_TOKEN`。轮换 `SESSION_SECRET` 会使访客 Cookie/CSRF/Flash 失效，但**不会**使已登录会话失效（登录会话存于数据库 `sessions` 表，只存 sha256 哈希）。

## 站点初始化与账号流程（M1）

1. 空库访问 `/register` 会显示「站点初始化」：填写用户名、密码（8–72 字符）、确认密码、以及 `.env` 中的 `SETUP_TOKEN`。
2. 成功后创建首个账号，角色为 `owner` 并自动登录。此后初始化通道关闭，`/register` 变为普通注册（受 `registration_open` 开关控制，默认开启）。
3. 后续注册用户为 `user`：用户名 2–20 位中英文/数字/下划线/连字符（唯一、不区分大小写）；密码 8–72 字符。**无邮箱验证，忘记密码需站长重置**（成员管理在 M3 提供；M1 已提供服务层与强制改密流程）。
4. 登录使用数据库会话：Cookie `memos_session` 为 256-bit 随机令牌（`HttpOnly`、`SameSite=Lax`、HTTPS 下带 `Secure`），数据库 `sessions` 只存 `sha256(token)`；绝对有效期 30 天。
5. 账户设置 `/account`：修改显示名（笔记卡片直接 JOIN `users`，改名后作者名同步更新）；修改密码 `/account/password` 需验证当前密码，**成功后吊销本人全部会话（包括当前会话）并轮换当前设备会话**。
6. 强制改密：当用户被标记 `must_change_password=1`（如后台重置临时密码后）登录，所有请求（除 `/account/password` 与 `/logout`）都会被拦截跳转到改密页，改密成功后解除。
7. 退出登录 `POST /logout`（带 CSRF）吊销当前会话并清除 Cookie。

### 记不住的密码 / 站长恢复

- 普通用户：由站长重置（M3 后台成员管理；服务层 `AuthService::resetUserPassword` 已实现：生成随机临时密码、标记强制改密、吊销该用户全部会话）。
- 站长找回密码：`/owner/recover`（使用 `.env` 的 `OWNER_RECOVERY_TOKEN`）在 **M3** 随管理后台一起提供。恢复后请轮换 `OWNER_RECOVERY_TOKEN` 与 `SESSION_SECRET`。

## 权限与可见性（M1 已生效，验收重点）

- **三档可见性**（每篇笔记）：`public` 公开（访客/登录用户可见）、`login` 仅登录、`private` 仅自己（**站长也不可见他人私密笔记，访问 `/m/{id}` 返回 404**）。
- 唯一可见性作用域：`App\Domain\MemoVisibility::visibleTo($viewerId)`；时间线、标签筛选、搜索、用户主页、永久链接均复用它。
- 不可见资源统一返回 **404**，不泄露存在性与内容；搜索结果与标签建议同样不会泄露不可见笔记。
- 写接口全部校验归属：普通用户只能编辑/删除/置顶自己的笔记；站长可删除**可见范围内**（公开 / 仅登录）的他人笔记，但不能编辑、置顶或删除他人「仅自己」笔记。
- owner 不可被禁用/降级；数据库触发器兜底：最后一个 owner 不可被删除、降级或禁用。
- 其他安全基线：所有 POST 校验 CSRF（双提交签名 Cookie）+ `Origin` + `Sec-Fetch-Site`；CSP `default-src 'self'`、`script-src 'self'`（无内联脚本）、`style-src 'self' 'unsafe-inline'`、`frame-ancestors 'none'`、`base-uri 'self'`、`form-action 'self'`；安全响应头 `nosniff` / `Referrer-Policy` / `X-Frame-Options` / `CORP`；密码优先 Argon2id、回退 bcrypt，登录成功自动 `password_needs_rehash` 升级；登录连续失败 5 次/IP 锁 15 分钟；注册 3 次/IP/小时；发帖 20 条/小时/用户；未配置 `TRUSTED_PROXY` 时忽略 `X-Forwarded-For` / `Forwarded`。

## 备份与恢复

备份范围（建议每月至少一次，重要内容更频繁）：

- 整个 `data/` 目录：SQLite 数据库（含 WAL 文件）、`logs/`，以及 M2 起的 `uploads/`、`private_uploads/`（公开与私有图片全部位于 `data/` 内）。
- 项目根目录的 `.env`（含密钥，单独加密保存，**不要放进 Web 目录**）。

恢复步骤：

1. 停止站点或选择低峰期；把新部署包解压到新的站点目录。
2. 将备份的 `data/` 整体放回项目根目录（与 `public/` 同级）。
3. 将备份的 `.env` 放回项目根目录并确认 `DB_PATH` 与备份时一致（默认不设即可）。
4. 确认站点根仍指向 `public/`，访问首页验证笔记、账号是否完整。
5. 若更换了主机/域名，更新 `.env` 中的 `APP_URL` 并确认 HTTPS；`SESSION_SECRET` 发生变化只会重置访客 Cookie 与 CSRF，不影响已登录会话（会话在数据库）。

SQLite 使用 WAL 模式，备份时请**整体复制 `data/app.sqlite` 以及同目录的 `-wal`、`-shm` 文件**，或先按主机能力做一次快照；恢复时三者一起放回，避免丢失最近提交。

## 本地开发与验证

默认验证链路是 GitHub Actions；本地仅需 Git。如本机有 PHP 8.2+ / Composer，也可以自检：

```bash
composer install
find src public tests -name '*.php' -print0 | xargs -0 -n1 php -l
composer validate --strict

# 在一个终端启动（先设置与 CI 相同的环境变量）
APP_ENV=testing APP_URL=http://127.0.0.1:8080 \
SESSION_SECRET=test-session-secret-0123456789abcdef0123456789abcdef \
SETUP_TOKEN=test-setup-token-0123456789abcdef0123456789 \
DB_PATH=data/test.sqlite \
php -S 127.0.0.1:8080 -t public public/index.php

# 另一个终端（测试要求是全新数据库）
APP_ENV=testing APP_URL=http://127.0.0.1:8080 TEST_BASE_URL=http://127.0.0.1:8080 \
SESSION_SECRET=test-session-secret-0123456789abcdef0123456789abcdef \
SETUP_TOKEN=test-setup-token-0123456789abcdef0123456789 \
DB_PATH=data/test.sqlite \
php tests/run.php
```

`tests/run.php` 是 HTTP 级验收脚本（248+ 项断言），覆盖：首用初始化/关闭、owner/user 角色、注册/登录限流、数据库会话 30 天与哈希存储、改密吊销其他会话、重置密码/禁用用户会话立即失效、强制改密、三档可见性在时间线/搜索/标签/主页/永久链接的过滤、越权编辑/删除/置顶/后台拒绝、站长不可见他人私密且不可删除、改名同步、XSS 转义、CSRF/Origin 校验、404 错误头、分页等。

## M1 主机手测清单（用户执行）

部署完成后，在真实主机上逐项确认（建议同时用手机/电脑浏览器）：

- [ ] PHP 版本 8.2/8.3；扩展齐全；`data/` 可写；站点根为 `public/`
- [ ] `https://域名/` 可访问，HTTP 自动 301 到 HTTPS；浏览器控制台无 CSP 报错
- [ ] 直接访问 `https://域名/data/app.sqlite`、`/data/.htaccess`、`/../.env`、`/src/Application.php` 均为 404/403，无法下载
- [ ] 空库访问 `/register` 显示「站点初始化」；口令错误/留空被拒绝；正确 `SETUP_TOKEN` 创建站长并自动登录
- [ ] 初始化后再次访问 `/register` 变为普通注册；再注册第二个账号为普通用户
- [ ] 访客（无痕窗口）只能看到公开笔记；访问「仅登录」「仅自己」的 `/m/{id}` 均 404；搜索/标签/用户主页不泄露
- [ ] 普通用户尝试编辑/删除/置顶他人笔记被拒（403），访问 `/admin` 403
- [ ] 站长访问他人「仅自己」笔记 `/m/{id}` 404；可删除公开/仅登录的他人笔记，但无法编辑/置顶
- [ ] 公开时间线按日期分组（今天/昨天/日期），作者名、站长标识、可见性标签正确，置顶笔记在最上方
- [ ] 卡片/详情页「复制链接」成功提示并得到 `https://域名/m/{id}`
- [ ] 修改显示名后所有笔记作者名立即更新；任意笔记正文/显示名中的 HTML 不执行
- [ ] 登录后关闭浏览器重开仍保持登录（30 天内）；无痕设备不共享登录态
- [ ] 修改密码后其他设备刷新即退出登录；绑定 `must_change_password` 的账号登录后被强制跳转改密页（M3 后台重置入口上线后可完整手测）
- [ ] HTTPS 下响应头包含 CSP、`X-Content-Type-Options: nosniff`、`Referrer-Policy`、`Strict-Transport-Security`、`X-Frame-Options`、`Cross-Origin-Resource-Policy`
- [ ] （若配置了 cron）后续 M2 的待发布图片清理将优先走 cron；无 cron 时在请求内节流执行

## 已知边界（M1）

- 管理后台目前是占位页：站点设置、备案号、成员管理、存储配额、ZIP 导出、`/owner/recover` 在 M3 实现；图片上传/媒体路由/配额与清理在 M2 实现；Markdown 在 M2 升级为 CommonMark 安全管线（M1 仅纯文本 + 换行 + `#标签` 链接 + 全量转义）。
- 日期分组默认按 `Asia/Shanghai` 渲染，浏览器端脚本检测到时区不同会写入 `tz` Cookie 并刷新一次以跟随浏览器时区；禁用 JS 的访客看到的是东八区时间。
- 忘记密码依赖站长重置（无邮件服务）；M3 后台成员管理配合强制改密流程完成。
- 主机若无法把站点根指向 `public/`，必须自行配置 Nginx/Apache 拒绝规则；`.htaccess` 仅在 Apache + 允许 `AllowOverride` 时生效。主机面板/FTP 实测待用户提供主机信息后补充。
- 静态资源缓存与完整生产部署（HTTPS、cron、备份策略）按主机环境在 M5 做最终验收。

## 路线图

- **M2**：CommonMark 安全渲染与预览共用、编辑器标签补全、图片粘贴/拖拽/相册上传与压缩、服务端 WebP 三档变体 + 主色占位、GIF 保留、`/media/{base_key}/{variant}` 受控媒体路由与防直链/防盗链、配额与频率限制、待发布图片清理、改可见性迁移图片、灯箱、RSS。
- **M3**：表情反应、管理后台（站点/外观/存储/成员/内容）、`/owner/recover`、全站 ZIP 导出、操作日志。
- **M4**：MD3 完整视觉系统与动态取色、3.11 动效清单逐项实现、手机/平板/桌面三档布局与快捷键。
- **M5**：安全加固复核、流量/性能验收、备份恢复演练与上线文档。
