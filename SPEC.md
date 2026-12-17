# SPEC — 个人碎片笔记站（Memos 风格，多用户版）

- 版本：v1.0（2026-12-17，部署体验大简化：**去掉 `public/` 文档根、去掉 `.env`、去掉 `SETUP_TOKEN`**；部署包解压到虚拟主机站点根目录即可，首次访问进入**网页安装向导**，填表后自动生成配置、建库、建站长账号）
- 状态：核心方向与扩展需求已记录；M1 旧实现（v0.8 方案）作废重做；主机参数按第 8 节核对
- 定位：部署在个人香港虚拟主机上的碎片笔记站（以自用为主，公开可读）；注册用户可发布，站长（owner）由安装向导创建并拥有最高权限

## 1. 已确认决策

| 议题 | 结论 |
|---|---|
| 托管 | 香港虚拟主机（PHP 8.2+ 共享主机）；不使用 Vercel；未备案域名可直接绑定 |
| 代码托管与部署 | GitHub 仓库管理源码与文档；部署 = GitHub Actions 产部署包 zip（含 `vendor/`）→ 面板/FTP **解压到站点根目录即可（不改文档根）**；有 SSH 也可 `git pull` + `composer install --no-dev` |
| 数据库 | SQLite 单文件（PDO，WAL）；如主机不提供则切 MySQL/MariaDB |
| 图片存储 | **全部存虚拟主机本地磁盘**：统一放 `data/`（公开图 `data/uploads/`，非公开图 `data/private_uploads/`）。`data/` 位于站点根目录内，但必须**禁止直接访问**（`.htaccess` / Nginx 规则 + 安装向导自动写 `data/.htaccess`）；**不暴露任何静态直链**，统一经同源受控路由 `/media/{key}/{variant}` 输出；不使用 S3 或任何对象存储；按用户配额防止占满主机磁盘（见 3.4 / 3.6） |
| 防直链与流量控制 | 图片无公开文件 URL：媒体路由校验请求目的/来源（`Sec-Fetch-Dest` / `Sec-Fetch-Site` / `Referer`）+ `Cross-Origin-Resource-Policy: same-origin`，拒绝地址栏直接打开与站外嵌入；浏览器强缓存 + 三档尺寸变体（480 / 1080 / ≤2048）+ 懒加载；媒体请求按 IP 限流；RSS 不内嵌图片 |
| 存储配额与限流 | 普通用户本地图片默认 200MB/人（owner 可改默认值或按人覆盖；owner 不限，受主机磁盘限制）；所有人统一受单条 ≤4 图、单图输入 ≤10MB、发帖 ≤20 条/小时、上传 ≤40 张/小时限制 |
| 账号体系 | 多用户，开放注册（所有者可在后台关闭）；**站长 owner 由安装向导创建（不是首个注册者）**，权限最高且不可删除/降级；之后注册的均为普通用户 user |
| 初始安装 | **网页安装向导 `/install`**：未安装时访问任何页面自动进入；填写站点地址（自动预填）、管理员用户名/显示名/密码即可，系统自动生成 `data/config.php`（含随机密钥）、建库、建 owner 并登录；安装完成后 `/install` 关闭（404）。**没有 `.env`，没有 `SETUP_TOKEN`**。上传后请立刻完成安装；若被他人抢先，删除整个 `data/` 目录即可清空重装 |
| 权限 | 访客只读 + 可点反应；注册用户可发布并管理自己的笔记；所有者额外拥有后台、站点设置、成员管理、删除可见范围内任意笔记（不含他人「仅自己」） |
| 密码与找回 | 所有账号密码以哈希存数据库；登录后可改密；所有者忘记密码：在 `data/config.php` 的 `recovery_token` 填一串自己的口令后走 `/owner/recover` 重置（用完清空）；普通用户忘记密码由所有者在后台重置临时密码 |
| 笔记可见性 | 每篇笔记三选一：**公开**（所有人）/ **仅登录**（登录用户）/ **仅自己**（仅作者）；默认公开 |
| 表情反应 | 任何访客（匿名或登录）都可点；登录用户绑定账号，匿名用户用签名 Cookie 访客 ID；可按 IP 限流；所有者可关闭匿名反应；非公开笔记仅可见者能点 |
| 管理后台 | 仅所有者可进：站点信息、备案号等页脚、主题默认、注册/匿名反应/收录开关、存储设置（默认配额）、成员管理（含每人已用/配额与单人配额覆盖）、全站备份 ZIP 导出 |
| 作者显示 | 每条笔记显示作者头像（首字）、显示名/用户名；点作者名进入其笔记页；所有者显示「站长」标识 |
| 动态取色 | MD3 动态调色板：由种子色生成完整色阶；明暗自动跟随系统；支持手动切换明暗与主色（能力边界见 3.9） |
| 多端布局 | 手机 / 平板 / 桌面三档响应式布局，分别优化 |
| 备案号 | 页脚可配置显示 ICP 备案号（自动链接工信部）与可选公安备案号；留空则不显示 |
| Markdown | v1 仅基础语法（标题、粗斜体、删除线、列表、引用、代码、链接、任务清单、分割线）；不支持原始 HTML、表格、LaTeX、外链图片与 Markdown 图片语法（图片统一由编辑器上传为附件渲染） |
| 图片处理 | 服务端统一转 WebP（q≈80），生成 480 缩略图、1080 中图、≤2048 大图三档变体并提取主色占位；GIF 保留动态原图（配静态缩略图）；无直链，受控路由输出；灯箱放大缩放；懒加载；支持粘贴/拖拽上传 |
| 视觉与动效 | **v1 核心卖点**：MD3 视觉语言（完整色板/字阶/形状/层次）+ 成体系的动效系统（弹性与强调缓动、共享元素转场、列表编排入场、灯箱回弹、主题圆形揭示、FAB 容器变换等，详见 3.11）；60fps 目标 + `prefers-reduced-motion` 降级 |
| 内容分发 | 单条笔记永久链接 `/m/{id}` + 一键复制；RSS/Atom 订阅（仅公开笔记） |
| 费用 | 月费控制在几十元；全部使用虚拟主机本地空间，不引入对象存储或其他付费服务 |

## 2. 目标与非目标

### v1 目标
1. 访客打开链接即可看按时间倒序的公开笔记流（带作者名、日期分组）；注册用户登录后可发布、编辑、删除自己的笔记与图片，并可为每篇笔记选择可见性。
2. 安装向导一步创建站长（owner），站长具备管理后台：站点设置、成员管理、外观默认、备案号、存储设置（默认配额与单人配额覆盖）、内容删除、ZIP 导出。
3. 笔记支持基础 Markdown、图片（粘贴/拖拽/相册；全部存 `data/`（禁止直接访问），按可见性分公开/私有子目录；无直链，经受控媒体路由输出）、标签补全、置顶、搜索、表情反应、永久链接、RSS。
4. 手机、平板、桌面三档布局优化；**MD3 视觉与动效作为核心体验重点**：动态取色、成体系的转场/共享元素/编排/弹性动效、灯箱缩放、长文折叠、图片懒加载与清晰流畅的视觉层次。
5. 完成安全基线：安装向导与初始化安全（安装锁、`data/` 拒绝直接访问、安装后安装通道关闭）、权限与可见性校验（含越权防护）、登录/注册限流、XSS/CSRF/上传校验、私有图与媒体路由鉴权、**拒绝直链与跨站盗链**、每用户本地存储配额与媒体请求频率限制、安全响应头、上传与数据目录隔离。
6. 在香港虚拟主机稳定运行，**在主机流量与 CPU 受限前提下控制图片流量**（变体、缓存、懒加载、限流、可选 X-Sendfile），提供 HTTPS、部署、改密/恢复、备份与部署文档。

### v1 非目标
- 关注/私信/评论/通知/多租户团队空间
- 邮件验证与邮件找回（无发信服务）
- 细分角色（除 owner / user 外不设版主、管理员分级）
- 服务端链接预览抓取（SSRF 风险）
- 图片以外的附件类型（视频、文件）
- S3 / 对象存储、用户自带存储或跨存储迁移（全部使用虚拟主机本地空间）
- 容器化部署与自动发布到生产主机（CI 仅做语法检查、依赖构建与自动化冒烟测试；部署包由用户上传，见 §12）
- 原生 App、实时协作、日历视图、编辑历史
- 回收站、后台统计、PWA、API Token、随机漫游、TOTP、邀请码注册（以上为 v1.5，见 3.13）

## 3. 功能需求

### 3.1 浏览与发现（大部分无需登录）
- 首页时间线：按创建时间倒序；置顶笔记置顶并带标识；滚动到底加载更多（每页约 20 条，服务端分页）。
- 时间线按**日期分组**：今天 / 昨天 / M月D日 / 跨年带年份；分组头部随滚动吸顶（各端一致）。
- 长文折叠：卡片正文超过约 12 行或 600 字时默认折叠，显示「展开全文」；展开/收起带过渡动画。单条详情页始终全文。
- 每条卡片：作者头像（显示名首字，按用户生成稳定色）+ 显示名 + 用户名 + 所有者「站长」标识 + 相对/绝对时间 + 可见性标识（仅登录/仅自己时显示小标签，公开不显示）；Markdown 正文；图片网格（`thumb` 变体 + 主色占位，`loading=lazy`，灯箱按需加载 `medium/full`）；标签；表情反应条；已登录作者本人可见编辑/删除/置顶，所有者可见删除。
- **单条永久链接** `/m/{id}`：独立详情页（笔记全文、图片、反应、作者信息）；卡片提供「复制链接」按钮（复制 `站点地址/m/{id}`，成功 Toast）；详情页对不可见访客返回 404。
- 顶部应用栏：站点名、搜索入口、主题/取色切换、登录/注册或头像菜单（账户设置、后台、退出；发布入口在 FAB / Rail）。
- 点击作者进入 `/u/{username}` 用户主页：该用户对当前访客可见的笔记列表（含 RSS/主页链接）；简介 v1.5。
- 搜索匹配正文、标签、作者用户名/显示名，可与标签筛选组合；搜索与标签筛选结果严格按可见性过滤；无结果展示空状态与清除筛选。
- 「回到顶部」悬浮按钮（滚动超过一屏出现）。
- （v1.5）导航 Rail 增加「发现」：随机漫游 + 那年今日（仅从当前访客可见笔记中抽取）。

