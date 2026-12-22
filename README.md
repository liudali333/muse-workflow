# Muse Workflow

自托管的多模态节点工作流编辑器。前端使用原生 JavaScript，后端使用 PHP 和 SQLite 或 MySQL，无需构建前端。

> 源码公开，采用 [MIT + NO CLAUDE](LICENSE)（LicenseRef-MITNC-1.0）。本项目对 Anthropic 等被排除方设有限制，不属于标准 MIT 或 OSI 开源许可。#DeClaude

## 功能

- 在画布上双击添加节点，按颜色连线，使用节点地图定位。多个工作流可并排打开，拖动标签可以排序。
- 上传图片、音频、视频，编写文本，连接文字、图片和视频模型，预览结果或提取视频尾帧。
- 个人工作流和共享模板分开管理。刷新可在同一浏览器标签页内恢复草稿，跨设备使用前请先保存。
- 查看任务进度和输出。管理端支持用户积分、微信订单、发件邮箱、模型与账号管理。

## 本地运行

建议 PHP 8.2+，启用 PDO SQLite、mbstring、fileinfo、curl 和 OpenSSL。使用 MySQL 时启用 pdo_mysql。需要浏览器驱动的可选功能还依赖 Node.js 22+ 与 Chrome 或 Edge。

在全新克隆的项目根目录执行。以下示例使用 PowerShell。

```powershell
Copy-Item backend/config.example.php backend/config.php
php backend/local.php
php -S 127.0.0.1:8080 -t frontend backend/router.php
```

Linux 或 macOS 首行使用 `cp backend/config.example.php backend/config.php`。已有配置请保留。首次初始化会在终端显示普通账号 studio 和管理员 manager 的随机密码，请妥善保管。再次运行不会重置已有账号。local.php 仅用于本地 SQLite。

打开 [创作工作区](http://127.0.0.1:8080/) 或 [管理后台](http://127.0.0.1:8080/admin/)。先用 manager 登录，按需配置发件邮箱与可用的模型服务。注册依赖 SMTP，编辑和保存工作流不需要配置外部模型。

生成任务还需要在同一目录另开终端，使用相同的数据库配置启动常驻进程。PHP CLI 需允许 proc_open。

```sh
php backend/worker.php
```

## 部署

1. 只公开 frontend 目录。将同源的 /api.php 和 /notify.php 交给 backend/index.php 处理，保留原始请求 URI、查询参数和请求体。不要把项目根目录或 backend 作为静态站点目录。
2. 使用空 MySQL 数据库时先导入 backend/schema.sql。通过 backend/config.php 或 DB_DSN、DB_USER、DB_PASS 配置数据库。配置发件邮箱、积分记录时可能需要建表权限。升级前请备份数据库。
3. 新 MySQL 实例可先在受限环境中配置 SMTP 并注册自己的账号，再由数据库管理员核对用户 ID 和邮箱，设置该行 users.admin 为 1。不要在公网运行演示初始化脚本。
4. 启用 HTTPS，限制后台访问，确保 PHP 与 worker 能写入 backend/storage/media。用进程管理器运行一个 worker 协调进程。按需设置 MUSE_MAX_WORKERS 和 MUSE_DAILY_UPLOAD_LIMIT。
5. 微信支付为可选功能，配置 WX_APPID、WX_MCHID、WX_NOTIFY、WX_SERIAL、WX_PRIVATE_FILE、WX_PUBLIC_FILE、WX_PUBLIC_ID 和 WX_V3_KEY。证书、私钥和授权码不要提交到 Git。

## 安全与测试

本项目提供可自行部署的源码，尚未通过独立安全审计。部分服务凭据以明文存入数据库，请限制数据库、日志和备份访问。只使用获授权的服务和账号，遵守各平台条款。不要在生产环境设置 MUSE_MOCK=1。

单元测试运行 `php backend/tests.php`。数据库测试请仅对隔离的内存数据库执行。

```powershell
$env:DB_DSN = "sqlite::memory:"
php backend/tests.php --db
Remove-Item Env:DB_DSN
```

## 许可

项目原创部分使用 [MITNC-1.0](https://github.com/the-shop/mitnc)，具体排除范围以 [LICENSE](LICENSE) 为准。以下第三方代码保留各自许可，不适用本项目附加限制。

- [PHPMailer](backend/PHPMailer/LICENSE) · LGPL 2.1，包含 PHPMailer、SMTP 和 Exception 类。
- [QRCode.js](frontend/QRCode-LICENSE.txt) · MIT，见 frontend/qr.js。
