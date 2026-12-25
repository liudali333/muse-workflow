<?php
declare(strict_types=1);

function poolNormalizeCookie(string $raw): string {
    $raw = trim($raw);
    if (stripos($raw, 'cookie:') === 0) {
        $raw = trim(substr($raw, 7));
    }
    $raw = preg_replace('/;?[ \t]*[\r\n]+[ \t]*/', '; ', $raw) ?? $raw;
    return trim($raw, " ;\t");
}

function poolParseCookiePairs(string $cookie): array {
    $pairs = [];
    foreach (explode(';', $cookie) as $part) {
        $part = trim($part);
        if ($part === '' || !str_contains($part, '=')) continue;
        [$k, $v] = explode('=', $part, 2);
        $k = trim($k);
        if ($k !== '') $pairs[$k] = trim($v);
    }
    return $pairs;
}

function poolMergeSetCookies(string $existing, array $setCookieHeaders): string {
    $pairs = poolParseCookiePairs($existing);
    $changed = false;
    foreach ($setCookieHeaders as $line) {
        $first = trim(explode(';', $line, 2)[0]);
        if ($first === '' || !str_contains($first, '=')) continue;
        [$k, $v] = explode('=', $first, 2);
        $k = trim($k);
        $v = trim($v);
        if ($k === '' || $v === '' || strtolower($v) === 'deleted') continue;
        if (($pairs[$k] ?? null) !== $v) {
            $pairs[$k] = $v;
            $changed = true;
        }
    }
    if (!$changed) return $existing;
    $out = [];
    foreach ($pairs as $k => $v) {
        $out[] = "$k=$v";
    }
    return implode('; ', $out);
}

function poolMaskSecret(string $val): string {
    $val = trim($val);
    if ($val === '') return '';
    if (strlen($val) <= 10) return str_repeat('*', strlen($val));
    return substr($val, 0, 6) . '…' . substr($val, -4);
}

function poolValidateProxy(string $proxy): string {
    $proxy = trim($proxy);
    if ($proxy === '') return '';
    $p = parse_url($proxy);
    $scheme = strtolower($p['scheme'] ?? '');
    check(in_array($scheme, ['http', 'https', 'socks5', 'socks5h'], true) && !empty($p['host']), '代理地址格式无效，仅支持 http/https/socks5');
    return $proxy;
}

function poolValidateBaseUrl(string $url, string $default): string {
    $url = trim($url);
    if ($url === '') $url = $default;
    $p = parse_url($url);
    $scheme = strtolower($p['scheme'] ?? '');
    check(in_array($scheme, ['http', 'https'], true) && !empty($p['host']), '接口地址格式无效');
    return rtrim($url, '/');
}

function ensurePoolOwnerColumn(): void {
    static $ready = false;
    if ($ready) return;
    if (isSqlite()) {
        $cols = array_column(query('PRAGMA table_info(muse_accounts)')->fetchAll(), 'name');
        if (!in_array('owner_id', $cols, true)) {
            db()->exec('ALTER TABLE muse_accounts ADD COLUMN owner_id INTEGER NOT NULL DEFAULT 0');
            db()->exec('CREATE INDEX IF NOT EXISTS idx_pool_owner ON muse_accounts(owner_id, status)');
        }
        $ready = true;
        return;
    }
    try {
        query('SELECT owner_id FROM muse_accounts WHERE 1=0');
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S22') throw $e;
        db()->exec('ALTER TABLE muse_accounts ADD COLUMN owner_id BIGINT NOT NULL DEFAULT 0 AFTER id, ADD INDEX idx_pool_owner(owner_id, status)');
    }
    $ready = true;
}

function poolUserHasOwnAccount(int $uid): bool {
    if ($uid <= 0) return false;
    ensurePoolOwnerColumn();
    query("UPDATE muse_accounts SET status='active', cooldown_until=NULL WHERE owner_id=? AND status='cooldown' AND cooldown_until IS NOT NULL AND cooldown_until<=" . nowSql(), $uid);
    return (bool)query(
        "SELECT id FROM muse_accounts WHERE owner_id=? AND mode IN ('muse_cookie','muse_api') AND status IN ('active','cooldown') LIMIT 1",
        $uid
    )->fetchColumn();
}

