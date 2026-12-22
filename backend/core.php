<?php
declare(strict_types=1);

const PRICE = ['text' => 1, 'image' => 1, 'video' => 10];
const MAX_JOB_ATTEMPTS = 3;
const VIDEO_POLL_TIMEOUT = 900;

function appConfig(?string $key = null, mixed $default = null): mixed {
    static $cfg;
    if ($cfg === null) {
        $file = __DIR__ . '/config.php';
        $loaded = is_file($file) ? require $file : [];
        $cfg = is_array($loaded) ? $loaded : [];
    }
    return $key === null ? $cfg : ($cfg[$key] ?? $default);
}

function db(): PDO {
    static $pdo, $dsn;
    $envDsn = getenv('DB_DSN');
    if ($envDsn !== false && $envDsn !== '') {
        $current = $envDsn;
    } elseif (appConfig('db_dsn')) {
        $current = (string)appConfig('db_dsn');
    } else {
        $host = (string)appConfig('db_host', '127.0.0.1');
        $port = (int)appConfig('db_port', 3306);
        $name = (string)appConfig('db_name', 'muse');
        $current = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
    }
    if ($pdo instanceof PDO && $dsn === $current) {
        return $pdo;
    }
    $dsn = $current;
    $isSqlite = str_starts_with($dsn, 'sqlite:');
    $envUser = getenv('DB_USER');
    $envPass = getenv('DB_PASS');
    $user = ($envUser !== false && $envUser !== '') ? $envUser : (string)appConfig('db_user', 'muse');
    $pass = ($envPass !== false && $envPass !== '') ? $envPass : (string)appConfig('db_pass', '');
    $pdo = new PDO(
        $dsn,
        $isSqlite ? null : $user,
        $isSqlite ? null : $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
    if ($isSqlite) {
        $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON;');
    }
    return $pdo;
}

function isSqlite(): bool {
    return db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
}

function nowSql(): string {
    return isSqlite() ? "datetime('now')" : 'NOW()';
}

function agoSql(int $seconds): string {
    return isSqlite() ? "datetime('now','-" . max(0, $seconds) . " seconds')" : 'NOW() - INTERVAL ' . max(0, $seconds) . ' SECOND';
}

function futureSql(int $seconds): string {
    return isSqlite() ? "datetime('now','+" . max(0, $seconds) . " seconds')" : 'NOW() + INTERVAL ' . max(0, $seconds) . ' SECOND';
}

function forUpdateSql(): string {
    return isSqlite() ? '' : ' FOR UPDATE';
}

function binaryEq(string $col): string {
    return isSqlite() ? "$col=?" : "BINARY $col=?";
}

function query(string $sql, mixed ...$args): PDOStatement {
    $s = db()->prepare($sql);
    $s->execute($args);
    return $s;
}

function check(bool $ok, string $error = '输入无效或无权限'): void {
    if (!$ok) throw new DomainException($error);
}

function charge(string $kind): int {
    check(isset(PRICE[$kind]));
    return PRICE[$kind];
}

function mediaPath(string $url): string {
    $path = parse_url($url, PHP_URL_PATH);
    check(is_string($path) && preg_match('~^/v1/media/[a-zA-Z0-9_-]+\.(png|jpg|jpeg|webp|mp4)$~iD', $path) === 1, '输入无效或无权限');
    return $path;
}

function validateRemoteMediaUrl(string $url): string {
    $url = trim($url);
    check($url !== '' && strlen($url) <= 2048, '媒体地址无效');
    if (str_starts_with($url, '/')) {
        return mediaPath($url);
    }
    $parts = parse_url($url);
    $scheme = strtolower($parts['scheme'] ?? '');
    $host = strtolower($parts['host'] ?? '');
    check(in_array($scheme, ['http', 'https'], true) && $host !== '', '媒体地址无效');
    check(!str_contains($parts['path'] ?? '', '..'), '媒体地址无效');
    return $url;
}

function mediaDir(): string {
    $dir = __DIR__ . '/storage/media';
    if (!is_dir($dir)) {
        check(@mkdir($dir,0775,true)||is_dir($dir),'无法创建 backend/storage/media，请检查目录写入权限');
    }
    return $dir;
}

function localMediaFile(string $name): string {
    check(preg_match('/^[a-zA-Z0-9_-]+\.(png|jpg|jpeg|webp|mp4|mp3|m4a|ogg|wav|webm)$/iD', $name) === 1, '本地媒体文件名无效');
    return mediaDir() . '/' . $name;
}

function extFromMime(string $mime, string $fallback = 'bin'): string {
    return [
        'video/mp4' => 'mp4',
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
    ][strtolower(trim(explode(';', $mime)[0]))] ?? $fallback;
}

function mimeFromExt(string $path): string {
    return [
        'mp4' => 'video/mp4', 'webm'=>'video/webm', 'mp3'=>'audio/mpeg', 'wav'=>'audio/wav', 'm4a'=>'audio/mp4', 'ogg'=>'audio/ogg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
    ][strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
}

function muse(string $path, ?array $body = null): string {
    $key = getenv('MUSE_KEY');
    check((bool)$key, '未配置 Muse 密钥');
    $ch = curl_init(rtrim(getenv('MUSE_URL') ?: 'http://127.0.0.1:18610', '/') . $path);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ["Authorization: Bearer $key", 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 300,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    $data = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($data === false || $code < 200 || $code >= 300) throw new RuntimeException("Muse HTTP $code " . curl_error($ch));
    return $data;
}

function refund(int $id, string $state, ?string $error = null): void {
    $j = query('SELECT owner,cost FROM jobs WHERE id=? AND state=?' . forUpdateSql(), $id, $state)->fetch();
    check((bool)$j);
    if ($error !== null) {
        $msg = mb_substr($error, 0, 500);
        $updated = query("UPDATE jobs SET state='failed', error=?, updated=" . nowSql() . ' WHERE id=? AND state=?', $msg, $id, $state)->rowCount();
    } else {
        $updated = query("UPDATE jobs SET state='failed', updated=" . nowSql() . ' WHERE id=? AND state=?', $id, $state)->rowCount();
    }
    check($updated === 1);
    query('UPDATE users SET balance=balance+? WHERE id=?', (int)$j['cost'], (int)$j['owner']);
}

function ensureSqliteSchema(): void {
    if (!isSqlite()) return;
    db()->exec("
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT UNIQUE NOT NULL,
            hash TEXT NOT NULL,
            admin INTEGER NOT NULL DEFAULT 0,
            balance INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE IF NOT EXISTS orders (
            id TEXT PRIMARY KEY,
            owner INTEGER NOT NULL,
            amount INTEGER NOT NULL,
            points INTEGER NOT NULL,
            trade TEXT UNIQUE,
            paid TEXT
        );
        CREATE TABLE IF NOT EXISTS boards (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            owner INTEGER NOT NULL,
            shared INTEGER NOT NULL DEFAULT 0,
            title TEXT NOT NULL,
            graph TEXT NOT NULL,
            version INTEGER NOT NULL DEFAULT 1
        );
        CREATE TABLE IF NOT EXISTS muse_accounts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT UNIQUE NOT NULL,
            mode TEXT NOT NULL DEFAULT 'muse_cookie',
            base_url TEXT NOT NULL DEFAULT 'https://muse.ai',
            cookie TEXT DEFAULT '',
            api_key TEXT DEFAULT '',
            proxy TEXT DEFAULT '',
            status TEXT NOT NULL DEFAULT 'active',
            max_concurrency INTEGER NOT NULL DEFAULT 1,
            active_jobs INTEGER NOT NULL DEFAULT 0,
            fail_count INTEGER NOT NULL DEFAULT 0,
            total_ok INTEGER NOT NULL DEFAULT 0,
            total_fail INTEGER NOT NULL DEFAULT 0,
            cooldown_until TEXT NULL,
            last_used_at TEXT NULL,
            last_check_at TEXT NULL,
            last_error TEXT DEFAULT '',
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            owner INTEGER NOT NULL,
            board INTEGER NOT NULL,
            token TEXT NOT NULL,
            kind TEXT NOT NULL,
            prompt TEXT NOT NULL,
            ratio TEXT NOT NULL,
            duration INTEGER NOT NULL DEFAULT 10,
            cost INTEGER NOT NULL,
            state TEXT NOT NULL DEFAULT 'queued',
            account_id INTEGER NULL,
            attempts INTEGER NOT NULL DEFAULT 0,
            remote TEXT NULL,
            media TEXT NULL,
            local_media TEXT NULL,
            error TEXT NULL,
            node TEXT,
            source_id INTEGER NULL,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated TEXT DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(owner, token)
        );
    ");
    // Migrate legacy local.sqlite jobs table if created by older local.php
    $cols = array_column(query('PRAGMA table_info(jobs)')->fetchAll(), 'name');
    $add = [
        'token' => "TEXT NOT NULL DEFAULT ''",
        'duration' => 'INTEGER NOT NULL DEFAULT 10',
        'account_id' => 'INTEGER NULL',
        'attempts' => 'INTEGER NOT NULL DEFAULT 0',
        'poll_started_at' => 'TEXT NULL',
        'remote' => 'TEXT NULL',
        'media' => 'TEXT NULL',
        'local_media' => 'TEXT NULL',
        'error' => 'TEXT NULL',
        'created_at' => 'TEXT DEFAULT CURRENT_TIMESTAMP',
        'updated' => 'TEXT DEFAULT CURRENT_TIMESTAMP',
    ];
    foreach ($add as $col => $def) {
        if (!in_array($col, $cols, true)) {
            db()->exec("ALTER TABLE jobs ADD COLUMN $col $def");
        }
    }
    db()->exec('CREATE INDEX IF NOT EXISTS idx_jobs_poll ON jobs(state, poll_started_at)');
    db()->exec('CREATE INDEX IF NOT EXISTS idx_jobs_state ON jobs(state, updated, id)');
    db()->exec('CREATE INDEX IF NOT EXISTS idx_jobs_board_owner ON jobs(board, owner)');
    db()->exec('CREATE INDEX IF NOT EXISTS idx_jobs_account ON jobs(account_id, state)');
    db()->exec('CREATE INDEX IF NOT EXISTS idx_pool_pick ON muse_accounts(status, cooldown_until, active_jobs, last_used_at)');
}