### 3.2 注册、登录与账户
- **网页安装向导（取代首次初始化）**：当 `data/config.php` 不存在或数据库里还没有 owner 时，除静态资源与 `/media` 外的任何页面请求都重定向到 `/install`。页面先做**环境自检**：PHP ≥ 8.2；扩展（必需 `pdo_sqlite`、`mbstring`、`fileinfo`、`openssl`，`gd`（含 WebP）或 `imagick` 供后续图片功能，缺失给明确提示）；`data/` 可创建可写；Web 服务器类型（Apache/LiteSpeed 会读 `.htaccess`；若为 Nginx 等不读 `.htaccess` 的服务器，显示「需手动添加的目录拒绝规则片段」警告）。表单字段：站点地址（用当前请求的 scheme+host 预填，可改）、管理员用户名、显示名（可选）、密码 + 确认密码。提交成功后：生成随机 `session_secret` 写入 `data/config.php`（PHP 文件，`<?php return [...]`，直接访问只会被执行不会泄露内容）、创建并初始化数据库全部表、创建 `role=owner` 账号、自动登录、写入 `data/.htaccess`（拒绝全部访问，Apache 用）、跳转首页并 Toast 提示。若已安装（`data/config.php` 存在且已有 owner），`/install` 及其 POST 一律返回 404。**不需要 `.env`、不需要 `SETUP_TOKEN`、不需要命令行。**
- **注册**：当 `registration_open=1` 时开放；用户名 2–20 字符（中英文、数字、下划线、连字符；唯一，不区分大小写）；密码 8–72 字符（建议 10+，不静默截断）并二次确认；按 IP 限流（默认 3 次/小时）；成功后自动登录。页面提示「无邮箱验证，忘记密码请联系站长重置」。
- **密码存储**：优先 `PASSWORD_ARGON2ID`，主机不支持时用 bcrypt；登录成功时用 `password_needs_rehash` 自动升级旧哈希；密码不写入日志、URL 或导出。
- **登录/登出与会话**：用户名 + 密码；错误统一提示；同 IP 连续失败 5 次锁 15 分钟。**使用数据库会话表**（不依赖共享主机 PHP session GC）：登录成功生成新随机会话令牌（≥256-bit）写入 `HttpOnly` + `Secure` + `SameSite=Lax` Cookie（默认 30 天绝对有效期），数据库只存 `sha256(token)` 哈希与 `expires_at`；每请求按哈希查库并校验 `revoked_at` 与用户 `status`/`role`；登出吊销当前会话；修改密码吊销本人其他全部会话；重置密码/禁用/删除用户立即吊销其全部会话。
- **注册开关关闭时**：显示「当前暂停注册」，登录仍可用；所有者可随时在后台重新开启。
- **账户设置**（登录用户）：修改显示名、修改密码（需验证旧密码；改密后轮换当前会话并吊销本人其他全部会话）、查看注册时间与角色；（v1.5）API 令牌管理（生成/吊销，仅展示一次）。
- **用量信息（登录用户）**：账户设置显示本人已用图片空间 / 配额及占比（如「已用 42MB / 200MB」；owner 显示不限），仅展示不可修改；配额由所有者在后台调整；不提供切换存储位置或配置对象存储的入口。
- **强制改密**：所有者后台重置某用户密码后标记 `must_change_password=1`，该用户下次登录必须先改密才能进行其他操作。
- **所有者密码恢复**：站长在 `data/config.php` 的 `recovery_token` 填一串自定的随机口令（≥ 24 位；默认空 = 禁用恢复页）后访问 `/owner/recover`，输入该口令与新密码；成功后旧会话全部失效；README 提醒用后把 `recovery_token` 清空。未填时该页面统一提示不可用。
- **普通用户密码找回**：本人无法自助找回；所有者在后台「成员管理」生成临时密码（仅展示一次），用户登录后按强制改密流程修改。

### 3.3 笔记发布与管理（注册用户）
- 右下角 FAB（移动端/移动窄屏）/ 顶部或 Rail（桌面/平板）：展开编辑器；移动端全屏 bottom sheet，平板/桌面居中对话框。
- 编辑器：写 / 预览两个标签页；正文上限 10,000 字符；任务清单语法；`#标签` 自动解析；**标签自动补全**：输入 `#` 或标签前缀时弹出建议（来自 当前用户可见笔记/本人笔记 的已有标签，去重，键盘上下选择、回车确认）；草稿本地暂存（按用户隔离的 localStorage key），防误关丢失。
- **可见性选择**：编辑器内三选一（公开 / 仅登录 / 仅自己），默认公开，编辑时可改；规则见 3.4。
- **图片添加**：点击选图（手机直接拉起相册）、编辑器内**粘贴剪贴板图片**（Ctrl/Cmd+V）、**拖拽图片到编辑器**三种方式；每条最多 4 张；上传/压缩中显示进度与占位；删除待发布图片可撤销提示。图片作为**附件**保存并在卡片/详情按网格展示，不写入 Markdown 正文。
- **待发布图片生命周期**：上传后图片以 `memo_id=NULL`、记录 `user_id` 的待发布状态落库并计入作者配额；笔记保存时绑定到对应笔记；保存前移除或放弃编辑的待发布图片在 **24 小时后**由清理任务删除文件并释放配额（有 cron 走 cron，无 cron 在请求内节流清理）。
- **存储与配额校验**：上传前预检个人配额（已用 + 本批预估，含全部变体），超额直接拒绝并显示已用/上限；配额用完仍可发纯文字笔记；图片经服务端校验、转码后写入 `data/uploads/` 或 `data/private_uploads/`，不产生任何公开文件直链，不允许浏览器直传外部存储。
- 发布、编辑、删除（二次确认）自己笔记；置顶仅限作者本人作品。
- 保存前若图片上传失败，可重试或移除；发布成功后清空草稿。
- 删除笔记或移除图片时同步删除对应的本地文件（全部尺寸变体）。
- 所有写接口服务端强制鉴权与归属校验：只能操作 `user_id = 当前登录用户` 的笔记；所有者可额外删除任意笔记（不可编辑他人笔记）。
- 作者名、作者头像、用户主页统一读取 users 表，不在笔记中冗余用户名。

### 3.4 笔记可见性与访问控制
- **三种可见性**：
  | 级别 | 谁能看到 | 出现在哪里 |
  |---|---|---|
  | 公开（默认） | 所有人（含未登录） | 时间线、用户主页、搜索、标签筛选、永久链接、RSS、API（v1.5） |
  | 仅登录 | 所有已登录用户 | 登录后的时间线/用户主页/搜索/标签/永久链接；访客不可见 |
  | 仅自己 | 仅作者本人（**所有者也不能查看他人的该级别笔记**） | 仅作者本人登录后的时间线/用户主页/搜索/永久链接 |
- **不可见时的响应**：永久链接、图片、反应接口、编辑页等对不可见者一律返回 **404**（不泄露存在性）；时间线、搜索、标签筛选、用户主页、RSS 严格过滤。
- **作者内容**：笔记卡片对「仅登录 / 仅自己」显示可见性小标签（锁/用户图标 + 文案），公开笔记不显示标签。
- **图片**：公开图存 `data/uploads/`，非公开图存 `data/private_uploads/`（`data/` 位于站点根目录内但被规则拒绝直接访问）；**两者都不存在静态直链**，统一经 `GET /media/{key}/{variant}` 校验可见性与请求来源后输出（公开图 `Cache-Control: private, max-age=31536000, immutable`；非公开图 `private, no-store`）。
  - 所有图片只存主机本地磁盘（不使用外部存储）；每张图记录 `user_id`（作者/配额归属）、`storage_scope`（public/private）、随机 `base_key`、各变体大小与 `memo_id`（待发布时 NULL），读取时按 `storage_scope` 与 `base_key` 查找，不接受前端传入路径。
  - **修改可见性 > 同步迁移图片**：公开 ↔ 非公开切换时，在保存前把该笔记所有图片文件（各尺寸变体）在 `data/uploads/` 与 `data/private_uploads/` 之间移动，并更新 `memo_images.storage_scope`；迁移失败则回滚可见性并提示重试，避免「私密笔记的图片仍留在公开目录」的泄漏。
- **RSS / 导出 / 搜索**：RSS 只含公开笔记；搜索、标签建议不得泄露不可见笔记内容；所有者后台 ZIP 备份包含全部笔记（含非公开，属备份用途，导出文件需妥善保管）。
- 访客访问「仅登录」笔记的 404 页面不提示登录可见，避免通过对比猜出内容存在；若未来需要「登录后查看」引导，只能对明确的公开分享场景开启（v1 不做）。

### 3.5 表情反应（Telegram 风格）
- 反应条显示在笔记（当前访客可见的）底部：缩略表情 + 计数；自己点过的高亮描边。
- 点击「+」展开表情选择器；点选立即生效，计数带弹跳动画。
- 固定 24 个常用表情白名单；只接受白名单值，拒绝任意字符串与超长输入。
- 身份键 `actor_key`：登录用户为 `u:{user_id}`（换设备、清 Cookie 仍跟随账号）；未登录访客为签名 httpOnly Cookie 中的随机访客 ID（1 年）；再次点击同一表情 = 取消。
- **可见性约束**：访客只能对「公开」笔记点反应（且匿名反应开关开启）；登录用户只能对当前可见的笔记（公开 / 仅登录 / 自己的仅自己）点反应；对不可见笔记调用接口返回 404；不可见笔记的计数不返回。
- 防刷：按 IP 限流（默认每分钟 30 次反应操作）；单条笔记最多同时存在 20 种不同表情；超限返回明确提示。
- 所有者可在后台关闭匿名反应：关闭后仅登录用户可点，访客仍能看到公开笔记上的反应计数。

### 3.6 图片、受控媒体路由、流量与配额
- 允许输入：JPEG / PNG / WebP / GIF（不支持 SVG、AVIF 输入）；原始 ≤ 10MB 且受主机 `upload_max_filesize` 限制；支持选图、粘贴、拖拽三种来源（同一管线）。
- 浏览器端优先压缩：长边 ≤ 2048px、WebP、目标 ≤ 1.5MB（GIF 保留原图且 ≤ 5MB）；以 multipart 上传到本站。
- 服务端：`finfo` 魔数校验 MIME；GD 或 Imagick **重编码输出 WebP**（q≈80）并剥离 EXIF 等元数据；生成三档变体：
  - `thumb`：长边 480px（q≈72，时间线/卡片用）
  - `medium`：长边 1080px（q≈78，灯箱初始/单图大卡片用）
  - `full`：长边 ≤ 2048px（q≈80，灯箱放大查看用）
  - GIF 保留动态原图（≤5MB）+ 静态 `thumb`，不生成 `medium/full`；同时提取主色 `dominant_color` 用于加载占位。
- **文件命名**：每张图随机 `base_key`（32 位 hex）；文件存 `{base_key}/{variant}.webp`（GIF 原图 `{base_key}/full.gif`），实际路径仅由数据库解析。
- **存储位置（统一在站点根目录的 `data/` 内，禁止直接访问）**：
  - 公开图：`data/uploads/`；非公开图：`data/private_uploads/`。
  - 不创建、不保留公开可静态访问的 `uploads/`；不向页面输出文件系统路径或静态文件 URL；`data/` 由根目录 `.htaccess` 规则 + 安装向导自动写入的 `data/.htaccess`（拒绝全部）保护（Apache/LiteSpeed 生效）；若为 Nginx 等不读 `.htaccess` 的主机，README 提供需在面板添加的 `location` 拒绝规则片段，安装向导检测到非 Apache 环境时明确警告；目录禁止脚本执行、禁止目录列表。
- **受控媒体路由（唯一图片出口）**：`GET /media/{base_key}/{variant}`（`variant` 白名单 `thumb|medium|full`）。
  - 按 `base_key` 查图与所属笔记，套用 `visibleTo` 校验；不可见统一返回 **404**。
  - **拒绝直链与站外盗链**：仅接受站内页面图片加载上下文——要求 `Sec-Fetch-Dest: image` 且 `Sec-Fetch-Site: same-origin`（不支持 `Sec-Fetch-*` 的旧浏览器回退校验 `Referer` 主机必须等于安装向导保存的站点地址 `app_url`）；地址栏直接打开（`document`）、其他站点 `<img>` 嵌入（`cross-site`）、无来源脚本直接抓取一律 **403**；不提供任何公开直链或静态 URL。
  - 响应头：`Cross-Origin-Resource-Policy: same-origin`、`X-Content-Type-Options: nosniff`、正确 `Content-Type` 与 `Content-Length`。
  - 缓存：公开图 `Cache-Control: private, max-age=31536000, immutable` + 强 `ETag` / `Last-Modified`（支持 304，重复浏览不再消耗主机流量）；非公开图 `Cache-Control: private, no-store`（每次都重新鉴权）。
  - 输出：分块流式读取；如主机支持 Apache `mod_xsendfile` 或 Nginx `X-Accel-Redirect`，鉴权通过后可交给 Web 服务器发送文件（省 CPU，仍需确认内部路径不可直接访问）；默认关闭。
  - **媒体限流**：按 IP 默认 60 次/分钟、600 次/10 分钟（可调），超限返回 429 + `Retry-After`；正常浏览因强缓存基本不触发。
  - **外部直链图片**：Markdown 中的 `http(s)` 外链图片 v1 不渲染为图片（CSP `img-src` 只允许本站），转为文字链接并提示仅支持本站上传图片。
