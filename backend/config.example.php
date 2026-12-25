<?php
// 复制为 config.php 或使用 DB_DSN、DB_USER、DB_PASS、WX_* 环境变量。
return [
    // ================== 数据库配置 ==================
    'db_dsn'           => 'sqlite:' . __DIR__ . '/local.sqlite',
    // MySQL 示例：mysql:host=127.0.0.1;port=3306;dbname=muse;charset=utf8mb4
    'db_user'          => 'muse',
    'db_pass'          => '',

    // ================== 号池 Worker 配置 ==================
    'muse_max_workers' => 2,
    'muse_proxy'       => '',                                     // 全局出站代理（可选，如 http://127.0.0.1:7890）
    'mihomo_api'       => 'http://127.0.0.1:9090',                // Mihomo 控制接口地址（后台切换节点用）
    'mihomo_secret'    => '',                                     // Mihomo 控制接口密钥（无密码留空）

    // ================== 微信支付配置 ==================
    'wx_appid'         => '',
    'wx_mchid'         => '',
    'wx_serial'        => '',
    'wx_v3_key'        => '',
    'wx_public_id'     => '',                                     // 平台证书模式留空；公钥模式填 PUB_KEY_ID_...
    'wx_notify'        => 'https://你的域名/notify.php',

    // ================== 证书路径（上传到站点根目录 cert/） ==================
    'wx_private_file'  => __DIR__ . '/../cert/apiclient_key.pem',
    'wx_public_file'   => __DIR__ . '/../cert/platform_cert.pem',
];
