<?php
declare(strict_types=1);

require __DIR__ . '/core.php';
require __DIR__ . '/pool.php';
require __DIR__ . '/muse_client.php';

check(PHP_SAPI === 'cli', 'worker 仅支持 CLI 运行');
check(extension_loaded('curl'), '请启用 PHP curl 扩展');
check(function_exists('proc_open'), 'PHP CLI 已禁用 proc_open，请在 php.ini 的 disable_functions 中移除 proc_open');

if (isSqlite()) {
    ensureSqliteSchema();
}
ensurePoolOwnerColumn();

function childPhpCommand(array $args): array {
    $cmd = [PHP_BINARY];
    if (php_ini_loaded_file() === false) {
        $extDir = ini_get('extension_dir');
        if ($extDir) {
            $cmd[] = '-d';
            $cmd[] = 'extension_dir=' . $extDir;
        }
        foreach (['pdo_sqlite', 'pdo_mysql', 'curl', 'mbstring', 'fileinfo', 'openssl'] as $ext) {
            if (extension_loaded($ext)) {
                $cmd[] = '-d';
                $cmd[] = 'extension=' . $ext;
            }
        }
    }
    $cmd[] = __FILE__;
    foreach ($args as $arg) {
        $cmd[] = (string)$arg;
    }
    return $cmd;
}

function spawnWorkerChild(array $args): ?array {
    $nullDev = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $errFile = sys_get_temp_dir() . '/muse_worker_' . bin2hex(random_bytes(6)) . '.err';
    $spec = [
        0 => ['file', $nullDev, 'r'],
        1 => ['file', $nullDev, 'w'],
        2 => ['file', $errFile, 'w'],
    ];
    $proc = proc_open(childPhpCommand($args), $spec, $pipes, __DIR__);
    if (!is_resource($proc)) {
        @unlink($errFile);
        return null;
    }
    return ['proc' => $proc, 'errFile' => $errFile, 'started' => time()];
}

function collectChildError(array $info): string {
    $err = is_file($info['errFile']) ? trim((string)@file_get_contents($info['errFile'])) : '';
    @unlink($info['errFile']);
    return $err;
}

function syncPoolActiveJobs(): void {
    query("UPDATE muse_accounts SET active_jobs=(SELECT COUNT(*) FROM jobs WHERE jobs.account_id=muse_accounts.id AND jobs.state IN ('running','poll'))");
}

function resolveSourceImagePath(array $job): ?string {
    if (empty($job['source_id'])) return null;
    $src = query('SELECT * FROM jobs WHERE id=? AND owner=?', (int)$job['source_id'], (int)$job['owner'])->fetch();
    check($src && $src['state'] === 'done', '上游参考图尚未完成');
    if (!empty($src['local_media'])) {
        $local = localMediaFile((string)$src['local_media']);
        if (is_file($local) && filesize($local) > 0) return $local;
    }
    check(!empty($src['media']), '上游参考图媒体地址为空');
    $srcAcc = !empty($src['account_id']) ? poolGet((int)$src['account_id']) : null;
    if (!$srcAcc) {
        $srcAcc = ['mode' => 'muse_api', 'base_url' => getenv('MUSE_URL') ?: 'http://127.0.0.1:18610', 'api_key' => getenv('MUSE_KEY') ?: '', 'cookie' => '', 'proxy' => ''];
    }
    $localName = museDownloadMedia($srcAcc, (string)$src['media'], (int)$src['id'], 'image');
    query('UPDATE jobs SET local_media=? WHERE id=?', $localName, (int)$src['id']);
    return localMediaFile($localName);
}