- **省流量/省 CPU 策略**：
  - 时间线与卡片网格只加载 `thumb`；单图大卡片用 `medium`；灯箱先显示 `medium`，用户放大/查看高清时再按需加载 `full`；多图滑动不预加载全部，仅在切换后加载当前图。
  - GIF 在列表只显示静态缩略图，灯箱内点击「播放动图」后才加载原图。
  - 所有图片 `loading="lazy"`、`decoding="async"`，写入宽高 + 主色占位避免布局跳动，加载完成淡入。
- **本地配额**：普通用户默认 **200MB/人**，按该作者**全部变体实际存储字节之和**（`size_bytes + medium_size_bytes + thumb_size_bytes`；GIF 为动态原图 + 静态缩略图）计算，包含待发布图片（`memo_id=NULL`），不含笔记文本；由 `default_user_quota_bytes` 设定；owner 可在成员管理中按用户覆盖或恢复默认；owner 本地使用不受配额限制（受主机磁盘限制）。上传前预检「已用 + 本批预估 ≤ 配额」，超额拒绝并显示已用/上限；并发上传在写入后复核，超出则回滚删除文件；删除笔记/图片立即释放；配额用完仍可发纯文字笔记；待发布图片 24 小时清理后释放。
- **频率限制（所有用户）**：发帖 ≤ 20 条/小时/用户、图片上传 ≤ 40 张/小时/用户（账号 + IP 兜底）；登录/注册/反应限流见 4.2；媒体路由限流见上。单条 ≤ 4 图、单图输入 ≤ 10MB、输出 `full` ≤ 1.5MB 不变。
- 灯箱查看：点击缩略图共享元素放大；双指/滚轮缩放、双击放大、拖拽平移、多图左右切换、Esc/下滑关闭、键盘方向键；所有图片均走 `/media/{key}/{variant}`。
- 存储用量统计：v1 成员管理显示各用户的已用/配额（**全部变体实际字节之和**）与全站图片总占用汇总；v1.5 后台总览加入图片数量与公开/私有分类占用。

### 3.7 预览、管理与导出
- 编辑器预览与正式渲染使用同一套 Markdown 安全管线，避免「预览 OK 发布后不一致」。
- （v1.5）用户自己的草稿箱跨设备同步不做；草稿仅本地。

### 3.8 管理后台（仅所有者）
- 入口 `/admin`，仅 `role=owner` 可进；未登录跳登录，非所有者返回 403 或首页提示。
- **站点设置**：站点名称、副标题/简介、页脚说明文案、ICP 备案号（留空则页脚不显示，显示时链接 `https://beian.miit.gov.cn/`，新窗口 + `noopener`）、公安备案号（可选，同上）、开放注册开关、允许匿名表情开关、允许搜索引擎收录开关（对应 robots meta）。
- **外观设置**：默认主题模式（亮 / 暗 / 跟随系统）、默认种子色（预设 12 色 + 自定义 HEX）、是否允许访客手动切换颜色与主题。
- **存储设置**：普通用户默认本地配额（`default_user_quota_bytes`，默认 200MB）；媒体路由限流阈值（`media_rate_per_min` 默认 60、`media_rate_per_10min` 默认 600，按 IP）；修改即时生效并记入 `admin_logs`；owner 不受配额限制；不提供切换存储位置或对象存储配置。
- **成员管理**：用户列表（ID、用户名、显示名、角色、状态、注册时间、是否需改密、已用图片空间/配额，可按用户名搜索分页）；启用/禁用、重置密码（生成随机临时密码、一次性展示、标记强制改密）、删除普通用户（二次确认，级联删除其笔记、全部图片变体文件、反应）；可调整单人本地配额或恢复默认；禁止操作所有者自身（不可禁用/删除/降级）。
- **内容管理**：可查看笔记总数等简略统计；所有者在**当前可见范围内**（公开、仅登录）可删除任意笔记（二次确认）；他人「仅自己」笔记不在列表展示、不可读也不可删（仅删除该用户账号时级联清理）；后台提供按用户名/关键词的笔记列表入口（简版即可）。
- **全站备份导出（v1）**：`/admin/export` 生成 ZIP 下载：`manifest.json`（元信息）、`notes.json`（全部笔记含可见性/作者/标签/反应统计，**不含密码哈希与任何 token**）、`users_public.json`（公开资料）、`images/`（按笔记分目录的全部图片文件与各变体 + 映射表，从本机 `data/uploads/` 与 `data/private_uploads/` 读取）。入口带二次确认与提示「导出包含非公开笔记与图片，请妥善保管」；`ZipArchive` 可用，大文件流式写临时文件后下载，导出文件不留在 Web 目录内（或生成后即删）。完整还原仍需数据库文件，README 说明。
- **安全**：后台所有 POST 走 CSRF 与 owner 中间件；敏感操作记日志（`admin_logs`）；修改设置后即时生效（settings 表 + 缓存失效）。
- 排除项（v1.5）：后台统计看板、无 Cookie 访问计数、回收站管理、API 令牌管理。

### 3.9 动态取色（MD3 Dynamic Color）
- 以种子色（seed）经 Material Color Utilities 算法生成完整 MD3 色板（primary / secondary / tertiary / error / neutral / neutral-variant 各色阶），输出亮色与暗色两套 CSS 变量；全站组件统一引用 Token。
- 主题来源：访客手动选择（若允许）> 站点后台默认种子色 > 内置默认种子色 `#6750A4`。
- 明暗模式：访客手动（亮/暗/跟随系统）> 后台默认；「跟随系统」监听 `prefers-color-scheme` 实时切换；`<meta name="theme-color">` 随当前主题主色更新。
- 手动换色：预设色板（≥ 12 个）+ 自定义 HEX 选色；保存到 localStorage；提供「恢复站点默认」；切换时按 3.11 播放圆形揭示或交叉淡入，`<meta name="theme-color">` 同步更新。
- **能力边界（必须向用户说明）**：网页**无法读取手机壁纸/系统 Material You 调色板**（属 Android 原生能力），因此「自动跟随系统颜色」实现为：自动跟随系统明暗 + 可选在支持 `AccentColor` 系统色的浏览器上作为种子色实验性来源（不支持则回退默认种子色）；不承诺复刻手机原生 Material You 壁纸取色。

### 3.10 多端响应式布局
| 断点 | 布局 |
|---|---|
| 手机 < 600px | 单列全宽；紧凑顶栏（站点名 + 搜索图标 + 头像/菜单）；底部右侧 FAB；编辑器全屏 bottom sheet；图片网格 2 列；触控目标 ≥ 44px；适配刘海/手势安全区；灯箱手势操作；支持下拉刷新（可选） |
| 平板 600–1023px | 左侧 Navigation Rail（首页/搜索/发布/我的/登录状态）+ 居中内容区 max-width ≈ 720px；编辑器居中 dialog ≈ 640px；触控与键鼠都能用 |
| 桌面 ≥ 1024px | 左侧 Navigation Rail/Drawer + 居中内容区 max-width ≈ 760–800px；编辑器 dialog；悬停/焦点态；键盘快捷键：`N` 新建、`/` 搜索、`Ctrl/Cmd+Enter` 发布、`Esc` 关闭弹层、灯箱方向键；「回到顶部」按钮 |
- 通用：文本随系统字号缩放不破版、横竖屏切换、图片网格自适应、无横向溢出、长用户名/长标签截断或换行规则统一。
- 断点与 Navigation Rail 遵循 MD3 自适应规范。

### 3.11 视觉系统与动效（v1 核心体验，重点交付）
**视觉语言**
- Material Design 3 + Expressive 气质：完整 tone 色板（primary / secondary / tertiary / error / neutral / neutral-variant 与 surface container 层级）、MD3 字阶（display / headline / title / body / label，系统字体本地栈，不引外网字体）、形状阶梯（12 / 16 / 24 / 28px 与全圆 pill）、以 tonal surface + 轻阴影表达 elevation。
- 卡片：大圆角 20–24px、表面色分层、留白与 8dp 网格；图片圆角与卡片一致、网格间距 4–8px；正文行高 1.6–1.7，链接/引用/代码块/任务清单/分割线样式统一。
- 图标：Material Symbols Rounded 本地内联 SVG sprite（无外网请求）；按钮、Chip、输入框、Switch、Menu、Dialog、Snackbar、Navigation Rail、FAB 全套 MD3 组件与状态层（hover / focus / pressed / dragged）。
- 细节：图片主色占位 + 骨架屏 shimmer、空状态/错误状态内联 SVG 插画、统一 Toast/Snackbar、清晰焦点环、暗色对比度 ≥ WCAG AA；日期分组头吸顶有表面色与细分隔线。
- 信息层级：大标题/站点名随滚动收起、日期头 → 作者行 → 正文 → 图片网格 → 反应条 → 操作区，视觉节奏统一。

**动效原则与 Token**
- 缓动：标准 `cubic-bezier(0.2, 0, 0, 1)`；强调/弹性（反应、灯箱、FAB、Bottom Sheet）用 `cubic-bezier(0.34, 1.56, 0.64, 1)` 或 WAAPI spring / CSS `linear()`；加速 `cubic-bezier(0.3, 0, 0.8, 0.15)`、减速 `cubic-bezier(0.05, 0.7, 0.1, 1)`。
- 时长：微交互 100–200ms，标准 250–350ms，容器变换/共享元素 350–600ms；列表编排每项延迟 40ms、最多 8 项（总延迟 ≤ 320ms）；动画必须可被用户操作**随时打断**、不阻塞点击。
- 只动画 `transform` / `opacity` / `filter`（必要时 FLIP 测距后改 transform）；避免布局抖动；长列表 `content-visibility`；真机目标 60fps，滚动中不做重排或大范围模糊。
- `prefers-reduced-motion: reduce`：取消位移/缩放/共享元素/视差，仅保留极短透明度切换或直接切换。

