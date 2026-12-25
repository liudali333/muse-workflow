<?php
declare(strict_types=1);

const PRICE = ['text' => 1, 'image' => 1, 'video' => 10];
const MAX_JOB_ATTEMPTS = 3;
const VIDEO_POLL_TIMEOUT = 900;
const SQLITE_SCHEMA_VERSION = 3;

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

function beginWriteTransaction(): void {
    if (isSqlite()) {
        db()->exec('BEGIN IMMEDIATE');
    } else {
        db()->beginTransaction();
    }
}

function isHttpsRequest(): bool {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) return true;
    if (getenv('MUSE_TRUST_PROXY') === '1' || appConfig('trust_proxy')) {
        $proto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
        if ($proto === 'https') return true;
    }
    return false;
}

function clientIp(): string {
    $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if (getenv('MUSE_TRUST_PROXY') === '1' || appConfig('trust_proxy')) {
        foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'] as $header) {
            $raw = trim((string)($_SERVER[$header] ?? ''));
            if ($raw === '') continue;
            $first = trim(explode(',', $raw)[0]);
            if (filter_var($first, FILTER_VALIDATE_IP) !== false) return $first;
        }
    }
    return $remote !== '' ? $remote : 'unknown';
}

function isPublicIp(string $ip): bool {
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) return false;
    // Handle IPv4-mapped IPv6 addresses like ::ffff:127.0.0.1
    if (str_contains($ip, ':')) {
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16 && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            $ip = inet_ntop(substr($packed, 12, 4));
            if ($ip === false) return false;
        }
    }
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

function urlOrigin(string $url): array {
    $scheme = strtolower((string)(parse_url($url, PHP_URL_SCHEME) ?? ''));
    $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?? ''));
    $port = parse_url($url, PHP_URL_PORT);
    if ($port === null) {
        $port = $scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : null);
    }
    return [$scheme, $host, $port];
}

function assertPublicHost(string $host): void {
    $clean = trim($host, '[]');
    check($clean !== '', '媒体地址无效');
    if (filter_var($clean, FILTER_VALIDATE_IP) !== false) {
        check(isPublicIp($clean), '拒绝访问内网或保留地址');
        return;
    }
    $lower = strtolower($clean);
    check(
        $lower !== 'localhost' && !str_ends_with($lower, '.localhost') && !str_ends_with($lower, '.local') && !str_ends_with($lower, '.internal'),
        '拒绝访问内网或本地主机'
    );
    $ips = [];
    if (function_exists('dns_get_record')) {
        $records = @dns_get_record($clean, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                if (!empty($rec['ip'])) $ips[] = $rec['ip'];
                if (!empty($rec['ipv6'])) $ips[] = $rec['ipv6'];
            }
        }
    }
    if (!$ips) {
        $v4 = @gethostbynamel($clean);
        if (is_array($v4)) $ips = $v4;
    }
    check(count($ips) > 0, '无法解析媒体域名');
    foreach ($ips as $ip) {
        check(isPublicIp($ip), '拒绝访问内网或保留地址');
    }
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

function charge(string $kind, int $duration = 10): int {
    check(isset(PRICE[$kind]));
    if ($kind === 'video') {
        check($duration >= 1 && $duration <= 30, '视频时长仅支持 1–30 秒');
        return $duration;
    }
    return PRICE[$kind];
}

function mediaPath(string $url): string {
    $path = parse_url($url, PHP_URL_PATH);
    check(is_string($path) && preg_match('~^/v1/media/[a-zA-Z0-9_-]+\.(png|jpg|jpeg|webp|mp4)$~iD', $path) === 1, '输入无效或无权限');
    return $path;
}

function validateRemoteMediaUrl(string $url, bool $allowPrivate = false): string {
    $url = trim($url);
    check($url !== '' && strlen($url) <= 2048, '媒体地址无效');
    if (str_starts_with($url, '/')) {
        return mediaPath($url);
    }
    $parts = parse_url($url);
    $scheme = strtolower($parts['scheme'] ?? '');
    $host = strtolower(trim($parts['host'] ?? '', '[]'));
    check(in_array($scheme, ['http', 'https'], true) && $host !== '', '媒体地址无效');
    check(!isset($parts['user']) && !isset($parts['pass']), '媒体地址无效');
    check(!str_contains($parts['path'] ?? '', '..'), '媒体地址无效');
    if (!$allowPrivate) {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            check(isPublicIp($host), '媒体地址不允许指向内网地址');
        } else {
            check(
                $host !== 'localhost' && !str_ends_with($host, '.localhost') && !str_ends_with($host, '.local') && !str_ends_with($host, '.internal'),
                '媒体地址不允许指向内网地址'
            );
        }
    }
    return $url;
}