function executeJob(int $jobId): void {
    $j = query('SELECT * FROM jobs WHERE id=?', $jobId)->fetch();
    if (!$j || $j['state'] !== 'running') return;

    // Case 1: Polling an existing async remote video task on its bound account
    if (!empty($j['remote'])) {
        $accId = (int)$j['account_id'];
        $account = $accId > 0 ? poolGet($accId) : null;
        if (!$account) {
            query("UPDATE jobs SET state='review', error=?, updated=" . nowSql() . " WHERE id=? AND state='running'", '绑定的号池账号不存在，无法轮询视频状态', $jobId);
            return;
        }
        try {
            $res = musePollVideo($account, (string)$j['remote']);
            if ($res['status'] === 'processing') {
                query("UPDATE jobs SET state='poll', updated=" . nowSql() . ' WHERE id=?', $jobId);
                return;
            }
            if ($res['status'] === 'failed') {
                beginWriteTransaction();
                refund($jobId, 'running', (string)($res['error'] ?? '上游视频生成失败'));
                db()->commit();
                poolRelease($accId, true);
                return;
            }
            $localName = museDownloadMedia($account, (string)$res['media_url'], $jobId, 'video');
            query(
                "UPDATE jobs SET state='done', media=?, local_media=?, error=NULL, updated=" . nowSql() . ' WHERE id=?',
                (string)$res['media_url'], $localName, $jobId
            );
            poolRelease($accId, true);
            return;
        } catch (MuseApiException $e) {
            if ($e->kind === 'auth') {
                poolRelease($accId, false, $e->getMessage(), 'auth');
                query("UPDATE jobs SET state='review', error=?, updated=" . nowSql() . " WHERE id=? AND state='running'", '轮询时账号失效：' . $e->getMessage(), $jobId);
                return;
            }
            // Transient poll error: keep polling until VIDEO_POLL_TIMEOUT
            query("UPDATE jobs SET state='poll', error=?, updated=" . nowSql() . ' WHERE id=?', mb_substr($e->getMessage(), 0, 500), $jobId);
            return;
        }
    }

    // Case 2: Initial submission with automatic multi-account failover retry
    $bound = !empty($j['account_id']) ? poolGet((int)$j['account_id']) : null;
    $modelId = str_starts_with($bound['mode'] ?? '', 'model_') ? (int)$bound['id'] : 0;
    if ($modelId) {
        if (($bound['mode'] ?? '') !== 'model_' . $j['kind'] || !in_array($bound['status'], ['active', 'cooldown'], true)) {
            beginWriteTransaction();
            refund($jobId, 'running', '所选模型已停用或不可用，已自动退分');
            db()->commit();
            return;
        }
    }
    $sourcePath = resolveSourceImagePath($j);
    $poolOwnerId = (!$modelId && (int)$j['cost'] === 0) ? (int)$j['owner'] : 0;
    $tried = [];
    $lastError = $poolOwnerId > 0 ? '您的个人号池暂无可用账号' : '公共号池暂无可用账号';
    $maxAttempts = $modelId ? 1 : max(1, MAX_JOB_ATTEMPTS);

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        $account = poolAcquire($tried, $modelId, $j['kind'] === 'text', $poolOwnerId);
        if (!$account) {
            if (!$tried) {
                // If personal pool has zero active/cooldown accounts left, fail cleanly instead of hanging in queued
                if ($poolOwnerId > 0 && !poolUserHasOwnAccount($poolOwnerId)) {
                    break;
                }
                // Pool temporarily busy or cooling down: re-queue without consuming attempt
                query("UPDATE jobs SET state='queued', error=?, updated=" . nowSql() . " WHERE id=? AND state='running'", '等待号池空闲槽位', $jobId);
                return;
            }
            break;
        }
        $accId = (int)$account['id'];
        $tried[] = $accId;
        query('UPDATE jobs SET account_id=?, attempts=attempts+1, error=NULL, updated=' . nowSql() . ' WHERE id=?', $accId, $jobId);

        try {
            $res = museSubmitJob($account, $j, $sourcePath);
            if ($res['state'] === 'poll') {
                query(
                    "UPDATE jobs SET state='poll', remote=?, poll_started_at=" . nowSql() . ", error=NULL, updated=" . nowSql() . ' WHERE id=?',
                    (string)$res['remote'], $jobId
                );
                return;
            }
            query(
                "UPDATE jobs SET state='done', media=?, local_media=?, error=NULL, updated=" . nowSql() . ' WHERE id=?',
                (string)$res['media_url'], (string)$res['local_media'], $jobId
            );
            poolRelease($accId, true);
            return;
        } catch (MuseApiException $e) {
            $lastError = '[' . $account['name'] . '] ' . $e->getMessage();
            error_log("job #$jobId attempt $attempt failed ($e->kind): $lastError");
            poolRelease($accId, false, $e->getMessage(), $e->kind);
            if ($e->kind === 'fatal') {
                beginWriteTransaction();
                refund($jobId, 'running', $lastError);
                db()->commit();
                return;
            }
            // Otherwise continue loop to failover to next healthy account
        }
    }

    // All attempts failed -> auto-refund with clear error
    beginWriteTransaction();
    $failMsg = $modelId
        ? $lastError
        : ($poolOwnerId > 0
            ? '您的个人账号不可用，请在「我的号池」检查或更新 Cookie：' . $lastError
            : '已切换 ' . count($tried) . ' 个账号仍失败：' . $lastError);
    refund($jobId, 'running', $failMsg);
    db()->commit();
}