**动效清单（逐项验收）**
1. **首屏与列表编排**：卡片 fade + translateY(14px) + scale(0.98→1)，40ms 阶梯延迟（最多 8 项）；骨架屏（主色/表面块 shimmer）到内容 crossfade；无限滚动新卡片更快编排（≤6 项）。
2. **跨页转场（MPA View Transitions API + 渐进增强）**：进入笔记详情/用户主页时旧页淡出、新页淡入上移；缩略图 → 详情大图、卡片 → 详情卡片做共享元素过渡（`view-transition-name` 唯一分配）；不支持则普通跳转，不硬造 SPA。
3. **顶栏收起**：大标题/站点名随滚动连续缩小并移入紧凑顶栏，表面层级随滚动加深（CSS scroll-driven animation，JS 回退）；搜索框展开为全宽带图标过渡。
4. **FAB → 编辑器容器变换**：FAB 按下缩放/涟漪，展开时由 FAB 位置 morph 成全屏 Bottom Sheet（手机）或居中 Dialog（平板/桌面），图标 + → × 旋转；关闭反向收回；Bottom Sheet 弹性上滑，拖拽下沿跟手且遮罩透明度联动。
5. **编辑器动效**：写/预览标签滑动指示条 + 内容交叉淡入；图片上传占位块缩放进入、进度环、删除收缩淡出；标签建议逐项弹入；文本域自动增高平滑；保存按钮加载态 → 成功态微动。
6. **卡片交互**：桌面悬停轻微抬升（-2px + 阴影）；指针按下水波纹从落点扩散；「展开全文」高度平滑展开/收起（grid `0fr→1fr` 或 FLIP）；置顶图标下落旋转 + 列表 FLIP 重排；复制链接图标形变为对勾 + 轻 Toast；删除卡片收缩淡出 + 后续项 FLIP 补位。
7. **表情反应**：点 `+` 选择器由按钮缩放弹出、表情逐项错峰；选中后表情弹跳、计数数字滚动、胶囊底色扩散；取消反向；选中描边/光晕过渡。
8. **灯箱**：缩略图 → 大图共享元素放大（FLIP / View Transitions），背景遮罩淡入模糊；先 `medium` 后按需淡入 `full` 不闪；双指/双击缩放、拖拽平移跟手；下滑关闭时图片缩放 + 遮罩变透明跟随手指；多图滑动带边界回弹；关闭回到原缩略图（不在视口则收向中心淡出）。
9. **主题与动态取色**：切换种子色/明暗用 View Transitions 圆形揭示（从点击控件位置 `clip-path: circle()` 扩散）或交叉淡入；全站色板、`<meta name="theme-color">`、图片占位色同步过渡；用 `@property` 或双层快照避免硬切。
10. **导航与浮层**：Navigation Rail 选中胶囊在项目间滑动（FLIP/共享元素）；Dialog 0.92→1 缩放 + 淡入；Menu 从锚点缩放展开；Switch 滑块拉伸回弹；Snackbar/Toast 滑入与退场；回到顶部按钮淡入缩放，点击平滑滚动（reduced-motion 直接跳）。
11. **状态反馈**：按钮/列表项 MD3 状态层与水波；表单校验错误提示淡入+轻抖；上传/保存/删除的进度与成功/失败反馈；标签筛选切换用 FLIP 重排过渡（回退淡入）。
12. **无动画场景**：RSS/打印不加载动画脚本；打印样式强制展开全部文本、隐藏 FAB/动画层。

**实现与性能约束**
- 技术：CSS 变量 + Transitions/Animations + WAAPI；可选 Motion One（轻量、本地打包）或自写 FLIP helper；跨文档转场用 View Transitions API；不用重型动画库、不引外部 CDN。
- 涟漪用 Pointer Events 自写；触摸/键盘/鼠标均可完成操作；动画层 `pointer-events: none` 不拦截交互。
- 快捷键（`N` / `/` / `Ctrl+Enter` / `Esc` / 灯箱方向键）与焦点管理协作：Dialog 打开限制焦点、关闭归还，共享元素转场后焦点落到标题。
- 真机/中端手机测试滚动与转场帧率；掉帧时优先减少阴影/模糊与同屏动画数量；`will-change` 只在动画期间添加、结束后移除。

### 3.12 订阅（RSS / Atom，v1）
- `GET /feed.xml`：Atom 1.0；`Content-Type: application/atom+xml; charset=utf-8`；最新 20 条**公开**笔记；`entry` 含标题（正文首行截断或「无标题」）、`content type="html"`（安全渲染后的 HTML，**仅文字，不内嵌图片**：图片以「〔图片〕」占位或省略正文图片），作者显示名/用户名、`updated`、链接 `/m/{id}`；`feed` 带站点标题/副标题/`self` 链接；`Cache-Control: public, max-age=300`；`?tag={tag}` 可选过滤（对公开笔记）。
- 仅公开笔记进入 feed；「仅登录 / 仅自己」绝不出现；不要求登录即可订阅；不引第三方订阅服务。
- **不内嵌图片的原因**：外部阅读器跨站拉取会绕过受控媒体路由防盗链，或直接消耗主机流量；读者点击原文链接查看图片即可。

### 3.13 v1.5 功能清单（已确认要做，排在 v1 之后）
1. **回收站**：`memos.deleted_at` 软删除；作者可在「我的回收站」查看/恢复/彻底删除自己的被删笔记；所有者后台可查看全站回收站（含删除他人内容的记录）并恢复或彻底删除；保留 7 天后自动清理（主机 cron 优先，无 cron 则用带节流的请求内清理）；进回收站期间图片不删，彻底删除时才清理对象。
2. **后台轻量统计**：看板显示用户数（总/活跃）、笔记数（按可见性分类）、图片数与占用、近期登录（最近 10 条）、回收站数量；**无 Cookie 访问计数**：按日 `pv`、`uv`；`uv` 用「每日随机盐 + 哈希(IP+UA)」去重，不存原始 IP、不跨天追踪、不引第三方脚本；日统计保留 90 天；只统计公开前台页面，排除后台与静态资源。
3. **PWA**：`manifest.webmanifest`、图标（192/512/512 maskable）、`display: standalone`；Service Worker 只缓存静态资源（CSS/JS/字体/图标）与离线兜底页，**绝不缓存含私有/登录内容的 HTML 或 API 响应**；离线时编辑器可写，草稿本地保存（已有），联网后可手动/自动重发文本笔记（图片离线队列不做）。
4. **个人 API Token**：账户设置生成随机令牌（只显示一次，库中只存 `sha256` 哈希与前缀），可命名、可吊销、记录 `last_used_at`；`POST /api/v1/memos`（`Authorization: Bearer`）：`content`（Markdown）、可选 `visibility`（默认 public）；权限与限流同账号（默认 60 次/小时/token）；只返回本人笔记数据；改密后默认吊销全部令牌；不提供读取他人或非公开内容的接口；所有请求强制 HTTPS、不记录明文 token。
5. **随机漫游 / 那年今日**：导航新增发现页；随机漫游从当前访客可见笔记随机取 1 条（按钮刷新）；那年今日按「月-日」匹配往年同日可见笔记；空数据显示友好占位。
6. 其它：邀请码注册开关、TOTP 两步验证、ZIP 导入、编辑历史、日历热力图、用户简介。

## 4. 权限矩阵与安全基线（验收项）

### 4.1 权限矩阵

| 能力 | 访客（未登录） | 注册用户 user | 所有者 owner |
|---|---|---|---|
| 浏览「公开」笔记/用户主页/搜索 | ✓ | ✓ | ✓ |
| 浏览「仅登录」笔记 | ✗（404） | ✓ | ✓ |
| 浏览「仅自己」笔记 | ✗（404） | 仅自己的 | 仅自己的（不含他人） |
| RSS 订阅 | ✓（仅公开） | ✓（仅公开） | ✓（仅公开） |
| 匿名表情反应（开关开启时） | 仅公开笔记 | — | — |
| 登录状态表情反应 | — | 仅当前可见笔记 | 仅当前可见笔记 |
| 发布笔记、上传图片、选择可见性 | ✗ | ✓（自己的） | ✓（自己的） |
| 本地存储配额 | — | 默认 200MB/人，可调 | 不限（受主机磁盘限制） |
| 修改默认配额、单人配额，查看全站存储占用 | ✗ | ✗ | ✓ |
| 编辑笔记/置顶 | ✗ | 仅自己的 | 仅自己的 |
| 删除笔记（v1 永久 / v1.5 入回收站） | ✗ | 仅自己的 | 自己的 + 可见范围内他人笔记（不含他人「仅自己」） |
| 查看/修改自己的账户设置 | ✗ | ✓ | ✓ |
| 进入管理后台、改站点/外观设置 | ✗ | ✗ | ✓ |
| 成员管理（禁用/重置密码/删除） | ✗ | ✗ | ✓（不可操作自己） |
| 全站 ZIP 导出（含非公开内容） | ✗ | ✗ | ✓（仅 `/admin/export`） |
| 回收站（v1.5） | ✗ | 仅自己的被删笔记 | 全站被删笔记 |
| 后台统计 / API Token（v1.5） | ✗ | API：仅自己的令牌 | 全部 |

