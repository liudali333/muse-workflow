<?php
declare(strict_types=1);
require __DIR__ . '/core.php';
check(PHP_SAPI === 'cli' && isSqlite(), '仅支持 CLI 初始化 SQLite');
try {
    ensureSqliteSchema();
    $created=[];
    db()->beginTransaction();
    foreach (['studio' => 0, 'manager' => 1] as $name => $admin) {
        if (!query('SELECT id FROM users WHERE name=?', $name)->fetchColumn()) {
            $created[$name]=bin2hex(random_bytes(16));
            query(
                'INSERT INTO users(name,hash,admin,balance) VALUES(?,?,?,?)',
                $name,
                password_hash($created[$name], PASSWORD_DEFAULT),
                $admin,
                1000
            );
        }
    }
    db()->commit();
    foreach($created as $name=>$password) fwrite(STDOUT, "$name  $password\n");
} catch (Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