function ensurePollColumn(): void {
    if (isSqlite()) return;
    try {
        query('SELECT poll_started_at FROM jobs WHERE 1=0');
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S22') throw $e;
        db()->exec('ALTER TABLE jobs ADD COLUMN poll_started_at DATETIME NULL, ADD INDEX idx_jobs_poll(state, poll_started_at)');
    }
}

// Diagnostic mode: php backend/worker.php --check
if (($argv[1] ?? '') === '--check') {
    $driver = db()->getAttribute(PDO::ATTR_DRIVER_NAME);
    $ws = workerStatus();
    $queued = (int)query("SELECT COUNT(*) FROM jobs WHERE board>0 AND state='queued'")->fetchColumn();
    $running = (int)query("SELECT COUNT(*) FROM jobs WHERE board>0 AND state IN ('running','poll')")->fetchColumn();
    $accs = query("SELECT id,name,mode,status,active_jobs,max_concurrency FROM muse_accounts WHERE mode IN ('muse_cookie','muse_api') ORDER BY id ASC")->fetchAll();
    $x25519Mode = function_exists('sodium_crypto_scalarmult') ? 'ext-sodium' : 'pure-php';
    $proxyCfg = trim((string)(getenv('MUSE_PROXY') ?: appConfig('muse_proxy', '')));
    echo "PHP: " . PHP_VERSION . " (" . PHP_SAPI . ")\n";
    echo "proc_open: " . (function_exists('proc_open') ? 'OK' : 'DISABLED') . "\n";
    echo "OpenSSL: " . (extension_loaded('openssl') ? 'OK' : 'MISSING') . " | X25519: $x25519Mode\n";
    echo "Hatch protocol: Pure PHP Noise WebSocket (无需 Chrome 或 Node.js)\n";
    echo "Global proxy: " . ($proxyCfg !== '' ? $proxyCfg : '(none)') . "\n";
    echo "DB driver: $driver\n";
    echo "Worker heartbeat: " . ($ws['alive'] ? "ALIVE (pid={$ws['pid']}, age={$ws['age']}s)" : 'OFFLINE (未运行 php backend/worker.php)') . "\n";
    echo "Jobs: queued=$queued, active=$running\n";
    echo "Pool accounts (" . count($accs) . "): " . json_encode($accs, JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
}

// Live probe mode: php backend/worker.php --probe
if (($argv[1] ?? '') === '--probe') {
    $acc = query("SELECT * FROM muse_accounts WHERE mode='muse_cookie' AND status<>'disabled' ORDER BY id ASC LIMIT 1")->fetch();
    check((bool)$acc, '未找到可用的 muse_cookie 账号');
    $info = hatchRequestJson($acc, 'GET', '/api/session?vm_state=live');
    echo "Session keys: " . implode(', ', array_keys($info)) . "\n";
    echo "status=" . (string)($info['status'] ?? '') . " vm_state=" . (string)($info['vm_state'] ?? '')
        . " vm_type=" . (string)($info['vm_type'] ?? '')
        . " vm_name_eq_id=" . (((string)($info['vm_name'] ?? '') === (string)($info['vm_id'] ?? '')) ? 'yes' : 'no')
        . " has_vm_id=" . (!empty($info['vm_id']) ? 'yes' : 'no')
        . " has_endpoint=" . (!empty($info['endpoint_url']) ? 'yes' : 'no') . "\n";
    $boot = hatchBootstrap($acc);
    echo "Bootstrap OK: vm_id={$boot['vm_id']}\n";
    $conn = new HatchConn($boot['ws_url'], museResolveProxy($acc, $boot['ws_url']));
    try {
        $conn->register();
        echo "Noise XX WebSocket + register OK!\n";
    } finally {
        $conn->close();
    }
    exit(0);
}

// Live text-stream probe: php backend/worker.php --probe-text
if (($argv[1] ?? '') === '--probe-text') {
    $acc = query("SELECT * FROM muse_accounts WHERE mode='muse_cookie' AND status<>'disabled' ORDER BY id ASC LIMIT 1")->fetch();
    check((bool)$acc, '未找到可用的 muse_cookie 账号');
    $boot = hatchBootstrap($acc);
    $conn = new HatchConn($boot['ws_url'], museResolveProxy($acc, $boot['ws_url']));
    try {
        $conn->register();
        $sid = bin2hex(random_bytes(16));
        $prompt = "请用中文写一段120字左右的雨夜重逢电影分镜，分3段，每段标序号1/2/3。";
        $ack = $conn->rpc('POST', '/chat/stream', [
            'items' => [['type' => 'text', 'text' => $prompt]],
            'message' => $prompt,
            'node_id' => $conn->nodeId(),
            'capabilities' => ['chat_cancel', 'delta_stream', 'custom_reactions', 'custom_reactions_facebook_thumbs_up_v1'],
            'session_id' => $sid,
            'timezone' => 'UTC',
            'metadata' => ['thread_is_dictation_used' => false],
        ], 25);
        echo "ACK status={$ack['status']} body=" . mb_substr($ack['body'], 0, 300) . "\n";
        foreach ([3, 5, 8] as $wait) {
            sleep($wait);
            $hist = $conn->rpc('GET', '/chat/history', ['limit' => 50, 'session_id' => $sid], 20);
            $p = json_decode($hist['body'], true);
            $evs = is_array($p) ? hatchHistoryEvents($p) : [];
            $summary = array_map(static function ($e) {
                $t = hatchEventText($e);
                return [
                    'event' => hatchEventName($e),
                    'keys' => array_keys($e),
                    'pkeys' => isset($e['payload']) && is_array($e['payload']) ? array_keys($e['payload']) : [],
                    'status' => $e['status'] ?? ($e['payload']['status'] ?? null),
                    'reply_to' => !empty($e['reply_to_message_id']) || !empty($e['payload']['reply_to_message_id']),
                    'len' => strlen($t),
                    'preview' => mb_substr($t, 0, 60),
                ];
            }, $evs);
            echo "[+{$wait}s] top_keys=" . implode(',', is_array($p) ? array_keys($p) : []) . " events=" . json_encode($summary, JSON_UNESCAPED_UNICODE) . "\n";
        }
    } finally {
        $conn->close();
    }
    exit(0);
}

// Sub-process mode: run periodic keep-alive without blocking coordinator
if (($argv[1] ?? '') === '--keepalive') {
    $staleAccs = query("SELECT * FROM muse_accounts WHERE mode='muse_cookie' AND status='active' AND (last_check_at IS NULL OR last_check_at < " . agoSql(1800) . ') LIMIT 5')->fetchAll();
    foreach ($staleAccs as $acc) {
        try {
            museCheckAccount($acc);
        } catch (Throwable $e) {
            error_log('keepalive account #' . $acc['id'] . ' ' . $e->getMessage());
        }
    }
    exit(0);
}

// Sub-process mode: execute a single job and exit
if (($argv[1] ?? '') === '--job' && isset($argv[2])) {
    $jobId = (int)$argv[2];
    try {
        executeJob($jobId);
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        error_log("job #$jobId fatal: " . $e->getMessage());
        query("UPDATE jobs SET state='review', error=?, updated=" . nowSql() . " WHERE id=? AND state='running'", mb_substr($e->getMessage(), 0, 500), $jobId);
        syncPoolActiveJobs();
    }
    exit(0);
}

// Coordinator single-instance lock
$lockFp = null;
if (isSqlite()) {
    $lockFile = mediaDir() . '/../worker.lock';
    $lockFp = fopen($lockFile, 'c+');
    check($lockFp !== false && flock($lockFp, LOCK_EX | LOCK_NB), 'worker 已运行');
} else {
    check((bool)query("SELECT GET_LOCK('muse_worker', 0)")->fetchColumn(), 'worker 已运行');
}

// Recover interrupted jobs from previous crash
query("UPDATE jobs SET state='review', error='Worker 重启中断，请管理员核对后退分或重试', updated=" . nowSql() . " WHERE state='running'");
syncPoolActiveJobs();

// Legacy polls have no reliable submission time. Give them a full window.
ensurePollColumn();
query("UPDATE jobs SET poll_started_at=" . nowSql() . ", updated=updated WHERE state='poll' AND poll_started_at IS NULL");
$maxWorkers = max(1, (int)(getenv('MUSE_MAX_WORKERS') ?: appConfig('muse_max_workers', 6)));
$children = []; // jobId => ['proc' => resource, 'errFile' => string, 'started' => int]
$keepAliveChild = null;
$lastKeepAlive = time();
$lastHeartbeat = 0;
$childTimeout = max(60, (int)(getenv('MUSE_CHILD_TIMEOUT') ?: 900));
$idleDelay = 500000;

touchWorkerHeartbeat($maxWorkers, 0);
fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] Muse pool worker started (max concurrency: $maxWorkers)\n");