### 4.2 安全基线
- **安装向导安全**：仅在未安装状态可用（`data/config.php` 不存在或库中无 owner）；已安装后 `/install` 及所有安装处理端点一律 404；`config.php` 是 PHP 文件（直接访问只会执行、不输出源码），同时 `data/.htaccess` 拒绝全部访问；安装提交在事务内完成并依赖唯一约束，重复/并发请求只能成功创建一个 owner；任何参数都不能指定 role。**抢注风险**：谁先完成安装谁就是站长，所以上传部署包后应立刻打开站点完成安装，未安装前不要把地址发给别人；若已被抢注，删除整个 `data/` 目录即可回到未安装状态重装（清空全部数据）。
- **权限校验**：所有写接口在服务端用中间件获取当前用户（role 每次从 DB 读取，不信任 Session 中缓存的 role）；每条笔记/图片操作执行归属校验（owner 或 `memo.user_id = current_user.id`），防 IDOR；绝不接收前端传入的 user_id。
- **可见性统一作用域**：封装唯一的 `visibleTo($viewer)` 查询条件（公开；或登录可见公开+仅登录；或作者自己的三档 + 他人公开/仅登录），时间线、搜索、标签筛选、标签补全、用户主页、永久链接、图片、反应、RSS、导出全部复用；禁止在别处手写过滤条件；不可见资源一律返回 404；不可见不返回计数、不暴露在标签建议里。
- **媒体路由、防盗链与图片隔离**：全部图片存 Web 根外 `data/uploads/`（公开）与 `data/private_uploads/`（非公开），**不创建任何公开静态图片目录**；唯一出口 `GET /media/{base_key}/{variant}`，按数据库记录的 `base_key + storage_scope` 解析文件，variant 仅允许 `thumb|medium|full`，绝不接受请求传入路径；先套 `visibleTo`，不可见一律 404；校验站内图片加载上下文（`Sec-Fetch-Dest: image` 且 `Sec-Fetch-Site: same-origin`；无 `Sec-Fetch-*` 时 `Referer` 必须同源），地址栏直接打开（`document`）、跨站嵌入（`cross-site`）、无来源脚本抓取一律 403；响应带 `Cross-Origin-Resource-Policy: same-origin`、`X-Content-Type-Options: nosniff`；公开图 `Cache-Control: private, max-age=31536000, immutable` + 强 `ETag` 支持 304，非公开图 `private, no-store`；按 IP 限制媒体请求（默认 60 次/分钟、600 次/10 分钟，超限 429）；若启用 X-Sendfile/X-Accel-Redirect，必须确认内部路径不可被直接请求。
- **非公开图片隔离**：非公开图只存 `data/private_uploads/`，绝不复制/移动到 `data/uploads/`；改可见性时全部变体（thumb/medium/full 或 GIF）一起迁移，失败必须回滚；删除笔记/图片清理对应全部变体文件；每张图按 `storage_scope` 与 `base_key` 路由，不信任任何前端传入路径或 ID 拼接。
- **本地配额与频率限制**：配额在服务端按图片作者全部变体实际字节之和（`size_bytes + medium_size_bytes + thumb_size_bytes`）实时校验，上传前预检、写入后复核并回滚超额项，前端仅展示绝不作为依据；删除立即释放；发帖 ≤20 条/小时、上传 ≤40 张/小时对所有用户生效，防刷主机 CPU/内存/磁盘/流量与数据库；配额调整与媒体限流阈值调整记入 `admin_logs`。
- **会话**：数据库会话表只存 `sha256(token)`，Cookie 仅存 256-bit 随机令牌（`HttpOnly` + `Secure` + `SameSite=Lax`）；登录/改密创建新令牌并吊销旧令牌；每请求校验 `expires_at`、`revoked_at` 与用户 `status`/`role`；登出吊销当前会话，改密吊销本人其他会话，重置密码/禁用/删除用户吊销该用户全部会话；`session_secret`（`data/config.php`）用于访客 Cookie 等签名，轮换后访客身份重置但不影响登录会话（需全端登出时清空 `sessions` 表）；配置存 `data/config.php`，不进 Git、不在部署包内、由规则拒绝访问。
- **客户端 IP**：默认只取 `REMOTE_ADDR`；仅当 `data/config.php` 配置了 `trusted_proxy` 且请求来自该可信代理时，才解析 `Forwarded` / `X-Forwarded-For` 最右侧可信跳，绝不无条件信任客户端传入头，防止伪造 IP 绕过限流/锁定。
- **登录/注册限流**：登录失败 5 次/IP 锁 15 分钟 + 全站兜底；注册 3 次/IP/小时；防用户名枚举（注册与登录的提示统一措辞，注册占用错误可保留必要提示与限流）。
- **所有者保护**：owner 角色不可通过 UI 删除、禁用或降级；数据库层约束至少保留一名 owner；恢复页需 `data/config.php` 的 `recovery_token`（默认空=禁用，常量时间比较）且限流（如 5 次/小时）；README 强调用后清空该值。
- **普通用户管理**：重置密码生成 ≥ 12 位随机临时密码，只展示一次，标记 `must_change_password=1`；禁用用户后其现有会话在下一次请求即失效（状态每请求校验）。
- **XSS**：Markdown 禁用原始 HTML（CommonMark 安全模式关闭 HTML + HTMLPurifier 白名单）；拒绝 `javascript:` 等危险协议；外链 `rel="noopener noreferrer"`；模板输出全部转义；显示名、站点设置、备案号、标签建议等全部转义（RSS XML 转义与 JSON 正确编码）；避免管理后台存储型 XSS。
- **CSRF**：所有非 GET 请求校验 Session 内随机 Token + Origin/Sec-Fetch-Site 校验；后台与前台共用同一套防护。
- **响应头**：CSP（`default-src 'self'`；`script-src 'self'` + nonce，禁止 `unsafe-inline`/`unsafe-eval`；`style-src 'self' 'unsafe-inline'`——动态色板 CSS 变量与高度动画需要内联样式，模板/用户内容照常转义；图片 `'self' data: blob:`；`frame-ancestors 'none'`；`base-uri 'self'`；`form-action 'self'`）、`X-Content-Type-Options: nosniff`、`Referrer-Policy: strict-origin-when-cross-origin`（同源请求保留 Referer 供媒体路由校验）、`Permissions-Policy`；媒体响应额外 `Cross-Origin-Resource-Policy: same-origin`；HTTPS 强制跳转 + HSTS。
- **上传**：类型白名单 + 魔数校验 + 大小上限 + 像素上限（防解压炸弹，如总像素 ≤ 4000 万）；重编码出 WebP；随机 `base_key` 文件名；文件只允许写入 `data/uploads/` 与 `data/private_uploads/`；`data/` 必须配置 `.htaccess`/Nginx 规则拒绝直接访问并禁止脚本执行（安装向导自动写 `data/.htaccess`，非 Apache 环境给出警告）；禁止目录列表；粘贴/拖拽来源与选图走同一校验管线。
- **数据目录**：`data/`（`config.php`、SQLite、日志、`uploads/`、`private_uploads/`）位于站点根目录内，因此必须依赖拒绝规则保护（根 `.htaccess` 拦截 `data/`、`src/`、`templates/`、`vendor/`、`tests/`、配置文件等 + `data/.htaccess` 全拒；`config.php` 本身是 PHP 文件）；Nginx 主机按 README 配置 `location` 拒绝；`display_errors=Off`，错误日志不落地到公开可访问路径；错误页不泄露堆栈/路径/SQL。
- **ZIP 导出**：仅 owner、二次确认、CSRF；导出文件不留在 Web 根内（或生成后即删）；明确提示含非公开笔记/图片；导出不含密码哈希/token 哈希；全部图片从本机 `data/uploads/` 与 `data/private_uploads/` 打包（含所有变体）；记录 `admin_logs`。
- **RSS**：只读公开笔记；全量转义；不因订阅接口泄露非公开内容；纯文字不内嵌图片，避免外部阅读器绕过媒体路由/防盗链消耗主机流量。
- **隐私提示**：公开笔记与图片所有人可见（页面内可见），页脚/README 提示勿把敏感信息设为公开；默认 `robots: noindex`（可在后台打开收录）；非公开永久链接 `/m/{id}` 返回 404；图片无公开直链，分享请用笔记链接 `/m/{id}`；所有媒体 URL 不可直接打开或粘贴到站外使用。
- **v1.5 追加**：API Token 只存哈希、明文仅显示一次、可吊销、改密吊销；PWA Service Worker 不缓存 HTML/非公开接口数据、登出清理运行时缓存；访问统计不存原始 IP；回收站彻底删除时清理全部关联对象。
- **备份**：README 写明整个 `data/` 目录（`config.php`、SQLite、`uploads/`、`private_uploads/`、日志）的整体备份与恢复步骤；备份文件放到 Web 不可访问的位置并异地留存；无外部对象存储，建议月度备份；恢复后确认 `data/` 仍拒绝直接访问。
- **部署**：部署包与仓库不含 `data/`（无配置、无数据库、无图片）；GitHub 仓库可私有；依赖定期更新。

## 5. 技术方案（建议）

| 层 | 选型 | 说明 |
|---|---|---|
| 运行时 | PHP 8.2+（最低 8.1） | 共享主机原生支持 |
| 框架 | Slim 4 + Twig（SSR） | 轻量；路由、中间件（auth/owner/csrf）；亦可退化为纯 PHP 单入口 |
| 数据库 | PDO + SQLite（WAL）；可切 MySQL | 单文件零配置；备份简单 |
| 图片 | GD（优先）或 Imagick | 输出 WebP 三档变体（480 / 1080 / ≤2048）、主色提取、剥 EXIF、像素上限；输出 `full` q≈80 |
| 存储 | 本地磁盘 `data/uploads/`（公开）、`data/private_uploads/`（私有），位于站点根目录内但由规则拒绝直接访问 | 文件 `{base_key}/{variant}.webp`；无公开静态目录，无对象存储 SDK |
| 媒体输出 | `MediaController` + `GET /media/{base_key}/{variant}` | 可见性鉴权、防直链/防盗链（Sec-Fetch/Referer + CORP）、ETag/304、强缓存、流式输出、可选 X-Sendfile、IP 限流 |
| Markdown | league/commonmark（禁用 HTML）+ HTMLPurifier | 白名单净化；编辑器预览与发布共用 |
| 认证 | 数据库会话（`sessions` 表存 token 哈希）+ `password_hash`（优先 argon2id，回退 bcrypt） | 多用户；`users` 表；中间件注入当前用户；可见性作用域辅助类；不依赖共享主机 PHP session 存储 |
| RSS | 自写 Atom 输出 | `application/atom+xml`；20 条公开笔记；缓存 5 分钟 |
| 导出 | PHP `ZipArchive` | 流式写临时文件后下载，不落 Web 目录 |
| 前端 | 服务端模板 + 原生 JS 模块 + 手写 CSS（MD3 Token） | 无需 SPA；动效用 CSS + WAAPI + View Transitions API（渐进增强），可选轻量 Motion One 本地打包，FLIP 自写；图标内联 SVG |
| 动态取色 | `@material/material-color-utilities`（本地打包，无外网 CDN） | 客户端按种子色生成调色板写入 CSS 变量；首屏内联轻量脚本避免闪烁 |
| 灯箱 | PhotoSwipe 或 Pointer Events 自写 | 缩放/平移/滑动/键盘；懒加载 |
| 限流 | SQLite 计数表 | 登录、注册、反应、发帖（20/时）、上传（40/时）、媒体请求（60/分、600/10分/IP）、后台调整共用 |
| 配置与安装 | 网页安装向导 `/install` → 写 `data/config.php`（`<?php return [...]`）、建库、建 owner | 环境自检（PHP/扩展/`data/` 可写/服务器类型）；已安装后 404；无 `.env`、无命令行 |
| 部署 | 站点根目录直出（根 `index.php` + 根 `.htaccess` 重写/拒绝规则；无 `public/`）；GitHub Actions 产出含 `vendor/` 的部署包 zip，解压到站点根目录即可；SSH 也可 `git pull` + `composer install --no-dev` | 首次访问自动进入安装向导；详见 §12 |
| v1.5 预留 | API 路由组 `/api/v1`；SW 仅缓存静态资源；统计表 | 不提前引入框架 |

**配置（`data/config.php`，安装向导自动生成，仅服务端；无需手工创建 `.env`）**：`app_env`、`app_url`（站点地址，安装时预填可改）、`session_secret`（随机生成 ≥ 64 hex）、`recovery_token`（默认空=禁用恢复页）、`trusted_proxy`（默认空）。不使用对象存储，无 S3 或凭证加密相关配置。部署包与仓库不含任何配置文件。

## 6. 数据模型（SQLite 初稿）

- `users`：id PK、username TEXT UNIQUE COLLATE NOCASE、display_name TEXT、password_hash TEXT、role TEXT CHECK(role IN ('owner','user')) DEFAULT 'user'、status TEXT DEFAULT 'active'、must_change_password INTEGER DEFAULT 0、storage_quota_bytes INTEGER NULL（NULL=用全站默认；owner 忽略）、created_at、updated_at、last_login_at。
- `sessions`：id PK、user_id INTEGER NOT NULL（FK users 级联删除）、token_hash TEXT UNIQUE（sha256，Cookie 明文只存客户端）、created_at、last_seen_at、expires_at（默认 +30 天绝对有效期）、revoked_at NULL；索引 (user_id)、(expires_at)；过期/吊销记录定期清理。
- `memos`：id PK、user_id INTEGER NOT NULL（FK users）、content TEXT NOT NULL、visibility TEXT NOT NULL DEFAULT 'public' CHECK(visibility IN ('public','login','private'))、pinned INTEGER DEFAULT 0、created_at、updated_at、（v1.5）deleted_at DATETIME NULL；索引 (created_at DESC)、（pinned, created_at）、(user_id, created_at)、（visibility, created_at）、（deleted_at）。
- `memo_images`：id、user_id INTEGER NOT NULL（FK users；图片所有者/配额归属）、memo_id INTEGER NULL（FK memos 级联删除；NULL=待发布上传，24 小时后清理）、storage_scope TEXT CHECK(storage_scope IN ('public','private')) DEFAULT 'public'、base_key TEXT UNIQUE（32 位 hex）、mime、width、height、dominant_color TEXT（#RRGGBB 占位色）、size_bytes（full 变体）、medium_size_bytes、thumb_size_bytes、created_at；实际文件路径由 `storage_scope + base_key + variant` 解析生成；索引 (memo_id)、(user_id, created_at)、(storage_scope)、(base_key)。
- `reactions`：id、memo_id FK 级联删除、emoji TEXT、actor_key TEXT、created_at；UNIQUE(memo_id, emoji, actor_key)。
- `settings`：key TEXT PK、value TEXT、updated_at；默认键：site_title、site_subtitle、footer_note、icp_number、police_number、registration_open、allow_anon_reactions、allow_indexing、default_theme、default_seed_color、allow_theme_switch、default_user_quota_bytes（默认 209715200）、media_rate_per_min（默认 60）、media_rate_per_10min（默认 600）。
- `login_attempts`：id、ip、username（可选）、success、created_at；索引 (ip, created_at)。
- `rate_limits`：key PK、window_start、count。
- `admin_logs`：id、user_id、action、detail、ip、created_at。
- `schema_migrations`：version PK、applied_at。
- （v1.5）`api_tokens`：id、user_id FK、name、token_prefix、token_hash UNIQUE、last_used_at、revoked_at、created_at。
- （v1.5）`stats_daily`：date PK、pv INTEGER、uv INTEGER；`stats_uv_hashes`：date、hash（UNIQUE(date, hash)，次日清理）。
- （v1.5）`admin_logs` 复用；用户简介等后续列加迁移。
- 标签：不单独建表，从正文 `#tag` 解析；搜索 `LIKE` 匹配正文/标签/作者显示名/用户名（均套用 visibleTo）。