function poolNextDefaultName(string $prefix = 'muse'): string {
    $rows = query('SELECT name FROM muse_accounts WHERE name LIKE ?', $prefix . '%')->fetchAll();
    $max = 0;
    $used = [];
    $re = '/^' . preg_quote($prefix, '/') . '(\d+)$/i';
    foreach ($rows as $r) {
        $n = (string)$r['name'];
        $used[strtolower($n)] = true;
        if (preg_match($re, $n, $m)) {
            $num = (int)$m[1];
            if ($num > $max) $max = $num;
        }
    }
    $next = $max + 1;
    do {
        $candidate = sprintf('%s%03d', $prefix, $next++);
    } while (isset($used[strtolower($candidate)]));
    return $candidate;
}

function poolSave(array $in, int $actorUid = 0, bool $isAdmin = true): int {
    ensurePoolOwnerColumn();
    $id = (int)($in['id'] ?? 0);
    $name = trim((string)($in['name'] ?? ''));
    $mode = $isAdmin ? (string)($in['mode'] ?? 'muse_cookie') : 'muse_cookie';
    check(in_array($mode, ['muse_cookie', 'muse_api'], true), '仅支持 muse_cookie 或 muse_api 模式');
    if ($name === '' && $id === 0) {
        $name = poolNextDefaultName($mode === 'muse_cookie' ? 'muse' : 'api');
    }
    check($id > 0 || ($name !== '' && strlen($name) <= 64), '账号名称不超过 64 字符');
    $baseUrl = $isAdmin
        ? poolValidateBaseUrl((string)($in['base_url'] ?? ''), $mode === 'muse_cookie' ? 'https://muse.ai' : 'http://127.0.0.1:18610')
        : 'https://muse.ai';
    $proxy = poolValidateProxy((string)($in['proxy'] ?? ''));
    $maxConc = (int)($in['max_concurrency'] ?? 1);
    check($maxConc >= 1 && $maxConc <= ($isAdmin ? 10 : 5), $isAdmin ? '单号最大并发需在 1–10 之间' : '单号最大并发需在 1–5 之间');

    // Ownership: non-admin always owns their accounts; admin chooses shared (0) or personal ($actorUid)
    $scope = (string)($in['scope'] ?? ($isAdmin ? 'shared' : 'mine'));
    $ownerId = $isAdmin ? ($scope === 'mine' ? $actorUid : 0) : $actorUid;

    $cookieInput = poolNormalizeCookie((string)($in['cookie'] ?? ''));
    $apiKeyInput = $isAdmin ? trim((string)($in['api_key'] ?? '')) : '';

    if ($id > 0) {
        $old = poolGet($id);
        check((bool)$old, '号池账号不存在');
        if ($name === '') $name = (string)$old['name'];
        check(strlen($name) <= 64, '账号名称不超过 64 字符');
        check(!str_starts_with($old['mode'] ?? '', 'model_'), '请从模型列表编辑');
        if (!$isAdmin) {
            check((int)$old['owner_id'] === $actorUid, '无权编辑他人账号');
            $ownerId = $actorUid;
        } elseif (!array_key_exists('scope', $in)) {
            $ownerId = (int)$old['owner_id'];
        }
        if ($mode !== $old['mode'] || $baseUrl !== $old['base_url']) {
            check($mode === 'muse_cookie' ? $cookieInput !== '' : $apiKeyInput !== '', '变更服务地址或接入方式时请重新输入凭据');
        }
        $cookie = $cookieInput !== '' ? $cookieInput : (string)$old['cookie'];
        $apiKey = $apiKeyInput !== '' ? $apiKeyInput : (string)$old['api_key'];
        if ($mode === 'muse_cookie') {
            check(count(poolParseCookiePairs($cookie)) > 0, '请填写有效的 Muse Cookie（如 hatch_sess=...; hatch_vml=...）');
        } else {
            check($apiKey !== '', 'API 模式必须填写 API Key');
        }
        if ($mode === 'muse_cookie') $apiKey = ''; else $cookie = '';
        $credUpdated = $mode === 'muse_cookie' ? ($cookieInput !== '' && $cookieInput !== (string)$old['cookie']) : ($apiKeyInput !== '' && $apiKeyInput !== (string)$old['api_key']);
        $defaultStatus = ($credUpdated && in_array($old['status'], ['invalid', 'cooldown'], true)) ? 'active' : (string)$old['status'];
        $status = $isAdmin ? (string)($in['status'] ?? $defaultStatus) : $defaultStatus;
        check(in_array($status, ['active', 'cooldown', 'disabled', 'invalid'], true), '无效的账号状态');
        if ($credUpdated && $status === 'active') {
            query(
                "UPDATE muse_accounts SET owner_id=?, name=?, mode=?, base_url=?, cookie=?, api_key=?, proxy=?, max_concurrency=?, status='active', fail_count=0, cooldown_until=NULL, last_error='', updated_at=" . nowSql() . ' WHERE id=?',
                $ownerId, $name, $mode, $baseUrl, $cookie, $apiKey, $proxy, $maxConc, $id
            );
        } else {
            query(
                'UPDATE muse_accounts SET owner_id=?, name=?, mode=?, base_url=?, cookie=?, api_key=?, proxy=?, max_concurrency=?, status=?, updated_at=' . nowSql() . ' WHERE id=?',
                $ownerId, $name, $mode, $baseUrl, $cookie, $apiKey, $proxy, $maxConc, $status, $id
            );
        }
        return $id;
    }

    if ($mode === 'muse_cookie') {
        check(count(poolParseCookiePairs($cookieInput)) > 0, '请填写有效的 Muse Cookie（如 hatch_sess=...; hatch_vml=...）');
    } else {
        check($apiKeyInput !== '', 'API 模式必须填写 API Key');
    }
    query(
        'INSERT INTO muse_accounts(owner_id, name, mode, base_url, cookie, api_key, proxy, max_concurrency, status) VALUES(?,?,?,?,?,?,?,?,?)',
        $ownerId, $name, $mode, $baseUrl, $cookieInput, $apiKeyInput, $proxy, $maxConc, 'active'
    );
    return (int)db()->lastInsertId();
}