while (true) {
    if (time() - $lastHeartbeat >= 5) {
        $lastHeartbeat = time();
        touchWorkerHeartbeat($maxWorkers, count($children));
    }
    // 1. Reap finished child processes
    foreach ($children as $jid => $info) {
        $st = proc_get_status($info['proc']);
        if ($st['running'] && time() - $info['started'] >= $childTimeout) {
            proc_terminate($info['proc'], 9);
            continue; // Wait for confirmed exit before releasing capacity.
        }
        if (!$st['running']) {
            proc_close($info['proc']);
            $err = collectChildError($info);
            if ($err !== '') error_log($err);
            unset($children[$jid]);
            $reason = time() - $info['started'] >= $childTimeout ? '执行超时' : '子进程异常退出';
            $changed = query("UPDATE jobs SET state='review', error=?, updated=" . nowSql() . " WHERE id=? AND state='running'",
                $reason . '，请核对上游结果', $jid)->rowCount();
            if ($changed) syncPoolActiveJobs();
        }
    }

    if ($keepAliveChild !== null) {
        $kst = proc_get_status($keepAliveChild['proc']);
        if ($kst['running'] && time() - $keepAliveChild['started'] >= 180) {
            proc_terminate($keepAliveChild['proc'], 9);
        } elseif (!$kst['running']) {
            proc_close($keepAliveChild['proc']);
            $kerr = collectChildError($keepAliveChild);
            if ($kerr !== '') error_log($kerr);
            $keepAliveChild = null;
        }
    }

    // 2. Auto-refund queued jobs whose upstream image permanently failed
    // Keep queued jobs waiting if upstream is in 'review' so admin retries still flow through.
    $orphans = query("SELECT j.id FROM jobs j JOIN jobs s ON j.source_id=s.id WHERE j.state='queued' AND s.state='failed' LIMIT 10")->fetchAll();
    foreach ($orphans as $o) {
        try {
            beginWriteTransaction();
            refund((int)$o['id'], 'queued', '上游图片任务未成功，已自动取消并退分');
            db()->commit();
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
        }
    }

    // 3. Timeout stuck video polls (> VIDEO_POLL_TIMEOUT seconds since upstream acceptance)
    $timedOut = query("SELECT id, account_id FROM jobs WHERE state='poll' AND poll_started_at < " . agoSql(VIDEO_POLL_TIMEOUT) . ' LIMIT 10')->fetchAll();
    foreach ($timedOut as $to) {
        try {
            beginWriteTransaction();
            refund((int)$to['id'], 'poll', '视频生成超过 ' . (int)(VIDEO_POLL_TIMEOUT / 60) . ' 分钟未完成，已超时退分');
            db()->commit();
            if (!empty($to['account_id'])) {
                poolRelease((int)$to['account_id'], false, '视频轮询超时', 'transient');
            }
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
        }
    }

    // 4. Periodic async keep-alive for active muse_cookie accounts every 30 minutes
    if ($keepAliveChild === null && time() - $lastKeepAlive >= 1800) {
        $lastKeepAlive = time();
        $keepAliveChild = spawnWorkerChild(['--keepalive']);
    }

    // 5. Dispatch ready jobs concurrently up to $maxWorkers
    $slots = $maxWorkers - count($children);
    if ($slots > 0) {
        // Recover expired cooldowns before checking availability
        query("UPDATE muse_accounts SET status='active', cooldown_until=NULL WHERE status='cooldown' AND cooldown_until IS NOT NULL AND cooldown_until<=" . nowSql());
        $hasFreeAccount = (bool)query("SELECT id FROM muse_accounts WHERE status='active' AND active_jobs < max_concurrency LIMIT 1")->fetchColumn();

        $conds = ["(j.state='poll' AND j.updated < " . agoSql(5) . ')'];
        if ($hasFreeAccount || !$children) {
            $conds[] = "(j.state='queued' AND (s.id IS NULL OR s.state='done') AND (
                (j.account_id IS NULL AND (
                    EXISTS (SELECT 1 FROM muse_accounts a WHERE a.mode IN ('muse_cookie','muse_api') AND a.owner_id=(CASE WHEN j.cost=0 THEN j.owner ELSE 0 END) AND a.status='active' AND a.active_jobs<a.max_concurrency)
                    OR (j.cost=0 AND NOT EXISTS (SELECT 1 FROM muse_accounts a WHERE a.mode IN ('muse_cookie','muse_api') AND a.owner_id=j.owner AND a.status IN ('active','cooldown')))
                ))
                OR (j.account_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM muse_accounts a WHERE a.id=j.account_id AND (a.status='cooldown' OR (a.status='active' AND a.active_jobs>=a.max_concurrency))))
            ))";
        }
        $ready = query(
            'SELECT j.id, j.state FROM jobs j LEFT JOIN jobs s ON j.source_id=s.id WHERE ' . implode(' OR ', $conds) . ' ORDER BY j.updated ASC, j.id ASC LIMIT ' . $slots
        )->fetchAll();

        foreach ($ready as $row) {
            $jid = (int)$row['id'];
            if (isset($children[$jid])) continue;
            $claimed = query("UPDATE jobs SET state='running', updated=" . nowSql() . ' WHERE id=? AND state=?', $jid, $row['state'])->rowCount();
            if ($claimed !== 1) continue;

            $child = spawnWorkerChild(['--job', $jid]);
            if ($child !== null) {
                $children[$jid] = $child;
            } else {
                error_log("failed to spawn child worker for job #$jid");
                query("UPDATE jobs SET state=?, error='Worker 启动子进程失败，请检查 proc_open 配置', updated=" . nowSql() . ' WHERE id=?', $row['state'], $jid);
            }
        }
    }

    $idleDelay = ($children || !empty($ready)) ? 500000 : min(2000000, $idleDelay * 2);
    usleep($idleDelay);
}