## 7. 里程碑

### M1 — 安装向导、账号、权限、可见性与发布闭环
站点根目录直出结构（根 `index.php` + 根 `.htaccess`：非文件请求重写入口、拒绝 `data/ src/ templates/ vendor/ tests/` 等敏感路径；**无 `public/`、无 `.env`**）；PHP 骨架与路由/中间件；SQLite 迁移（含 visibility、sessions、memo_images）；**网页安装向导 `/install`**（未安装重定向、环境自检 PHP/扩展/`data/` 可写/服务器类型、表单建 owner、自动生成 `data/config.php` 与 `session_secret`、建库、自动登录、写 `data/.htaccess`、已安装后 404）；注册/登录/登出（数据库会话）/账户设置/改密并吊销其他会话/强制改密；权限矩阵与归属校验；可见性作用域 `visibleTo` 并在时间线/筛选/主页/搜索中生效；永久链接 `/m/{id}` + 复制链接；公开时间线（纯文本，带作者名、日期分组）；发布/编辑/删除/置顶自己的笔记（含可见性选择）；标签解析筛选；部署到香港主机 + 域名 + HTTPS。

**验收**：空目录首次访问自动跳转 `/install`；缺扩展/`data/` 不可写时安装页列出问题并阻止提交；提交后 `data/config.php` 生成（含 `app_url` 与自动生成的 `session_secret`）、`data/.htaccess` 存在、owner 自动登录；再次访问 `/install`（GET/POST）为 404；删除整个 `data/` 后重新回到安装页；安装完成后注册的第二个账号为 user；user 无法删除/编辑他人笔记、无法进入 /admin；访客访问「仅登录」「仅自己」笔记的永久链接均 404，未登录时间线/搜索看不到；owner 访问他人「仅自己」也是 404；公开时间线显示作者名并按日期分组；复制链接可用；改名后作者名同步更新；直接访问 `/data/app.sqlite`、`/src/*`、`/templates/*`、`/vendor/*` 拿不到内容（403/404；`config.php` 执行后为空）；登录后 30 天内重启浏览器仍保持（DB 会话）；改密后本人其他设备会话立即失效；被禁用或被重置密码用户的旧会话立即失效。

### M2 — 内容、图片（受控媒体路由）、流量控制、RSS 与搜索
安全 CommonMark 渲染（预览与发布共用）；编辑器标签自动补全；图片选图/粘贴/拖拽上传 + 前端压缩；服务端 WebP 三档变体（thumb/medium/full）+ 主色占位 + 缩略图；图片全部存 `data/uploads/` 与 `data/private_uploads/`（`data/` 拒绝直接访问）；**受控媒体路由 `/media/{base_key}/{variant}`**（可见性 404、拒绝直链/防盗链、CORP、ETag/304、强缓存、IP 限流、流式输出 + 可选 X-Sendfile）；**普通用户个人配额（全部变体字节，默认 200MB，上传前预检与写入后复核）**；发帖/上传频率限制；待发布图片绑定与 24 小时清理；改可见性迁移全部图片变体；灯箱（共享元素、缩放/切换/下滑关闭、medium→full 按需加载）；GIF 点击播放；图片懒加载；长文折叠与展开；搜索；用户主页 `/u/{username}`；RSS `/feed.xml`（纯文字，不内嵌图片）；骨架/空状态。

**验收**：基础语法与 4 图笔记正常展示；XSS 用例（`<script>`、`javascript:`、事件属性、畸形 HTML、显示名注入、RSS 注入）全部不生效；灯箱手机/桌面可用；页面内图片经 `/media/...` 正常显示且三个变体按需加载；**站外 `<img>` 嵌入、地址栏直接打开图片 URL、无来源脚本直接请求均被拒（403/CORP 拦截）；访问 `/uploads/` 等静态目录不存在（404）；浏览器重复浏览命中强缓存/304；超过媒体限流的请求返回 429**；普通用户图片计入本人配额（三变体总和），超额上传被拒且纯文字仍可发；删除图片/笔记后配额立即释放且本地文件被删除；未发布的待发布图片 24 小时后被清理并释放配额；非公开笔记图片未登录访问 `/media/...` 返回 404；公开↔私密切换后全部变体随目录迁移且失败回滚；上传频率限制生效；粘贴/拖拽上传与选图同管线；CSP 无外部图片域名，Markdown 外链图片不显示；RSS 仅含公开笔记、无内嵌图片且 `Content-Type` 正确；搜索命中正文与标签且不泄露不可见内容。

### M3 — 表情反应、管理后台与导出
公开/登录/私有三档下的表情反应（访客仅公开；登录按可见性）；匿名+登录反应限流、白名单、计数、切换；后台：站点设置、备案号、开关项、外观默认、**存储设置（默认用户配额）**、成员管理（禁用/启用/重置密码/删除、**显示每人已用/配额、单人配额覆盖**）、删除任意笔记（前台/后台）、笔记简版列表；`/owner/recover` 恢复流程；全站 ZIP 导出 `/admin/export`；后台操作日志。

**验收**：无痕与登录用户反应隔离且计数正确；关闭匿名反应后访客接口被拒；对不可见笔记点反应返回 404；后台修改站点名/备案号即时反映到页脚；被禁用用户旧会话失效；普通用户重置密码后首次登录被强制改密；调整默认配额/单人配额即时生效且不可通过前端绕过；删除用户级联删除其笔记、本地图片文件与反应；非 owner 访问 /admin 与 /admin/export 被拒；owner 不能被删除/禁用；导出 ZIP 结构完整（notes.json/images 映射/manifest）且不含密码哈希，临时文件不留在 Web 目录；owner 无法查看他人仅自己笔记，且后台列表不展示、不能删除，仅可在删除该用户账号时级联清理。

### M4 — 视觉系统、动态取色、动效与多端（v1 重点）
MD3 完整色板与字阶/形状/层次 Token；组件全套视觉与状态层；图标内联 SVG；**按 3.11 动效清单逐项实现**：首屏/列表编排、跨页 View Transitions 与共享元素转场、滚动顶栏收起、FAB → Bottom Sheet/Dialog 容器变换、编辑器切换与上传动效、卡片悬停/涟漪/展开/置顶/删除 FLIP、表情反应弹跳与计数滚动、灯箱共享元素与手势回弹、主题色圆形揭示/交叉淡入、Navigation Rail 指示胶囊、Dialog/Menu/Switch/Snackbar/回到顶部动效、标签筛选重排；`prefers-reduced-motion` 全量降级；动态取色 + 明暗/跟随系统 + 手动换色；手机 / 平板 / 桌面三档布局与 Navigation Rail、键盘快捷键与焦点管理；骨架屏、空状态、错误状态。

**验收**：三档视口布局可用无溢出；换种子色全站色板联动且刷新不闪，切换带圆形揭示/平滑过渡；系统深浅色跟随；**3.11 清单逐项演示通过；动画不阻塞点击且可被用户操作打断；`prefers-reduced-motion` 下取消位移/缩放/共享元素；快捷键与 Dialog 焦点管理可用；中端手机真机滚动/转场无明显掉帧；无外网字体/图标/动画 CDN 请求**。

### M5 — 安全加固、流量/性能验收与上线文档
安全响应头/CSP/Referrer-Policy/CORP；`data/` 与目录访问规则；上传/媒体路由/配额/导出安全复核；媒体限流与配额调整记录日志；备份范围与恢复演练；README（部署、初始化、改密恢复、备份恢复 `data/`、受控媒体路由与防直链说明、RSS 纯文字说明、流量控制与配额、备案号）；主机面板配置（PHP 扩展、HTTPS、目录规则、可选 X-Sendfile）。

**验收**：CSP 无违规（`script-src` 无 `unsafe-inline`/`unsafe-eval`，`style-src` 允许内联以支持动态色板/高度动画）；`data/` 与 `data/uploads/` 无法从浏览器直接访问；直链/跨站/批量抓取媒体请求被拒或限流；公开图强缓存、私有图 no-store；改密/禁用/重置/所有者保护流程通过；未配置 `trusted_proxy` 时伪造 `X-Forwarded-For` 无法绕过限流；备份恢复后图片与笔记完整；文档覆盖部署、恢复与容量/流量监控。

### v1.5 候选（已确认要做，见 3.13）
回收站（软删除 7 天）；后台统计 + 无 Cookie 访问计数；PWA + 离线草稿；个人 API Token（`POST /api/v1/memos`）；随机漫游 / 那年今日；邀请码注册；TOTP；ZIP 导入；编辑历史；日历热力图；用户简介。

## 8. 主机选购/开通核对清单

- [ ] PHP ≥ 8.2（至少 8.1），可切换版本；`memory_limit` ≥ 128MB、`max_execution_time` ≥ 30s（或可调，2048px 多档转码需要）
- [ ] 扩展：`pdo_sqlite`（或 `pdo_mysql`）、`gd`（含 WebP，或 `imagick`）、`mbstring`、`fileinfo`、`openssl`、`zip`（导出需要）
- [ ] 磁盘 ≥ 3–6GB（三档变体后占用约为原图 1.3–1.5 倍；普通用户默认配额 200MB/人按变体字节计，另留备份空间；可升级更佳）
- [ ] **月流量足够且可升级**（建议起点 ≥ 30GB，确认超量是限速/停机/按量计费；全部图片流量由主机承担，无对象存储分流）
- [ ] Web 服务器：Apache（`.htaccess`）或 Nginx（可配目录拒绝规则）；**不使用主机自带防盗链，防直链由应用层完成**
- [ ] 免费 Let's Encrypt SSL 自动续期 + 强制 HTTPS
- [ ] 可绑定自有未备案域名；免费子域名可用
- [ ] `upload_max_filesize` ≥ 10MB、`post_max_size` ≥ 16MB（可调更佳）
- [ ] **站点根目录就是上传目录**（域名指向的目录，如 `public_html`），部署包解压进去即可，**无需修改文档根目录、无需新建 `.env`**；根目录 PHP 能创建/写入 `data/`（或面板可手动建目录并设可写）
- [ ] Web 服务器：**推荐 Apache / LiteSpeed**（读 `.htaccess`，可自动拦截 `data/`、`src/`、`templates/`、`vendor/` 等目录）；若为 Nginx 等不读 `.htaccess` 的服务器，面板需能添加 `location` 拒绝规则（README 提供片段；安装向导会检测并警告）
- [ ] 支持 PHP 流式输出文件（`readfile`/`fpassthru` 不被禁用）；支持 `mod_xsendfile` / `X-Accel-Redirect` 可选
- [ ] 若使用 CDN：**v1 不接入 CDN**（动态受控媒体路由需保留同源与鉴权；如后续接入仅可缓存静态 CSS/JS/字体）
- [ ] SSH / Composer 可选；没有也不影响：使用 GitHub Actions 产出的含 `vendor/` 部署包上传（见 §12）
- [ ] 支持主机 cron 可选（v1.5 回收站清理、统计清理更稳）
- [ ] 定期备份/快照（可选）
- [ ] 香港/亚太线路，避免超低价严重超售；确认可随时升级磁盘、CPU 与月流量方案；有流量/带宽使用监控或告警更佳