function mediaDir(): string {
    $dir = __DIR__ . '/storage/media';
    if (!is_dir($dir)) {
        check(@mkdir($dir,0775,true)||is_dir($dir),'无法创建 backend/storage/media，请检查目录写入权限');
    }
    return $dir;
}

function workerHeartbeatFile(): string {
    return dirname(mediaDir()) . '/worker.heartbeat';
}

function touchWorkerHeartbeat(int $maxWorkers, int $running): void {
    $file = workerHeartbeatFile();
    $payload = json_encode(['pid' => getmypid(), 'ts' => time(), 'max_workers' => $maxWorkers, 'running' => $running]);
    if (is_string($payload)) {
        @file_put_contents($file, $payload, LOCK_EX);
    }
}

function workerStatus(): array {
    $file = workerHeartbeatFile();
    if (!is_file($file)) return ['alive' => false, 'ts' => 0, 'age' => null, 'pid' => 0, 'running' => 0];
    $data = json_decode((string)@file_get_contents($file), true);
    $ts = is_array($data) ? (int)($data['ts'] ?? 0) : (int)@filemtime($file);
    $age = $ts > 0 ? max(0, time() - $ts) : null;
    return [
        'alive' => $age !== null && $age <= 20,
        'ts' => $ts,
        'age' => $age,
        'pid' => is_array($data) ? (int)($data['pid'] ?? 0) : 0,
        'running' => is_array($data) ? (int)($data['running'] ?? 0) : 0,
    ];
}

function findPhpCli(): ?string {
    $candidates = [];
    $cfg = trim((string)(getenv('MUSE_PHP_CLI') ?: appConfig('php_cli', '')));
    if ($cfg !== '') $candidates[] = $cfg;
    if (PHP_SAPI === 'cli' && PHP_BINARY) $candidates[] = PHP_BINARY;
    $ver = PHP_MAJOR_VERSION . PHP_MINOR_VERSION;
    if (PHP_OS_FAMILY === 'Windows') {
        $candidates[] = dirname(PHP_BINARY) . '\\php.exe';
        $candidates[] = 'php.exe';
    } else {
        $candidates[] = PHP_BINDIR . '/php';
        $candidates[] = "/www/server/php/{$ver}/bin/php";
        $candidates[] = '/www/server/php/84/bin/php';
        $candidates[] = '/www/server/php/83/bin/php';
        $candidates[] = '/www/server/php/82/bin/php';
        $candidates[] = '/usr/local/bin/php';
        $candidates[] = '/usr/bin/php';
    }
    foreach (array_unique($candidates) as $bin) {
        if ($bin === 'php.exe' || (is_file($bin) && is_executable($bin))) {
            return $bin;
        }
    }
    return null;
}

function ensureWorkerRunning(): bool {
    if (workerStatus()['alive']) return true;
    $worker = __DIR__ . '/worker.php';
    if (!is_file($worker)) return false;
    $dir = dirname(workerHeartbeatFile());
    $stamp = $dir . '/worker.autostart';
    if (is_file($stamp) && time() - (int)@filemtime($stamp) < 12) {
        return false;
    }
    @file_put_contents($stamp, (string)time(), LOCK_EX);

    $php = findPhpCli();
    if ($php === null) return false;
    $log = $dir . '/worker.log';

    if (PHP_OS_FAMILY === 'Windows') {
        if (function_exists('popen')) {
            $cmd = 'start "" /B ' . escapeshellarg($php) . ' ' . escapeshellarg($worker);
            $h = @popen($cmd, 'r');
            if ($h) @pclose($h);
            return true;
        }
        return false;
    }

    $cmd = 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' >> ' . escapeshellarg($log) . ' 2>&1 < /dev/null &';
    if (function_exists('proc_open')) {
        $spec = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
        $p = @proc_open(['/bin/sh', '-c', $cmd], $spec, $pipes, __DIR__);
        if (is_resource($p)) {
            @proc_close($p);
            return true;
        }
    }
    if (function_exists('exec')) {
        @exec($cmd);
        return true;
    }
    return false;
}

function localMediaFile(string $name): string {
    check(preg_match('/^[a-zA-Z0-9_-]+\.(png|jpg|jpeg|webp|mp4|mp3|m4a|ogg|wav|webm)$/iD', $name) === 1, '本地媒体文件名无效');
    return mediaDir() . '/' . $name;
}