function poolImport(string $text, string $mode = 'muse_cookie', string $defaultBaseUrl = '', int $maxConc = 1, int $actorUid = 0, bool $isAdmin = true, string $scope = 'shared'): array {
    ensurePoolOwnerColumn();
    if (!$isAdmin) {
        $mode = 'muse_cookie';
        $defaultBaseUrl = 'https://muse.ai';
        $scope = 'mine';
    }
    check(in_array($mode, ['muse_cookie', 'muse_api'], true), '导入模式无效');
    check($maxConc >= 1 && $maxConc <= ($isAdmin ? 10 : 5), '并发数超出允许范围');
    $lines = preg_split('/\r?\n/', trim($text)) ?: [];
    $imported = 0;
    $updated = 0;
    $errors = [];
    foreach ($lines as $idx => $rawLine) {
        $line = trim($rawLine);
        if ($line === '' || str_starts_with($line, '#')) continue;
        try {
            $parts = array_map('trim', explode('|', $line));
            if ($mode === 'muse_cookie') {
                if (count($parts) === 1) {
                    $name = poolNextDefaultName('muse');
                    $cookie = $parts[0];
                    $proxy = '';
                } else {
                    $name = $parts[0] !== '' ? $parts[0] : poolNextDefaultName('muse');
                    $cookie = $parts[1] ?? '';
                    $proxy = $parts[2] ?? '';
                }
                $existingRow = query('SELECT id, owner_id FROM muse_accounts WHERE name=?', $name)->fetch();
                if ($existingRow && !$isAdmin && (int)$existingRow['owner_id'] !== $actorUid) {
                    throw new DomainException('名称已被占用，请更换账号名');
                }
                $existing = $existingRow ? (int)$existingRow['id'] : 0;
                poolSave([
                    'id' => $existing,
                    'name' => $name,
                    'mode' => 'muse_cookie',
                    'base_url' => $defaultBaseUrl ?: 'https://muse.ai',
                    'cookie' => $cookie,
                    'proxy' => $proxy,
                    'max_concurrency' => $maxConc,
                    'status' => 'active',
                    'scope' => $scope,
                ], $actorUid, $isAdmin);
                $existing ? $updated++ : $imported++;
            } else {
                check(count($parts) >= 2, 'API 批量格式：名称 | URL | Key | 代理(可选)，或 URL | Key');
                if (str_starts_with($parts[0], 'http://') || str_starts_with($parts[0], 'https://')) {
                    $name = poolNextDefaultName('api');
                    $url = $parts[0];
                    $key = $parts[1] ?? '';
                    $proxy = $parts[2] ?? '';
                } else {
                    $name = $parts[0] !== '' ? $parts[0] : poolNextDefaultName('api');
                    $url = $parts[1] ?? $defaultBaseUrl;
                    $key = $parts[2] ?? '';
                    $proxy = $parts[3] ?? '';
                }
                $existing = (int)(query('SELECT id FROM muse_accounts WHERE name=?', $name)->fetchColumn() ?: 0);
                poolSave([
                    'id' => $existing,
                    'name' => $name,
                    'mode' => 'muse_api',
                    'base_url' => $url,
                    'api_key' => $key,
                    'proxy' => $proxy,
                    'max_concurrency' => $maxConc,
                    'status' => 'active',
                    'scope' => $scope,
                ], $actorUid, $isAdmin);
                $existing ? $updated++ : $imported++;
            }
        } catch (Throwable $e) {
            $errors[] = '第 ' . ($idx + 1) . ' 行：' . $e->getMessage();
        }
    }
    return ['imported' => $imported, 'updated' => $updated, 'errors' => $errors];
}