## 9. 待确认默认值（不回复即按此执行）
1. 表情白名单固定 24 个常用表情，v1 不做自定义添加。
2. 每条笔记最多 4 张图；三档变体 `thumb` 480px / `medium` 1080px / `full` ≤2048px，输出 WebP；`full` 单张 ≤ 1.5MB；GIF 保留动态原图 ≤ 5MB + 静态缩略图。
3. 默认 `robots: noindex`（后台可开收录）。
4. 时间：相对时间为主，悬停/点开显示绝对时间；按浏览器时区；时间线按日分组（今天/昨天/M月D日/跨年带年份）。
5. v1 删除即时生效（二次确认后永久删除并清理图片）；v1.5 起改为回收站保留 7 天。
6. 主题偏好存 localStorage；种子色默认 `#6750A4`；预设 12 色；默认允许访客手动换色与明暗。
7. **没有 `.env`、没有 `SETUP_TOKEN`**：部署包解压到站点根目录后，首次访问自动进入 `/install` 网页安装向导（站点地址预填当前地址可改、管理员用户名、显示名可选、密码两次）；提交即自动生成 `data/config.php`（含随机 `session_secret`）、建库、建 owner 并登录；完成后默认**开放注册**（owner 可后台一键关闭）；被抢注时删除 `data/` 目录即可重装。
8. 用户名 2–20 字符唯一（不分大小写）；密码 8–72 字符；优先 argon2id、回退 bcrypt；普通用户密码只能由 owner 后台重置。
9. 所有者忘记密码：在 `data/config.php` 的 `recovery_token` 填 ≥ 24 位自定口令 → `/owner/recover` 重置；用后清空该值（默认空 = 禁用恢复页）。
10. **全部图片存主机本地且无直链**：公开 `data/uploads/`、非公开 `data/private_uploads/`（均在 `data/` 内，由规则拒绝直接访问）；不创建公开 `uploads/`；唯一出口 `/media/{base_key}/{variant}`；删除笔记/图片立即删全部变体文件，公开↔非公开切换时迁移全部变体并更新 `storage_scope`。
11. 笔记卡片显示作者显示名 + 用户名；所有者带「站长」标识。
12. 匿名反应默认开启（owner 可关）；登录用户反应按账号计，匿名按 Cookie 访客 ID 计。
13. 新笔记默认可见性「公开」；不可见资源（含图片）一律返回 404。
14. 长文折叠阈值：卡片正文超过约 12 行或 600 字折叠。
15. RSS 取最新 20 条公开笔记，缓存 300 秒；`/feed.xml`；**纯文字不内嵌图片**；Markdown 外链图片不渲染为图片。
16. 动画默认 Token 见 3.11：微交互 100–200ms、标准 250–350ms、共享元素 350–600ms；列表编排 40ms × 最多 8 项；种子色/明暗切换用圆形揭示或交叉淡入；`prefers-reduced-motion` 全量降级。
17. 备份 ZIP 导出仅 owner；含非公开笔记与全部图片变体，不含密码/token 哈希。
18. （v1.5）回收站保留 7 天；统计日数据保留 90 天；匿名访问 UV 哈希次日清理；API token 默认 60 次/小时。
19. 全部图片只存虚拟主机本地磁盘（公开 `data/uploads/`、非公开 `data/private_uploads/`）；后台不提供存储位置切换或对象存储配置。
20. 普通用户本地图片配额默认 **200MB/人**，按**全部变体实际存储字节**（full + medium + thumb，GIF 为原图 + 缩略图）计；owner 可在后台改默认值或按用户覆盖；owner 本地使用不限（受主机磁盘限制）；登录用户可在账户设置查看本人已用/配额。
21. 频率限制对所有用户生效：发帖 ≤20 条/小时/用户、上传 ≤40 张/小时/用户；媒体请求 ≤60 次/分钟/IP、≤600 次/10 分钟/IP（可调，超限 429）；单条 ≤4 图、单图输入 ≤10MB、输出 `full` ≤1.5MB 不变。
22. 删除笔记/图片立即删除对应本地文件（全部变体）并释放配额；修改可见性时全部变体在公开/私有目录间迁移，失败回滚可见性。
23. **无直链/防盗链默认严格**：媒体路由只接受同源图片加载上下文（`Sec-Fetch-Dest: image` + `Sec-Fetch-Site: same-origin`；旧浏览器校验同源 `Referer`）；地址栏直接打开、跨站嵌入、无来源脚本请求一律 403；`Cross-Origin-Resource-Policy: same-origin`；公开图 `private, max-age=31536000, immutable` + ETag/304，非公开图 `private, no-store`。
24. 图片加载策略：列表卡片用 `thumb`，单图大卡片/灯箱初始用 `medium`，灯箱放大时才按需加载 `full`；GIF 列表只显示静态缩略图，灯箱点击播放后才加载原图；不预加载全部图片。
25. 备份范围固定为整个 `data/` 目录（`config.php`、SQLite、`uploads/`、`private_uploads/`、日志等），整体备份、整体恢复；备份文件不得放在 Web 可访问位置。
26. 配额、媒体限流阈值调整与后台关键操作记入 `admin_logs`。
27. 动效为 v1 核心验收项：3.11 清单逐项实现并在 M4/M5 验收（不能以「后续再补动画」跳过）。
28. 会话存数据库 `sessions` 表（只存 token 哈希），有效期 30 天绝对过期；改密吊销本人其他会话；重置密码/禁用/删除用户吊销其全部会话；登录 30 天内免重新登录。
29. 待发布图片（`memo_id=NULL`）保留 24 小时后清理文件并释放配额；计入作者配额；保存笔记时绑定；清理任务在主机 cron 可用时走 cron，否则请求内节流执行。
30. **部署形态**：部署包 `memos-site-deploy.zip` 直接解压到站点根目录（域名指向的目录，如 `public_html`）；根目录即入口（`index.php` + `.htaccess` + `assets/`），应用代码在 `src/`、`templates/`、`vendor/`，运行数据全部在 `data/`；**无 `public/` 子目录、无 `.env`、无 `.env.example`**；仓库与部署包均不含 `data/`。
31. 安装向导字段默认：站点地址按当前请求地址预填；管理员用户名沿用注册规则（2–20 字符）；显示名留空则用用户名；密码 8–72 字符；成功后不再要求额外的初始化步骤。

## 10. 已知边界与风险
- **安装向导与抢注**：安装向导没有口令保护，意味着「谁先完成安装，谁就是站长」。上传部署包后请立刻打开站点完成安装，未安装前不要把域名发给别人；若发现被抢注，删除整个 `data/` 目录即可回到未安装状态重装（已有内容会一并清空）。
- **站点根目录直出与 `data/` 保护**：不再要求把站点根指向 `public/`，`data/`（配置、数据库、图片）位于站点根目录内，其安全性依赖拒绝规则：Apache/LiteSpeed 主机由根 `.htaccess` + 安装向导写入的 `data/.htaccess` 兜底；Nginx 等不读 `.htaccess` 的主机必须由站长按 README 片段手动添加 `location` 拒绝规则（安装向导检测到非 Apache 时明确警告）。`config.php` 是 PHP 文件，直接访问只会执行、不泄露源码；但 `data/app.sqlite` 与图片文件在无拒绝规则时可被直接下载，因此 Nginx 主机务必配置规则。
- **可见性复杂度**：三档可见性会渗透到所有查询、图片、RSS、搜索、标签建议、后续 API；必须统一走 `visibleTo` 作用域并专项测试越权（这是本版最大回归风险）。
- **受控媒体路由与兼容性**：拒绝直链依赖 `Sec-Fetch-*` / `Referer` 与 CORP，现代浏览器正常；极旧浏览器或剥离请求头的 App 内置 WebView 可能被误拒（回退为同源 `Referer` 校验）；第三方阅读器无法内嵌图片（RSS 纯文字）、「在新标签页打开图片/复制图片地址」失效，均为预期行为。若启用 X-Sendfile/X-Accel-Redirect，必须验证内部路径不可直接请求。
- **主机流量与 CPU**：所有图片（公开与私有）都经由 PHP 媒体路由输出，首次浏览会消耗 PHP CPU、内存、IO 与月流量；靠单图三变体、懒加载、GIF 点击播放、公开图强缓存/304、媒体限流缓解；共享主机 CPU 与带宽有限，访问量增大时可能变慢或触发 429，需要升级主机；v1 不引入对象存储/CDN（会破坏无直链约束），如日后流量压力大可再评估。
- **主机磁盘是硬上限**：三档变体使实际存储约为原图 1.3–1.5 倍；配额按全部变体字节计算；owner 不受配额需自行查看全站占用；删除/迁移失败的孤儿文件需清理；开放注册下恶意用户可批量注册消耗配额，靠 IP 限流 + 关闭注册 + 禁用/删除用户兜底。
- **待发布图片与过期会话清理**：两者依赖主机 cron 或请求内节流清理；长期无请求时残留会延迟释放磁盘/会话；无 cron 的主机需在 README 说明影响。待发布图片计入作者配额，清理后释放。
- **所有者内容管理边界**：所有者不能读取或删除他人「仅自己」笔记（删除用户账号时级联清理）；这符合隐私设计，但也意味着无法对他人私密内容做人工审核（私密内容对其他访客不可见）。
- **备份与导出责任**：整个 `data/`（`config.php`、SQLite、`uploads/`、`private_uploads/`、日志）需一起备份、一起恢复，且包含非公开图片与密钥配置，备份必须放在 Web 不可访问处并妥善保管；共享主机不保证快照，建议月度备份；ZIP 导出同样含非公开内容。
- **动画与性能**：View Transitions、scroll-driven、`@property`、Sec-Fetch 等特性存在浏览器差异，均需渐进增强与降级；低端手机可能掉帧，需遵守 3.11 的 transform/opacity 限制、减少同屏模糊与阴影、支持 `prefers-reduced-motion`；共享元素转场与灯箱手势是回归重点，必须真机验证且动画不阻塞点击。
- **动画验收主观性**：动效好坏带主观判断，3.11 已把项目逐条列出作为验收清单；实施时以「逐项可演示 + 流畅不卡顿 + 可打断」为准，而非追求无限堆叠特效。
- **注册滥用**：开放注册且无邮箱验证，任何人都可注册并公开发布；靠 IP 限流 + 后台关闭注册 + owner 删除/禁用兜底；若要更强需邀请码或验证码（v1.5）。
- **普通用户无法自助找回密码**：无邮件服务，只能由 owner 后台重置。
- **动态取色**：浏览器拿不到手机壁纸/系统主题调色板，仅能做到种子色生成 + 自动明暗跟随；见 3.9。
- **备案号**：仅为页脚展示配置项；未备案域名留空即可，系统不校验号码真实性。
- **v1.5 预留风险**：API Token 泄露、SW 缓存误缓存私密页（不得缓存 `/media` 与私有 HTML）、回收站保留期内图片仍占用主机磁盘——实现时按 4.2 约束验收。

## 11. 变更记录