function detectMimeFromBytes(string $bytes, string $fallback = ''): string {
    if (class_exists('finfo')) {
        $m = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (is_string($m) && $m !== '' && $m !== 'application/octet-stream') {
            return $m;
        }
    }
    $len = strlen($bytes);
    if ($len >= 8 && str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) return 'image/png';
    if ($len >= 3 && substr($bytes, 0, 3) === "\xff\xd8\xff") return 'image/jpeg';
    if ($len >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') return 'image/webp';
    if ($len >= 6 && (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a'))) return 'image/gif';
    if ($len >= 12 && substr($bytes, 4, 4) === 'ftyp') {
        $brand = substr($bytes, 8, 4);
        if ($brand === 'M4A ') return 'audio/mp4';
        if ($brand !== 'avif' && $brand !== 'avis') return 'video/mp4';
    }
    if ($len >= 4 && substr($bytes, 0, 4) === "\x1a\x45\xdf\xa3") return 'video/webm';
    if ($len >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WAVE') return 'audio/wav';
    if ($len >= 4 && str_starts_with($bytes, 'OggS')) return 'audio/ogg';
    if ($len >= 3 && (str_starts_with($bytes, 'ID3') || (ord($bytes[0]) === 0xff && (ord($bytes[1]) & 0xe0) === 0xe0))) return 'audio/mpeg';
    if (function_exists('getimagesizefromstring')) {
        $info = @getimagesizefromstring($bytes);
        if (is_array($info) && !empty($info['mime'])) return (string)$info['mime'];
    }
    return $fallback;
}

function detectMimeFromFile(string $path, string $fallback = ''): string {
    if (class_exists('finfo')) {
        $m = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        if (is_string($m) && $m !== '' && $m !== 'application/octet-stream') {
            return $m;
        }
    }
    $fp = @fopen($path, 'rb');
    if ($fp !== false) {
        $head = (string)fread($fp, 32);
        fclose($fp);
        $detected = detectMimeFromBytes($head, '');
        if ($detected !== '') return $detected;
    }
    if (function_exists('getimagesize')) {
        $info = @getimagesize($path);
        if (is_array($info) && !empty($info['mime'])) return (string)$info['mime'];
    }
    return $fallback;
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
    static $readyPdo = null;
    $pdo = db();
    if ($readyPdo === $pdo) return;
    if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() >= SQLITE_SCHEMA_VERSION) {
        $readyPdo = $pdo;
        return;
    }
    $pdo->exec("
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
            owner_id INTEGER NOT NULL DEFAULT 0,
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
            poll_started_at TEXT NULL,
            remote TEXT NULL,
            media TEXT NULL,
            local_media TEXT NULL,
            asset_name TEXT NOT NULL DEFAULT '',
            error TEXT NULL,
            node TEXT,
            source_id INTEGER NULL,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated TEXT DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(owner, token)
        );
        CREATE TABLE IF NOT EXISTS admin_credits (
            token TEXT PRIMARY KEY,
            operator_id INTEGER NOT NULL,
            owner INTEGER NOT NULL,
            delta INTEGER NOT NULL,
            old_balance INTEGER NOT NULL,
            new_balance INTEGER NOT NULL,
            reason TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS muse_mail (
            id INTEGER PRIMARY KEY,
            host TEXT NOT NULL,
            port INTEGER NOT NULL,
            security TEXT NOT NULL,
            sender TEXT NOT NULL,
            username TEXT NOT NULL,
            secret TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS muse_codes (
            ticket TEXT PRIMARY KEY,
            digest TEXT NOT NULL,
            expires INTEGER NOT NULL,
            attempts INTEGER NOT NULL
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
        'asset_name' => "TEXT NOT NULL DEFAULT ''",
        'error' => 'TEXT NULL',
        'created_at' => 'TEXT DEFAULT CURRENT_TIMESTAMP',
        'updated' => 'TEXT DEFAULT CURRENT_TIMESTAMP',
    ];
    foreach ($add as $col => $def) {
        if (!in_array($col, $cols, true)) {
            $pdo->exec("ALTER TABLE jobs ADD COLUMN $col $def");
        }
    }
    $accCols = array_column(query('PRAGMA table_info(muse_accounts)')->fetchAll(), 'name');
    if (!in_array('owner_id', $accCols, true)) {
        $pdo->exec('ALTER TABLE muse_accounts ADD COLUMN owner_id INTEGER NOT NULL DEFAULT 0');
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_pool_owner ON muse_accounts(owner_id, status)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_jobs_poll ON jobs(state, poll_started_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_jobs_state ON jobs(state, updated, id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_jobs_board_owner ON jobs(board, owner)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_jobs_owner_board_node ON jobs(owner, board, node, state)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_jobs_account ON jobs(account_id, state)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_pool_pick ON muse_accounts(status, cooldown_until, active_jobs, last_used_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_boards_owner ON boards(owner, id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_boards_shared ON boards(shared, id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_orders_owner ON orders(owner, paid)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_orders_paid ON orders(paid)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_admin_credits_owner ON admin_credits(owner, created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_admin_credits_created ON admin_credits(created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_muse_codes_expires ON muse_codes(expires)');
    $pdo->exec('PRAGMA user_version = ' . SQLITE_SCHEMA_VERSION);
    $readyPdo = $pdo;
}