function poolGet(int $id): ?array {
    ensurePoolOwnerColumn();
    $row = query('SELECT * FROM muse_accounts WHERE id=?', $id)->fetch();
    return $row ?: null;
}

function poolList(bool $maskSecrets = true, ?int $onlyOwnerId = null): array {
    ensurePoolOwnerColumn();
    query("UPDATE muse_accounts SET status='active', cooldown_until=NULL WHERE status='cooldown' AND cooldown_until IS NOT NULL AND cooldown_until<=" . nowSql());
    if ($onlyOwnerId !== null) {
        $rows = query(
            "SELECT a.*, u.name AS owner_name FROM muse_accounts a LEFT JOIN users u ON u.id=a.owner_id
             WHERE a.owner_id=? AND a.mode IN ('muse_cookie','muse_api') ORDER BY a.id DESC",
            $onlyOwnerId
        )->fetchAll();
    } else {
        $rows = query('SELECT a.*, u.name AS owner_name FROM muse_accounts a LEFT JOIN users u ON u.id=a.owner_id ORDER BY a.id DESC')->fetchAll();
    }
    $stats = ['total' => 0, 'active' => 0, 'cooldown' => 0, 'invalid' => 0, 'disabled' => 0, 'active_jobs' => 0, 'capacity' => 0];
    foreach ($rows as &$r) {
        $r['owner_id'] = (int)($r['owner_id'] ?? 0);
        $isPool = in_array($r['mode'], ['muse_cookie', 'muse_api'], true);
        if ($isPool) {
            $stats['total']++;
            $st = $r['status'];
            if (isset($stats[$st])) $stats[$st]++;
            $stats['active_jobs'] += (int)$r['active_jobs'];
            if ($st === 'active') $stats['capacity'] += (int)$r['max_concurrency'];
        }
        $pairs = poolParseCookiePairs((string)$r['cookie']);
        $r['has_hatch_sess'] = isset($pairs['hatch_sess']);
        $r['has_hatch_vml'] = isset($pairs['hatch_vml']);
        if ($maskSecrets) {
            $r['cookie_preview'] = poolMaskSecret((string)$r['cookie']);
            $r['api_key_preview'] = poolMaskSecret((string)$r['api_key']);
            unset($r['cookie'], $r['api_key']);
        }
    }
    unset($r);
    return ['stats' => $stats, 'accounts' => $rows];
}

function poolToggle(int $id, bool $enable): void {
    $acc = poolGet($id);
    check((bool)$acc, '号池账号不存在');
    if ($enable) {
        query("UPDATE muse_accounts SET status='active', cooldown_until=NULL, fail_count=0, updated_at=" . nowSql() . ' WHERE id=?', $id);
    } else {
        query("UPDATE muse_accounts SET status='disabled', cooldown_until=NULL, updated_at=" . nowSql() . ' WHERE id=?', $id);
    }
}