- **v1.0（2026-12-17）**：**部署体验大简化（按用户反馈重做 M1）**——① 去掉 `public/` 文档根要求：部署包直接解压到站点根目录（如 `public_html`），根目录直出（根 `index.php` + 根 `.htaccess` 重写/拒绝规则 + `assets/`），`data/`（配置、SQLite、图片）位于站点根内但由 `.htaccess` / Nginx 规则拒绝直接访问（安装向导自动写 `data/.htaccess`，非 Apache 环境警告）；② **去掉 `.env` 与 `.env.example`**：改由安装向导生成 `data/config.php`（PHP 返回数组，自动生成 `session_secret`）保存 `app_url`、`session_secret`、`recovery_token`、`trusted_proxy`；③ **去掉 `SETUP_TOKEN`**：首次访问任何页面自动进入网页安装向导 `/install`（环境自检 PHP/扩展/`data/` 可写/服务器类型 → 填站点地址、管理员用户名/显示名/密码 → 自动写配置、建库、建 owner、自动登录、跳首页）；安装完成后 `/install` 一律 404；被抢注时删除整个 `data/` 目录重装；owner 由安装向导创建，不是首个注册者；④ 所有者找回密码改为在 `data/config.php` 填 `recovery_token`；⑤ 同步重写 §1 决策表、§2 目标、3.1/3.2/3.4/3.6、§4.2 安全基线（安装向导安全、配置、数据目录、上传、备份、部署）、§5 技术方案（配置与安装行、部署行、配置说明）、§7 M1 验收、§8 主机清单（推荐 Apache/LiteSpeed，站点根直出、`data/` 可写）、§9 默认值（新增 30、31）、§10 风险与 §12 执行交接；**旧 M1 实现（v0.8 方案）作废重做**，历史条目保留仅作记录。
- **v0.9（2026-12-17）**：开发与验证方式调整——本地仅需 Git，**不要求本地 PHP / Composer**，也不以 `php -S` 本地验收；改为「GitHub Actions 自动化检验（PHP 8.3、`php -l`、`composer install --no-dev`、内置服务器 HTTP 级验收测试）+ 虚拟主机实测（主机手测清单）」两层验证；依赖默认由 Actions 产出含 `vendor/` 的部署包（主分支不提交 `vendor/`），主机无 SSH 也可用面板/FTP 部署；明确运行不依赖命令行（首次请求自动建表/迁移）、`.env` 由面板编辑；非目标改为「容器化部署与自动发布到生产主机」；同步更新技术方案部署行、§8 主机清单、§12 执行交接（开发方式、依赖与部署包、仓库约定、报告格式、开头指令）。
- **v0.8（2026-12-17）**：执行前一致性与可行性修订——Markdown 明确不支持图片语法（图片作为附件）；修正配额/图片记录表述（`user_id`、全部变体字节、待发布图片 24 小时清理）；登录改为**数据库会话**（新增 `sessions` 表、密码 8–72 字符、优先 argon2id 回退 bcrypt、改密吊销其他会话、重置/禁用/删除吊销全部会话）；明确所有者仅可删除可见范围内他人笔记（他人「仅自己」不可读不可删）；CSP 明确 `style-src 'self' 'unsafe-inline'`、`script-src` 禁 `unsafe-inline`/`unsafe-eval`，补 `base-uri`/`form-action`；新增客户端 IP 仅信任 `TRUSTED_PROXY`；同步数据模型、里程碑验收、默认值、风险；新增「12. 执行交接说明」。
- **v0.7（2026-12-17）**：**取消图片直链**——全部图片移入 Web 根外 `data/uploads/` / `data/private_uploads/`，不保留公开静态 `uploads/`；新增受控媒体路由 `/media/{base_key}/{variant}`（可见性 404、Sec-Fetch/Referer 防直链与防盗链、CORP、ETag/304、公开强缓存/私有 no-store、IP 限流、可选 X-Sendfile）；新增 WebP 三档变体（480/1080/≤2048）+ 主色占位，GIF 点击播放，灯箱 medium→full 按需加载；RSS 改纯文字不内嵌图片，Markdown 外链图片不渲染；配额改为按全部变体字节；备份合并为 `data/` 单目录；**大幅扩充 3.11 视觉系统与动效规格（12 类动效清单、缓动/时长 Token、性能与降级约束）**；M4 聚焦视觉/动效/多端，新增 M5 安全加固与流量/上线验收；同步更新主点击数、非目标、方案表、数据模型、主机清单、默认值与风险。
- **v0.6（2026-12-17，备份/存储细节已被 v0.7 取代）**：**取消 S3 与用户自带 S3**，全部图片统一存虚拟主机本地磁盘（公开 `uploads/`、非公开 `data/private_uploads/`）；保留每用户本地配额（默认 200MB，owner 可调，owner 不限）与发帖/上传频率限制；移除 `CREDENTIALS_KEY`、`user_storage_settings`、`storage_owner`/`storage_driver` 与全部 S3 环境变量；CSP 图片源恢复为 `'self' data: blob:`；精简账户/后台存储设置、成员管理、导出、里程碑与主机清单；备份范围固定为 `data/` + `uploads/`。
- **v0.5（2026-12-17，已被 v0.6 取代）**：存储按用户隔离方案——owner 的 `.env` 存储仅 owner 自己使用；普通用户默认本地并受配额；普通用户可配置自带 S3（加密凭证、白名单与连接测试）；新增发帖/上传频率限制；同步更新账户设置、发布校验、后台存储/成员管理、导出、安全基线、数据模型、里程碑与风险。
- **v0.4（2026-12-17）**：并入用户选取的实用功能——编辑器粘贴/拖拽/相册上传、时间线日期分组、标签自动补全、图片懒加载、单条永久链接+复制、RSS/Atom、长文折叠+回到顶部（v1）；**笔记三档可见性**（公开/仅登录/仅自己）及公开/私有图片分域存储与迁移（v1）；全站 ZIP 导出提前到 v1；回收站、后台统计+无 Cookie 计数、PWA、个人 API Token、随机漫游/那年今日列入 v1.5（已确认）；「点赞/收藏」不单独做（用 ⭐ 表情替代）。权限矩阵、安全基线、数据模型、里程碑同步更新。
- **v0.3（2026-12-17）**：单管理员 → 多用户 + 开放注册 + 首位注册者为 owner；新增 SETUP_TOKEN 初始化与 OWNER_RECOVERY_TOKEN 找回；笔记增加作者与用户主页；新增管理后台与权限矩阵；新增 S3 兼容存储驱动；新增 MD3 动态取色与手动换色；新增手机/平板/桌面三档布局；新增页脚备案号配置；里程碑改为 M1–M4。
- **v0.2（2026-12-17）**：放弃 Vercel，改为香港 PHP 虚拟主机；SQLite 取代 Neon；本地 uploads 取代 Blob；技术栈改为 PHP 8.2 + Slim 4 + Twig。
- **v0.1（2026-12-17）**：首版需求确认（Vercel + Next.js 方案）。

## 12. 执行交接说明（给新会话）

- **唯一需求来源**：本文件（SPEC.md v1.0）。开始前完整阅读第 1–12 节；本文件与聊天记忆/旧摘要冲突时以本文件为准。
- **工作区与旧实现**：本文件所在目录 `C:/Users/Linyumoe/WorkBuddy/2026-12-17-19-26-06/`。**旧实现**在 `C:/Users/Linyumoe/WorkBuddy/2026-12-17-21-19-06/`（按 v0.8 方案：`public/` 文档根 + `.env` + `SETUP_TOKEN`，并发布过 `v0.1-m1`），**只可参考代码，不可沿用其目录结构与配置/安装方式**；本版 v1.0 要求在新工作区/新仓库重做（或彻底重构旧仓库）：站点根目录直出（根 `index.php` + 根 `.htaccess` + `assets/`，无 `public/`）、无 `.env`、无 `SETUP_TOKEN`、带网页安装向导 `/install`。
- **开发与验证方式（v0.9 起）**：本地只需 **Git**（Windows，已确认 Git 2.55 可用；**不要求本地安装 PHP / Composer**，也不以 `php -S` 本地验收）。验证拆成两层：
  1. **自动化检验（GitHub Actions，每次 push / PR 触发）**：`.github/workflows/ci.yml` 使用 PHP 8.3 + 扩展 `pdo_sqlite`、`gd`（含 WebP）、`mbstring`、`fileinfo`、`openssl`、`zip`；执行 `php -l` 全量语法检查、`composer validate --strict`、`composer install --no-dev`，再起内置服务器（`php -S 127.0.0.1 -t .`，站点根即项目根）运行 `tests/` 下的 HTTP 级自动化验收测试（每个里程碑「验收」条目尽量落成可重复执行的用例，含安装向导流程：空目录 → `/install` → 建 owner → `/install` 404）。任一失败即视为未通过，不进入部署。
  2. **虚拟主机实测（用户执行）**：用发布部署包在真实主机上检查页面、动效、真机与主机扩展/权限环境；每个里程碑随报告附一份「主机手测清单」（步骤 + 期望结果），由用户确认。由于不再有 `public/`，主机的 `data/` 是否拒绝访问（Apache `.htaccess` 或 Nginx 规则）是每次实测的重点。
- **依赖与部署包（无本地 PHP 时的默认方案）**：主分支只提交源码与 `composer.json` / `composer.lock`，**不提交 `vendor/`**；发布时打 tag 或手动触发 release workflow，Actions 产出**含 `vendor/` 的部署包 zip（不含 `data/`，也不含任何配置文件）**；用户**解压到虚拟主机站点根目录（如 `public_html`）即可**，不改文档根、不建 `.env`，然后打开站点按安装向导填写即可完成初始化。若主机支持 SSH + Composer，也可 `git pull && composer install --no-dev`（README 两种都写，默认前者）。v1 不自动发布到生产主机。
- **运行不依赖命令行与手工配置文件**：建表/迁移与 `data/config.php` 生成全部由 `/install` 网页安装向导完成；清理任务有 cron 走 cron、无 cron 走请求内节流。
- **主机与域名现状**：用户尚未提供主机商、面板类型、PHP 版本与扩展、域名、SSL 绑定方式、SSH/FTP 凭据。**不要在聊天中索要或写入明文密码**；代码与 CI 可先行，部署与主机实测等用户提供主机信息后进行并写入 README；部署包与仓库均不含 `data/` 与配置文件（配置在站点上由安装向导生成）。若主机就绪晚于代码完成，里程碑状态记为「CI 通过、待主机实测」，不签字进入下一里程碑。
- **执行节奏**：严格按 M1 → M2 → M3 → M4 → M5 顺序，一次只做一个里程碑。每次开工先给当前里程碑计划、CI 自动化验收项与主机手测清单，再实现；完成后 CI 全部通过 + 用户按手测清单在主机确认，记录结果并更新本文件顶部状态与变更记录，再进入下一里程碑。不要一次写完全部，也不要把 M4 动效留到「以后美化」。
- **代码与仓库约定**：`git init`；提交信息按里程碑；`.gitignore` 至少排除 `data/`、`vendor/`、临时导出/备份/部署包；`data/` 下的配置、SQLite 与图片绝不提交；GitHub 仓库由用户创建并授权推送（凭据不进聊天与仓库）。
- **变更规则**：实现中发现 SPEC 矛盾或需新增约束，先按最严格的安全解释执行，并在「11. 变更记录」追加说明与版本号；不要静默偏离。第 9 节默认值未回复即按默认执行。
- **每里程碑完成后的报告格式**：完成项、CI 运行结果（语法检查/自动化测试通过项）、部署包获取方式（解压到站点根目录）与主机手测清单、逐条验收结果、未解决风险、下一里程碑入口。
- **新会话可直接使用的开头指令**：「先完整阅读 `SPEC.md`（本版 v1.0，尤其是第 12 节），按 M1 里程碑重新实现：部署包直接解压到站点根目录（无 `public/`、无 `.env`、无 `SETUP_TOKEN`），首次访问进入网页安装向导 `/install` 生成 `data/config.php`、建库、建 owner；先给出实现计划与验收清单，再开始实现并推送触发 GitHub Actions 检验；不要跳到后续里程碑。」
