<?php
// 复制为 config.php 或使用 DB_DSN、DB_USER、DB_PASS 环境变量。
return [
    'db_dsn' => 'sqlite:' . __DIR__ . '/local.sqlite',
    // MySQL 示例：mysql:host=127.0.0.1;port=3306;dbname=muse;charset=utf8mb4
    'db_user' => 'muse',
    'db_pass' => '',
    'muse_max_workers' => 2,
];