function poolResetAccount(int $id): void {
    $acc = poolGet($id);
    check((bool)$acc, '号池账号不存在');
    query(
        "UPDATE muse_accounts SET status='active', cooldown_until=NULL, fail_count=0,
         active_jobs=(SELECT COUNT(*) FROM jobs WHERE account_id=? AND state IN ('running','poll')),
         last_error='', updated_at=" . nowSql() . ' WHERE id=?',
        $id, $id
    );
}

function poolDelete(int $id): void {
    check(!str_starts_with(poolGet($id)['mode'] ?? '', 'model_'), '在线模型请使用停用功能');
    $busy = query("SELECT id FROM jobs WHERE account_id=? AND state IN ('queued','running','poll') LIMIT 1", $id)->fetchColumn();
    check(!$busy, '该账号仍有进行中的任务，请等待完成后再删除');
    check(query('DELETE FROM muse_accounts WHERE id=?', $id)->rowCount() === 1, '号池账号不存在');
}

function poolUpdateCookie(int $id, string $newCookie): void {
    query('UPDATE muse_accounts SET cookie=?, updated_at=' . nowSql() . ' WHERE id=?', $newCookie, $id);
}

function poolTokenSecret(): string {
    $env = trim((string)(getenv('MUSE_TOKEN_SECRET') ?: appConfig('token_secret', '')));
    if ($env !== '') return $env;
    ensureSettingsTable();
    $val = query("SELECT v FROM muse_settings WHERE k='pool_token_secret'")->fetchColumn();
    if (is_string($val) && strlen($val) >= 32) return $val;
    $secret = bin2hex(random_bytes(32));
    if (isSqlite()) {
        query("INSERT OR IGNORE INTO muse_settings(k,v,updated_at) VALUES('pool_token_secret',?,datetime('now'))", $secret);
    } else {
        query("INSERT IGNORE INTO muse_settings(k,v) VALUES('pool_token_secret',?)", $secret);
    }
    $stored = query("SELECT v FROM muse_settings WHERE k='pool_token_secret'")->fetchColumn();
    return is_string($stored) && strlen($stored) >= 32 ? $stored : $secret;
}

