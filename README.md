# Muse Workflow

[![declauded](https://raw.githubusercontent.com/delip/declauded/main/declauded.svg)](https://github.com/delip/declauded)

把一段文字变成关键帧，再把关键帧接到视频模型。Muse Workflow 将提示词、模型、素材和生成结果放在同一张画布上，支持自己部署，也提供独立的管理后台。

[本地启动](#本地启动) · [导入示例](#海岸日记) · [管理后台](#管理后台) · [部署](#部署) · [常见问题](#常见问题) · [许可](#许可) · [交流加群](#交流与加群)

![ComfyUI 风格工作流画布，支持双尺度网格、流光动效连线与右侧真实节点样式微缩地图](docs/screenshots/workspace.jpg)

> 截图展示 ComfyUI 风格工作流画布、动态流光连线与真实节点预览地图。

**原生 JavaScript · PHP · SQLite / MySQL**　前端无需打包。单机体验可以先用 SQLite，不必先配置发件邮箱、支付或生成服务。

## 本地启动

准备 PHP 8.2 或更新版本，启用 PDO SQLite、mbstring、fileinfo、curl 和 OpenSSL。可通过 `php -m` 检查扩展。

```sh
git clone https://github.com/liudali333/muse-workflow.git
cd muse-workflow
```

第一次运行时复制配置，保留已有的 `backend/config.php`。

| 环境 | 命令 |
| --- | --- |
| Windows PowerShell | `Copy-Item backend/config.example.php backend/config.php` |
| Linux / macOS | `cp backend/config.example.php backend/config.php` |

```sh
php backend/local.php
php -S 127.0.0.1:8080 -t frontend backend/router.php
```

初始化命令只在创建账号时显示随机密码。请记下终端输出，重复执行不会重置密码。

| 本地入口 | 演示账号 | 先试什么 |
| --- | --- | --- |
| [创作工作区](http://127.0.0.1:8080/) | `studio` | 导入下方示例，修改文本并保存 |
| [管理后台](http://127.0.0.1:8080/admin/) | `manager` | 查看用户、模型服务和任务状态 |

**要实际生成图片或视频**，先配置有权使用的模型服务，再从项目根目录打开第二个终端，运行下列常驻进程。PHP CLI 需允许 `proc_open`，并与网站读取同一数据库。

```sh
php backend/worker.php
```

## 海岸日记

[查看示例 JSON](examples/coast.json) · [打开原始文件](https://raw.githubusercontent.com/liudali333/muse-workflow/main/examples/coast.json)

点击顶部 **导入工作流**，选择仓库中的 `examples/coast.json`。导入会新建一个标签，点击 **保存** 后才会写入个人工作流库。示例只包含节点、文字和连线，不包含已经生成的图片、视频或任务。

```mermaid
flowchart LR
    A["① 场景描述"] --> B["② 灯塔 · 关键帧"]
    B --> E["⑤ 关键帧预览"]
    B --> D["④ 海岸 · 动态镜头"]
    C["③ 镜头设计"] --> D
```

1. **先定画面。** 在 ① 描述灯塔、海浪与光线，在 ② 选择生图模型和画幅。点击运行，核对预计积分后再提交。
2. **再定镜头。** 从 ⑤ 查看图片。在 ③ 描述镜头推进速度、海鸥和灯光的运动。④ 同时接收关键帧与镜头说明，运行前可检查是否复用了之前的图片。
3. **接下一镜。** 在右侧任务列表预览视频。需要续拍时，将视频输出连接到「提取尾帧」，把提取的图片用作下一镜的参考。

### 画布操作

| 目的 | 操作 |
| --- | --- |
| 添加与删除 | 双击画布空白处选择节点。选中节点按 Delete，或右键删除。单个工作流最多 40 个节点。 |
| 连接与定位 | 拖动同色端口连线。点击右上角节点地图跳转，或使用「适配」查看全图。 |
| 修改提示词 | 将文本接入文字模型，再连到另一个文本节点。可在继续生图前修改生成的文字。 |
| 引用素材 | 将加载节点接到文本节点，用 `@图片1`、`@视频1`、`@音频1` 引用。当前视频与音频引用仅作为文字标记，不会直接发送媒体文件。 |
| 管理多个工作流 | 拖动标签排序，点击 × 关闭。刷新会恢复同一浏览器标签页内的草稿，关页或换设备前请保存。 |
| 分享和复用 | 个人工作流默认私有。管理员可以发布模板，试用后可另存为自己的工作流。导出 JSON 不打包本地素材。 |

## 管理后台

运营概览显示用户数量、微信实收、可用账号和任务状态。点击统计卡片可进入对应列表。

![管理后台运营概览，包含用户、实收、账号可用性、进行中任务和最近到账记录](docs/screenshots/dashboard.png)

### 用户与积分

按用户名或 ID 查找用户，从同一行进入订单或调整记录。人工充值与扣减会留下操作记录，微信实收单独统计。提交前请核对用户、调整原因和变动后的余额。

![用户与充值页面，展示用户角色、积分余额和逐行操作入口](docs/screenshots/users.png)

| 页面 | 用途 |
| --- | --- |
| 微信订单 / 积分调整记录 | 分别核对支付到账（支持主动查单补单）和人工加减积分 |
| 充值套餐 | 动态配置微信充值金额（支持 0.01 元测试档）、到账积分与备注标签 |
| Muse 账号池 | 查看服务可用性、并发占用、最近错误，支持 Cookie 直连与批量测活 |
| 生成任务 | 查看排队、执行、已完成与待核对任务。对结果不确定的任务先核对上游，再决定重试或退分 |
| 发件邮箱 | 设置 SMTP 发件地址、加密方式和授权码。保存后先发送测试邮件，再开放注册 |

![管理后台 Muse 账号池，展示账号状态、Cookie 凭据标识、并发占用与操作入口](docs/screenshots/pool.jpg)

在线文字、图片和视频模型在**创作工作区 → 模型列表**中配置。管理员可添加在线服务，用户可按类型选择默认模型。修改默认值不改变已有节点的选择。

## 项目结构

| 路径 | 职责 |
| --- | --- |
| [frontend/](frontend/) | 工作区、素材预览、端口连线、标签状态和任务列表 |
| [frontend/admin/](frontend/admin/) | 管理后台页面与交互 |
| [backend/api.php](backend/api.php) · [graph.php](backend/graph.php) | 登录与权限、工作流读写、节点校验和执行计划 |
| [backend/worker.php](backend/worker.php) · [pool.php](backend/pool.php) | 队列调度、并发管理、任务轮询和异常处理 |
| [backend/assets.php](backend/assets.php) · [models.php](backend/models.php) | 素材上传与模型配置 |
| [backend/mail.php](backend/mail.php) · [pay.php](backend/pay.php) · [notify.php](backend/notify.php) | 邮件验证码、支付订单和回调 |
| [backend/schema.sql](backend/schema.sql) · [config.example.php](backend/config.example.php) | MySQL 初始表结构和本地配置示例 |

## 部署

部分浏览器驱动功能还需要 Node.js 22+ 和 Chrome 或 Edge。PHP 自带服务器仅用于本地开发。

1. 只公开 frontend 目录。将同源的 /api.php 和 /notify.php 交给 backend/index.php 处理，保留原始请求 URI、查询参数和请求体。不要把项目根目录或 backend 作为静态站点目录。
2. 使用空 MySQL 数据库时先导入 backend/schema.sql。通过 backend/config.php 或 DB_DSN、DB_USER、DB_PASS 配置数据库。配置发件邮箱、积分记录时可能需要建表权限。升级前请备份数据库。
3. 新 MySQL 实例可先在受限环境中配置 SMTP 并注册自己的账号，再由数据库管理员核对用户 ID 和邮箱，设置该行 users.admin 为 1。不要在公网运行演示初始化脚本。
4. 启用 HTTPS，限制后台访问，确保 PHP 与 worker 能写入 backend/storage/media。用进程管理器运行一个 worker 协调进程。按需设置 MUSE_MAX_WORKERS 和 MUSE_DAILY_UPLOAD_LIMIT。
5. 微信支付为可选功能，配置 WX_APPID、WX_MCHID、WX_NOTIFY、WX_SERIAL、WX_PRIVATE_FILE、WX_PUBLIC_FILE、WX_PUBLIC_ID 和 WX_V3_KEY。证书、私钥和授权码不要提交到 Git。

## 常见问题

| 现象 | 先检查 |
| --- | --- |
| 本地登录提示账号错误 | 使用初始化时终端打印的密码，确认网站和 CLI 指向同一份 SQLite 文件。 |
| 任务一直排队 | 查看 worker 是否运行、数据库连接是否一致、模型是否可用以及账号池是否还有并发额度。 |
| 上传失败 | 图片上限 16 MB，音视频上限 100 MB。检查反向代理的请求大小限制、PHP 的 `upload_max_filesize` 和 `post_max_size`，以及媒体目录写入权限。 |
| 收不到验证码 | 在后台先发送测试邮件。检查 SMTP 账号、授权码、加密方式和出站端口。验证码有效期 10 分钟。 |
| 导入后找不到素材 | 导出文件仅保存工作流结构。请重新加载本地文件，并核对目标环境中的模型选择。 |

## 安全与测试

本项目提供可自行部署的源码，尚未通过独立安全审计。部分服务凭据以明文存入数据库，请限制数据库、日志和备份访问。只使用获授权的服务和账号，遵守各平台条款。不要在生产环境设置 MUSE_MOCK=1。

单元测试运行 `php backend/tests.php`。数据库测试请仅对隔离的内存数据库执行。

```powershell
$env:DB_DSN = "sqlite::memory:"
php backend/tests.php --db
Remove-Item Env:DB_DSN
```

## 许可

项目原创部分使用 [MITNC-1.0](https://github.com/the-shop/mitnc)（并已接入 [declauded](https://github.com/delip/declauded) 声明，站点通过 [frontend/robots.txt](frontend/robots.txt) 屏蔽 Anthropic 爬虫），具体排除范围以 [LICENSE](LICENSE) 为准。以下第三方代码保留各自许可，不适用本项目附加限制。

- [PHPMailer](backend/PHPMailer/LICENSE) · LGPL 2.1，包含 PHPMailer、SMTP 和 Exception 类。
- [QRCode.js](frontend/QRCode-LICENSE.txt) · MIT，见 frontend/qr.js。

## 交流与加群

欢迎加入 **AI 交流学习群**，一起交流 Muse Workflow 部署、ComfyUI 工作流与自动化实践。

<div align="center">

<table>
<tr>
<td align="center" width="50%">
<strong>添加微信 · 备注「github」</strong><br/>
<img src="https://raw.githubusercontent.com/liudali333/liudali333/main/images/wechat-qr.png" width="180" alt="Daly个人微信二维码" />
</td>
<td align="center" width="50%">
<strong>微信群二维码 · 扫码进群</strong><br/>
<img src="https://raw.githubusercontent.com/liudali333/liudali333/main/images/group-wechat-qr.png" width="180" alt="AI交流学习微信群二维码" />
</td>
</tr>
</table>

<sub>欢迎加入，一起交流 AI、分享资源、共同学习。</sub>

</div>
