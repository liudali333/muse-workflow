<?php
declare(strict_types=1);

require __DIR__ . '/core.php';
require __DIR__ . '/pool.php';
require __DIR__ . '/muse_client.php';

check(PHP_SAPI === 'cli', 'worker 仅支持 CLI 运行');
check(extension_loaded('curl'), '请启用 PHP curl 扩展');

if (isSqlite()) {
    ensureSqliteSchema();
}

function childPhpCommand(int $jobId): array {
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
    $cmd[] = '--job';
    $cmd[] = (string)$jobId;
    return $cmd;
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
                db()->beginTransaction();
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
        check(($bound['mode'] ?? '') === 'model_'.$j['kind'] && in_array($bound['status'], ['active','cooldown'], true), '所选模型已停用，请核对并退款');
    }
    $sourcePath = resolveSourceImagePath($j);
    $tried = [];
    $lastError = '号池暂无可用账号';
    $maxAttempts = $modelId ? 1 : max(1, MAX_JOB_ATTEMPTS);

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        $account = poolAcquire($tried, $modelId, $j['kind']==='text');
        if (!$account) {
            if (!$tried) {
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
                db()->beginTransaction();
                refund($jobId, 'running', $lastError);
                db()->commit();
                return;
            }
            // Otherwise continue loop to failover to next healthy account
        }
    }

    // All attempts failed -> auto-refund with clear error
    db()->beginTransaction();
    refund($jobId, 'running', $modelId ? $lastError : '已切换 ' . count($tried) . ' 个账号仍失败：' . $lastError);
    db()->commit();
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
query("UPDATE jobs SET poll_started_at=" . nowSql() . ", updated=updated WHERE state='poll' AND poll_started_at IS NULL");
$maxWorkers = max(1, (int)(getenv('MUSE_MAX_WORKERS') ?: appConfig('muse_max_workers', 6)));
$children = []; // jobId => ['proc' => resource, 'pipes' => array, 'started' => int]
$lastKeepAlive = 0;
$childTimeout = max(60, (int)(getenv('MUSE_CHILD_TIMEOUT') ?: 900));
$idleDelay = 500000;

fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] Muse pool worker started (max concurrency: $maxWorkers)\n");

while (true) {
    // 1. Reap finished child processes
    foreach ($children as $jid => $info) {
        $st = proc_get_status($info['proc']);
        if ($st['running'] && time() - $info['started'] >= $childTimeout) {
            proc_terminate($info['proc'], 9);
            continue; // Wait for confirmed exit before releasing capacity.
        }
        if (!$st['running']) {
            $err = stream_get_contents($info['pipes'][2]);
            fclose($info['pipes'][1]);
            fclose($info['pipes'][2]);
            proc_close($info['proc']);
            if ($err) error_log(trim($err));
            unset($children[$jid]);
            $reason = time() - $info['started'] >= $childTimeout ? '执行超时' : '子进程异常退出';
            $changed = query("UPDATE jobs SET state='review', error=?, updated=" . nowSql() . " WHERE id=? AND state='running'",
                $reason . '，请核对上游结果', $jid)->rowCount();
            if ($changed) syncPoolActiveJobs();
        }
    }

    // 2. Auto-refund queued jobs whose upstream image failed or entered review
    $orphans = query("SELECT j.id FROM jobs j JOIN jobs s ON j.source_id=s.id WHERE j.state='queued' AND s.state IN ('failed','review') LIMIT 10")->fetchAll();
    foreach ($orphans as $o) {
        try {
            db()->beginTransaction();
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
            db()->beginTransaction();
            refund((int)$to['id'], 'poll', '视频生成超过 ' . (int)(VIDEO_POLL_TIMEOUT / 60) . ' 分钟未完成，已超时退分');
            db()->commit();
            if (!empty($to['account_id'])) {
                poolRelease((int)$to['account_id'], false, '视频轮询超时', 'transient');
            }
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
        }
    }

    // 4. Periodic keep-alive for active muse_cookie accounts every 30 minutes
    if (time() - $lastKeepAlive >= 1800) {
        $lastKeepAlive = time();
        $staleAccs = query("SELECT * FROM muse_accounts WHERE mode='muse_cookie' AND status='active' AND (last_check_at IS NULL OR last_check_at < " . agoSql(1800) . ') LIMIT 5')->fetchAll();
        foreach ($staleAccs as $acc) {
            try {
                museCheckAccount($acc);
            } catch (Throwable $e) {
                error_log('keepalive account #' . $acc['id'] . ' ' . $e->getMessage());
            }
        }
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
                (j.account_id IS NULL AND EXISTS (SELECT 1 FROM muse_accounts a WHERE a.mode IN ('muse_cookie','muse_api') AND (j.kind<>'text' OR a.mode='muse_api') AND a.status='active' AND a.active_jobs<a.max_concurrency))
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

            $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $proc = proc_open(childPhpCommand($jid), $spec, $pipes, __DIR__);
            if (is_resource($proc)) {
                fclose($pipes[0]);
                stream_set_blocking($pipes[1], false);
                stream_set_blocking($pipes[2], false);
                $children[$jid] = ['proc' => $proc, 'pipes' => $pipes, 'started' => time()];
            } else {
                query("UPDATE jobs SET state=?, updated=" . nowSql() . ' WHERE id=?', $row['state'], $jid);
            }
        }
    }

    $idleDelay = ($children || !empty($ready)) ? 500000 : min(2000000, $idleDelay * 2);
    usleep($idleDelay);
}