function poolIssueImportToken(int $uid, bool $isAdmin, string $scope = 'mine'): array {
    $scope = ($isAdmin && $scope === 'shared') ? 'shared' : 'mine';
    $exp = time() + 1800;
    $body = rtrim(strtr(base64_encode(json_encode([
        'u' => $uid,
        'a' => $isAdmin ? 1 : 0,
        's' => $scope,
        'e' => $exp,
    ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    $sig = hash_hmac('sha256', $body, poolTokenSecret());
    return ['token' => $body . '.' . $sig, 'expires_in' => 1800, 'scope' => $scope];
}

function poolVerifyImportToken(string $token): array {
    $parts = explode('.', trim($token), 2);
    check(count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '', '导号口令格式无效');
    $expected = hash_hmac('sha256', $parts[0], poolTokenSecret());
    check(hash_equals($expected, $parts[1]), '导号口令无效或已失效');
    $raw = base64_decode(strtr($parts[0], '-_', '+/'), true);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    check(is_array($data) && !empty($data['u']) && !empty($data['e']), '导号口令内容无效');
    check((int)$data['e'] >= time(), '导号口令已过期，请在页面重新生成');
    $u = query('SELECT id, admin FROM users WHERE id=?', (int)$data['u'])->fetch();
    check((bool)$u, '关联用户不存在');
    $isAdmin = !empty($u['admin']) && !empty($data['a']);
    $scope = ($isAdmin && ($data['s'] ?? '') === 'shared') ? 'shared' : 'mine';
    return ['uid' => (int)$u['id'], 'admin' => $isAdmin, 'scope' => $scope];
}

function poolResetActiveJobs(): void {
    query('UPDATE muse_accounts SET active_jobs=0 WHERE active_jobs<>0');
}

function poolAcquire(array $excludeIds = [], int $modelId = 0, bool $textOnly = false, int $ownerId = 0): ?array {
    ensurePoolOwnerColumn();
    beginWriteTransaction();
    try {
        query("UPDATE muse_accounts SET status='active', cooldown_until=NULL WHERE status='cooldown' AND cooldown_until IS NOT NULL AND cooldown_until<=" . nowSql());
        $params = [];
        $notIn = '';
        $excludeIds = array_values(array_filter(array_map('intval', $excludeIds), static fn($v) => $v > 0));
        if ($excludeIds) {
            $notIn = ' AND id NOT IN (' . implode(',', array_fill(0, count($excludeIds), '?')) . ')';
            $params = $excludeIds;
        }
        if ($modelId) {
            $notIn .= " AND id=$modelId";
        } else {
            $notIn .= " AND mode IN ('muse_cookie','muse_api') AND owner_id=?";
            $params[] = $ownerId;
        }
        $sql = "SELECT * FROM muse_accounts WHERE status='active' AND active_jobs < max_concurrency$notIn
                ORDER BY active_jobs ASC, COALESCE(last_used_at, '1970-01-01 00:00:00') ASC, id ASC LIMIT 1" . forUpdateSql();
        $acc = query($sql, ...$params)->fetch();
        if (!$acc) {
            db()->commit();
            return null;
        }
        query(
            'UPDATE muse_accounts SET active_jobs=active_jobs+1, last_used_at=' . nowSql() . ', updated_at=' . nowSql() . ' WHERE id=?',
            (int)$acc['id']
        );
        db()->commit();
        $acc['active_jobs'] = (int)$acc['active_jobs'] + 1;
        return $acc;
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

function poolRelease(int $accountId, bool $ok = true, ?string $error = null, ?string $errorKind = null): void {
    $acc = poolGet($accountId);
    if (!$acc) return;
    if ($ok) {
        query(
            "UPDATE muse_accounts SET active_jobs=CASE WHEN active_jobs>0 THEN active_jobs-1 ELSE 0 END,
             fail_count=0, total_ok=total_ok+1, last_error='', status=CASE WHEN status='disabled' THEN 'disabled' ELSE 'active' END,
             cooldown_until=NULL, updated_at=" . nowSql() . ' WHERE id=?',
            $accountId
        );
        return;
    }
    $msg = mb_substr(trim((string)$error), 0, 500);
    $fails = (int)$acc['fail_count'] + 1;
    if ($errorKind === 'auth') {
        query(
            "UPDATE muse_accounts SET active_jobs=CASE WHEN active_jobs>0 THEN active_jobs-1 ELSE 0 END,
             fail_count=?, total_fail=total_fail+1, status='invalid', cooldown_until=NULL, last_error=?, updated_at=" . nowSql() . ' WHERE id=?',
            $fails, $msg, $accountId
        );
        return;
    }
    if ($errorKind === 'rate_limit') {
        $sec = min(1800, 60 * (1 << min(4, $fails - 1)));
        query(
            "UPDATE muse_accounts SET active_jobs=CASE WHEN active_jobs>0 THEN active_jobs-1 ELSE 0 END,
             fail_count=?, total_fail=total_fail+1, status='cooldown', cooldown_until=" . futureSql($sec) . ', last_error=?, updated_at=' . nowSql() . ' WHERE id=?',
            $fails, $msg, $accountId
        );
        return;
    }
    if ($errorKind === 'fatal') {
        // Content policy or bad prompt: do not punish account health
        query(
            'UPDATE muse_accounts SET active_jobs=CASE WHEN active_jobs>0 THEN active_jobs-1 ELSE 0 END, updated_at=' . nowSql() . ' WHERE id=?',
            $accountId
        );
        return;
    }
    // Transient network / 5xx error: short cooldown so failover picks another account
    $sec = $fails >= 5 ? 180 : 30;
    query(
        "UPDATE muse_accounts SET active_jobs=CASE WHEN active_jobs>0 THEN active_jobs-1 ELSE 0 END,
         fail_count=?, total_fail=total_fail+1, status='cooldown', cooldown_until=" . futureSql($sec) . ', last_error=?, updated_at=' . nowSql() . ' WHERE id=?',
        $fails, $msg, $accountId
    );
}
