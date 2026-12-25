<?php
declare(strict_types=1);

require __DIR__ . '/core.php';
require __DIR__ . '/mail.php';
require __DIR__ . '/graph.php';
require __DIR__ . '/models.php';
require __DIR__ . '/assets.php';
require __DIR__ . '/pay.php';
require __DIR__ . '/pool.php';
require __DIR__ . '/muse_client.php';

if (isSqlite()) {
    ensureSqliteSchema();
}

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'cookie_secure' => isHttpsRequest(),
    'use_strict_mode' => true,
]);
header('X-Content-Type-Options: nosniff');

function serveFileWithRange(string $filePath): void {
    check(is_file($filePath) && is_readable($filePath), '媒体文件不可用');
    $size = filesize($filePath);
    check($size !== false && $size > 0, '媒体文件为空');
    $mime = mimeFromExt($filePath);
    header('Content-Type: ' . $mime);
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, max-age=86400');

    $start = 0;
    $end = $size - 1;
    $status = 200;

    if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] !== '') $start = (int)$m[1];
        if ($m[2] !== '') $end = min($end, (int)$m[2]);
        if ($m[1] === '' && $m[2] !== '') {
            $suffix = (int)$m[2];
            $start = max(0, $size - $suffix);
            $end = $size - 1;
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            exit;
        }
        $status = 206;
    }

    $length = $end - $start + 1;
    http_response_code($status);
    if ($status === 206) {
        header("Content-Range: bytes $start-$end/$size");
    }
    header('Content-Length: ' . $length);

    $fp = fopen($filePath, 'rb');
    check($fp !== false, '无法打开媒体文件');
    if ($start > 0) fseek($fp, $start);
    $remaining = $length;
    while ($remaining > 0 && !feof($fp) && !connection_aborted()) {
        $chunk = fread($fp, min(65536, $remaining));
        if ($chunk === false || $chunk === '') break;
        echo $chunk;
        $remaining -= strlen($chunk);
        if (ob_get_level() > 0) ob_flush();
        flush();
    }
    fclose($fp);
    exit;
}

function findReusableImageJob(int $uid, int $boardId, array $step): ?int {
    $route = (int)($step['modelId'] ?? 0);
    $filter = $route ? "account_id=$route" : "NOT EXISTS (SELECT 1 FROM muse_accounts m WHERE m.id=jobs.account_id AND m.mode='model_image')";
    $assetSource = !empty($step['assetSource']) ? (int)$step['assetSource'] : null;
    $sourceCond = $assetSource !== null ? 'source_id=?' : 'source_id IS NULL';
    $sql = "SELECT id FROM jobs WHERE $filter AND $sourceCond AND owner=? AND board=? AND node=? AND state='done' AND kind='image' AND "
        . binaryEq('prompt') . ' AND ratio=? ORDER BY id DESC LIMIT 1';
    $args = $assetSource !== null
        ? [$assetSource, $uid, $boardId, $step['id'], $step['prompt'], $step['ratio']]
        : [$uid, $boardId, $step['id'], $step['prompt'], $step['ratio']];
    $found = query($sql, ...$args)->fetchColumn();
    return $found ? (int)$found : null;
}

function api(array $p): mixed {
    $op = (string)($p['op'] ?? '');
    if ($op === 'state' && empty($_SESSION['uid'])) return null;
    if ($op === 'logout') {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 3600,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => (bool)$params['secure'],
                'httponly' => (bool)$params['httponly'],
                'samesite' => $params['samesite'] ?: 'Lax',
            ]);
        }
        return session_destroy();
    }

    if ($op === 'pool_push_cookie') {
        $grant = poolVerifyImportToken((string)($p['token'] ?? ''));
        $reqName = trim((string)($p['name'] ?? ''));
        $existingId = 0;
        if ($reqName !== '') {
            ensurePoolOwnerColumn();
            $existingRow = query('SELECT id, owner_id, mode FROM muse_accounts WHERE name=?', $reqName)->fetch();
            if ($existingRow) {
                check(!str_starts_with((string)$existingRow['mode'], 'model_'), '名称已被在线模型占用，请更换名称');
                if (!$grant['admin']) {
                    check((int)$existingRow['owner_id'] === $grant['uid'], '名称已被占用，请更换账号名');
                }
                $existingId = (int)$existingRow['id'];
            }
        }
        $accId = poolSave([
            'id' => $existingId,
            'name' => $reqName,
            'mode' => 'muse_cookie',
            'scope' => $grant['scope'],
            'base_url' => 'https://muse.ai',
            'cookie' => (string)($p['cookie'] ?? ''),
            'proxy' => trim((string)($p['proxy'] ?? '')),
            'max_concurrency' => (int)($p['max_concurrency'] ?? 1),
        ], $grant['uid'], $grant['admin']);
        $saved = poolGet($accId);
        return ['ok' => true, 'id' => $accId, 'name' => (string)($saved['name'] ?? ''), 'updated' => $existingId > 0];
    }

    if ($op==='send_code') return sendSignupCode(emailAddress((string)($p['name']??'')));
    if (in_array($op, ['login', 'register', 'admin_login'], true)) {
        $name = trim((string)($p['name'] ?? ''));
        $pw = (string)($p['password'] ?? '');
        if ($op==='register'||str_contains($name,'@')) $name=emailAddress($name);
        else check((bool)preg_match('/^[\pL\d_-]{2,32}$/uD',$name),'请输入邮箱或原用户名');
        check(strlen($pw)>=8 && strlen($pw)<=72 && !str_contains($pw,chr(0)),'密码需 8–72 字节');
        if ($op==='register') {
            registerEmail($name,$pw,$p);
        } else {
            $ipKey = 'login_ip:' . clientIp();
            $userKey = 'login_user:' . strtolower($name);
            checkRateAvailable($ipKey, 25, '登录尝试过于频繁，请 15 分钟后再试');
            checkRateAvailable($userKey, 8, '该账号密码错误次数过多，请 15 分钟后再试');
        }
        $u = query('SELECT * FROM users WHERE name=?', $name)->fetch();
        if (!$u || !password_verify($pw, $u['hash'])) {
            if ($op !== 'register') {
                recordRateFailure($ipKey, 900);
                recordRateFailure($userKey, 900);
            }
            check(false, '用户名或密码错误');
        }
        if ($op === 'admin_login' && empty($u['admin'])) {
            recordRateFailure($ipKey, 900);
            recordRateFailure($userKey, 900);
            check(false, '该账号没有管理员权限');
        }
        if ($op !== 'register') {
            clearRateKey($userKey);
        }
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        return true;
    }

    $uid = (int)($_SESSION['uid'] ?? 0);
    session_write_close();
    $u = query('SELECT name,balance,admin FROM users WHERE id=?', $uid)->fetch();
    if ($op === 'admin_session') return $u && !empty($u['admin']) ? ['name'=>$u['name']] : null;
    if (!$u && $op === 'state') return null;
    check((bool)$u, '请登录');
    $u['admin'] = (int)$u['admin'];
    $u['balance'] = (int)$u['balance'];
    $id = (int)($p['id'] ?? 0);

    if (str_starts_with($op, 'admin_')) {
        check((bool)$u['admin'], '仅管理员可操作');
        require_once __DIR__.'/admin.php';
        return match ($op) {
            'admin_mail','admin_mail_test','admin_mail_save'=>mailAdmin($op,$p),
            'admin_dashboard'=>adminDashboard(),
            'admin_proxy_test'=>adminProxyTest(),
            'admin_mihomo_list'=>adminMihomoList(),
            'admin_mihomo_select'=>adminMihomoSelect($p),
            'admin_mihomo_test'=>adminMihomoTestGroup($p),
            'admin_page'=>adminPage($p),
            'admin_credit'=>adjustCredits($uid,$p),
            'admin_order_sync'=>queryWxOrder((string)($p['order'] ?? '')),
            'admin_pay_tiers'=>['tiers'=>payTiers()],
            'admin_pay_tiers_save'=>savePayTiers(is_array($p['tiers'] ?? null) ? $p['tiers'] : []),
            default=>throw new DomainException('未知管理操作')
        };
    }
    if ($op === 'model_save') {
        check((bool)$u['admin']);
        return saveOnlineModel($p);
    }
    if ($op === 'unpublish') {
        check((bool)$u['admin']);
        check(query('UPDATE boards SET shared=0,version=version+1 WHERE id=? AND shared=1 AND owner=?', $id, $uid)->rowCount() === 1);
        return true;
    }
    if ($op === 'pay') {
        return nativePay($uid, (float)($p['yuan'] ?? 0));
    }
    if ($op === 'pay_status') {
        return queryWxOrder((string)($p['order'] ?? ''), $uid);
    }

    if ($op === 'state') {
        $jobSql = $u['admin']
            ? 'SELECT j.id,j.node,j.state,j.cost,j.kind,j.prompt,j.ratio,j.duration,j.source_id,j.attempts,j.error,j.account_id,j.local_media,CASE WHEN j.kind=\'text\' THEN j.media END AS output,a.name AS account_name
               FROM jobs j LEFT JOIN muse_accounts a ON a.id=j.account_id WHERE j.owner=? AND j.board=? AND j.board>0 ORDER BY j.id DESC LIMIT 100'
            : 'SELECT id,node,state,cost,kind,prompt,ratio,duration,source_id,attempts,error,local_media,CASE WHEN kind=\'text\' THEN media END AS output FROM jobs WHERE owner=? AND board=? AND board>0 ORDER BY id DESC LIMIT 100';
        $compact = !empty($p['compact']);
        ensurePoolOwnerColumn();
        $poolStats = $u['admin'] ? query("SELECT COUNT(*) AS total, COUNT(CASE WHEN status='active' THEN 1 END) AS active FROM muse_accounts WHERE mode IN ('muse_cookie','muse_api')")->fetch() : null;
        $ownPool = query("SELECT COUNT(*) AS total, COUNT(CASE WHEN status='active' THEN 1 END) AS active, COUNT(CASE WHEN status IN ('active','cooldown') THEN 1 END) AS usable FROM muse_accounts WHERE owner_id=? AND mode IN ('muse_cookie','muse_api')", $uid)->fetch();
        $workerAlive = workerStatus()['alive'];
        $jobsList = query($jobSql, $uid, $id)->fetchAll();
        if (!$workerAlive && array_filter($jobsList, static fn($j) => in_array($j['state'], ['queued', 'poll'], true))) {
            ensureWorkerRunning();
            $workerAlive = workerStatus()['alive'];
        }
        return [
            'user' => $u,
            'prices' => PRICE,
            'pay_tiers' => $compact ? null : payTiers(),
            'worker_alive' => $workerAlive,
            'models' => $compact ? [] : onlineModels((bool)$u['admin']),
            'pool_stats' => $poolStats,
            'own_pool' => $ownPool,
            'boards' => $compact ? [] : query('SELECT id,title,shared,owner=? AS mine FROM boards WHERE owner=? OR shared=1 ORDER BY id DESC', $uid, $uid)->fetchAll(),
            'jobs' => $jobsList,
            'review' => !$compact && $u['admin'] ? query("SELECT id,cost,kind,error,account_id,remote,attempts FROM jobs WHERE state='review' ORDER BY id DESC LIMIT 50")->fetchAll() : [],
        ];
    }

    if ($op === 'job_cancel') {
        beginWriteTransaction();
        $j = query("SELECT id,owner,state FROM jobs WHERE id=? AND board>0" . forUpdateSql(), $id)->fetch();
        check((bool)$j && ((int)$j['owner'] === $uid || (bool)$u['admin']), '任务不存在或无权限');
        check($j['state'] === 'queued', '仅排队中的任务支持直接取消');
        refund($id, 'queued', (int)$j['owner'] === $uid ? '已取消排队，积分已退还' : '管理员取消排队，积分已退还');
        // Also cancel any downstream queued job waiting on this job
        $children = query("SELECT id FROM jobs WHERE source_id=? AND state='queued'" . forUpdateSql(), $id)->fetchAll();
        foreach ($children as $ch) {
            refund((int)$ch['id'], 'queued', '上游任务已取消，积分已退还');
        }
        return db()->commit();
    }

    // Pool management: admins manage all accounts; regular users manage their own free Muse cookies
    if (str_starts_with($op, 'pool_')) {
        $isAdmin = (bool)$u['admin'];
        if ($op === 'pool_token') {
            return poolIssueImportToken($uid, $isAdmin, (string)($p['scope'] ?? ($isAdmin ? 'shared' : 'mine')));
        }
        if ($op === 'pool_list') return poolList(true, $isAdmin ? null : $uid);
        if ($op === 'pool_save') return ['id' => poolSave($p, $uid, $isAdmin)];
        if ($op === 'pool_import') {
            return poolImport(
                (string)($p['text'] ?? ''),
                (string)($p['mode'] ?? 'muse_cookie'),
                (string)($p['base_url'] ?? ''),
                (int)($p['max_concurrency'] ?? 1),
                $uid,
                $isAdmin,
                (string)($p['scope'] ?? ($isAdmin ? 'shared' : 'mine'))
            );
        }
        if (in_array($op, ['pool_toggle', 'pool_reset', 'pool_delete', 'pool_check'], true)) {
            $acc = poolGet($id);
            check((bool)$acc, '号池账号不存在');
            if (!$isAdmin) {
                check((int)$acc['owner_id'] === $uid, '无权操作他人账号');
            }
            if ($op === 'pool_toggle') {
                poolToggle($id, (bool)($p['enable'] ?? true));
                return true;
            }
            if ($op === 'pool_reset') {
                poolResetAccount($id);
                return true;
            }
            if ($op === 'pool_delete') {
                poolDelete($id);
                return true;
            }
            check(!str_starts_with((string)$acc['mode'], 'model_'), '在线模型不参与号池测活，请通过实际生成验证');
            return museCheckAccount($acc);
        }
        if ($op === 'pool_check_all') {
            ensurePoolOwnerColumn();
            $rows = $isAdmin
                ? query("SELECT * FROM muse_accounts WHERE status<>'disabled' AND mode IN ('muse_cookie','muse_api') ORDER BY id ASC")->fetchAll()
                : query("SELECT * FROM muse_accounts WHERE owner_id=? AND status<>'disabled' AND mode IN ('muse_cookie','muse_api') ORDER BY id ASC", $uid)->fetchAll();
            $okCount = 0;
            $failCount = 0;
            foreach ($rows as $acc) {
                $r = museCheckAccount($acc);
                if (!empty($r['ok'])) $okCount++;
                else $failCount++;
            }
            return ['checked' => count($rows), 'ok' => $okCount, 'failed' => $failCount];
        }
        check(false, '未知的号池操作');
    }

    // Admin-only job review & refund operations
    if ($op === 'refund' || $op === 'job_retry' || $op === 'job_force_review') {
        check((bool)$u['admin'], '仅管理员可操作');
        if ($op === 'job_force_review') {
            beginWriteTransaction();
            $j = query("SELECT id,account_id,state FROM jobs WHERE id=? AND board>0 AND state IN ('running','poll')" . forUpdateSql(), $id)->fetch();
            check((bool)$j, '仅进行中的任务支持转为待核对');
            $ok = query(
                "UPDATE jobs SET state='review', error='管理员手动中断，请核对上游后重试或退分', updated=" . nowSql() . " WHERE id=? AND state IN ('running','poll')",
                $id
            )->rowCount() === 1;
            check($ok, '任务状态已变化，请刷新');
            if (!empty($j['account_id'])) {
                $accId = (int)$j['account_id'];
                query(
                    "UPDATE muse_accounts SET active_jobs=(SELECT COUNT(*) FROM jobs WHERE account_id=? AND state IN ('running','poll')) WHERE id=?",
                    $accId, $accId
                );
            }
            return db()->commit();
        }
        if ($op === 'refund') {
            beginWriteTransaction();
            refund($id, 'review', '管理员人工核对退款');
            return db()->commit();
        }
        beginWriteTransaction();
        $job = query("SELECT id,account_id FROM jobs WHERE id=? AND state='review'" . forUpdateSql(), $id)->fetch();
        check((bool)$job, '仅待核对任务支持重新入队');
        $keepAccount = false;
        if (!empty($job['account_id'])) {
            $acc = poolGet((int)$job['account_id']);
            $keepAccount = $acc && str_starts_with((string)$acc['mode'], 'model_');
        }
        $ok = query(
            "UPDATE jobs SET state='queued', account_id=?, remote=NULL, poll_started_at=NULL, error=NULL, attempts=0, updated=" . nowSql() . " WHERE id=? AND state='review'",
            $keepAccount ? (int)$job['account_id'] : null,
            $id
        )->rowCount() === 1;
        check($ok, '仅待核对任务支持重新入队');
        $okCommit = db()->commit();
        ensureWorkerRunning();
        return $okCommit;
    }

    if ($op === 'load') {
        return query('SELECT * FROM boards WHERE id=? AND (owner=? OR shared=1)', $id, $uid)->fetch();
    }

    if ($op === 'assets_list') {
        return listUserAssets($uid);
    }
    if ($op === 'asset_rename') {
        return renameUserAsset($uid, (int)($p['asset_id'] ?? $id), (string)($p['name'] ?? ''));
    }
    if ($op === 'asset_delete') {
        return deleteUserAsset($uid, (int)($p['asset_id'] ?? $id));
    }
    if ($op === 'asset_delete_batch') {
        return deleteUserAssetsBatch($uid, is_array($p['asset_ids'] ?? null) ? $p['asset_ids'] : []);
    }
    if ($op === 'merge_workflow_videos') {
        return mergeWorkflowVideos($uid, $id, is_array($p['job_ids'] ?? null) ? $p['job_ids'] : [], (string)($p['title'] ?? ''));
    }
    if ($op === 'clone_template') {
        $tpl = query('SELECT id, title, graph FROM boards WHERE id=? AND shared=1', $id)->fetch();
        check((bool)$tpl, '模板不存在或已删除');
        $tplNodes = json_decode((string)$tpl['graph'], true, 32, JSON_THROW_ON_ERROR);
        if (is_array($tplNodes)) {
            foreach ($tplNodes as &$item) {
                if (is_array($item)) unset($item['assetId'], $item['filename']);
            }
            unset($item);
        }
        $cleanTitle = trim((string)$tpl['title']) ?: '未命名工作流';
        query('INSERT INTO boards(title, graph, shared, owner) VALUES(?, ?, 0, ?)', $cleanTitle, json_encode($tplNodes, JSON_THROW_ON_ERROR), $uid);
        return ['id' => (int)db()->lastInsertId(), 'version' => 1, 'title' => $cleanTitle];
    }
    if ($op === 'rename_board') {
        $title = trim((string)($p['title'] ?? ''));
        check($title !== '' && strlen($title) <= 80, '请填写名称，最多 80 字节');
        beginWriteTransaction();
        $b = query('SELECT id, owner, shared, version FROM boards WHERE id=?' . forUpdateSql(), $id)->fetch();
        check((bool)$b, '工作流或模板不存在');
        if ((int)$b['shared'] === 1) {
            check((bool)$u['admin'], '仅管理员可重命名模板');
        } else {
            check((int)$b['owner'] === $uid, '无权重命名此工作流');
        }
        check(query('UPDATE boards SET title=?, version=version+1 WHERE id=?', $title, $id)->rowCount() === 1, '重命名失败');
        db()->commit();
        return ['id' => $id, 'title' => $title, 'version' => (int)$b['version'] + 1];
    }

    if ($op === 'delete_board') {
        beginWriteTransaction();
        $b = query('SELECT id, owner, shared FROM boards WHERE id=?' . forUpdateSql(), $id)->fetch();
        check((bool)$b, '工作流不存在或无权删除');
        if ((int)$b['shared'] === 1) {
            check((bool)$u['admin'], '仅管理员可删除模板');
            check(query('DELETE FROM boards WHERE id=? AND shared=1', $id)->rowCount() === 1, '删除模板失败');
            return db()->commit();
        }
        check((int)$b['owner'] === $uid, '工作流不存在或无权删除');
        check(
            !query("SELECT id FROM jobs WHERE owner=? AND board=? AND state IN ('queued','running','poll') LIMIT 1", $uid, $id)->fetchColumn(),
            '该工作流仍有进行中的任务，请等待完成后再删除'
        );
        check(query('DELETE FROM boards WHERE id=? AND owner=? AND shared=0', $id, $uid)->rowCount() === 1, '删除失败');
        return db()->commit();
    }

    if ($op === 'delete_boards_batch') {
        $rawIds = is_array($p['board_ids'] ?? null) ? $p['board_ids'] : [];
        $ids = [];
        foreach ($rawIds as $raw) {
            $bid = (int)$raw;
            if ($bid > 0 && !in_array($bid, $ids, true)) $ids[] = $bid;
            if (count($ids) >= 100) break;
        }
        check(count($ids) > 0, '请先选择要删除的工作流');
        $deleted = [];
        $skipped = [];
        foreach ($ids as $bid) {
            beginWriteTransaction();
            try {
                $b = query('SELECT id, owner, shared FROM boards WHERE id=?' . forUpdateSql(), $bid)->fetch();
                if (!$b) {
                    db()->rollBack();
                    $skipped[] = ['id' => $bid, 'reason' => '不存在'];
                    continue;
                }
                if ((int)$b['shared'] === 1) {
                    if (!$u['admin']) {
                        db()->rollBack();
                        $skipped[] = ['id' => $bid, 'reason' => '无权删除模板'];
                        continue;
                    }
                    if (query('DELETE FROM boards WHERE id=? AND shared=1', $bid)->rowCount() === 1) {
                        db()->commit();
                        $deleted[] = $bid;
                    } else {
                        db()->rollBack();
                        $skipped[] = ['id' => $bid, 'reason' => '删除失败'];
                    }
                    continue;
                }
                if ((int)$b['owner'] !== $uid) {
                    db()->rollBack();
                    $skipped[] = ['id' => $bid, 'reason' => '无权删除'];
                    continue;
                }
                if (query("SELECT id FROM jobs WHERE owner=? AND board=? AND state IN ('queued','running','poll') LIMIT 1", $uid, $bid)->fetchColumn()) {
                    db()->rollBack();
                    $skipped[] = ['id' => $bid, 'reason' => '有进行中的任务'];
                    continue;
                }
                if (query('DELETE FROM boards WHERE id=? AND owner=? AND shared=0', $bid, $uid)->rowCount() === 1) {
                    db()->commit();
                    $deleted[] = $bid;
                } else {
                    db()->rollBack();
                    $skipped[] = ['id' => $bid, 'reason' => '删除失败'];
                }
            } catch (Throwable $e) {
                if (db()->inTransaction()) db()->rollBack();
                $skipped[] = ['id' => $bid, 'reason' => $e->getMessage()];
            }
        }
        return ['deleted' => $deleted, 'skipped' => $skipped, 'count' => count($deleted)];
    }

    if ($op === 'save') {
        $wantShared = !empty($p['shared']);
        if ($wantShared) {
            check((bool)$u['admin'], '仅管理员可发布或编辑模板');
            check(!$id ? !empty($p['publish']) : true, '模板只能单独发布或由管理员编辑');
            foreach ($p['nodes'] as &$item) unset($item['assetId'], $item['filename']);
            unset($item);
        }
        graph($p['nodes']);
        $title = trim((string)$p['title']);
        check($title !== '' && strlen($title) <= 80, '请填写工作流名称，最多 80 字节');
        $graphJson = json_encode($p['nodes'], JSON_THROW_ON_ERROR);
        if (!$id) {
            query('INSERT INTO boards(title,graph,shared,owner) VALUES(?,?,?,?)', $title, $graphJson, (int)$wantShared, $uid);
            return ['id' => (int)db()->lastInsertId(), 'version' => 1];
        }
        if ($wantShared) {
            check(
                query('UPDATE boards SET title=?,graph=?,version=version+1 WHERE id=? AND version=? AND shared=1', $title, $graphJson, $id, (int)$p['version'])->rowCount() === 1,
                '模板已被更新，请重新打开后再保存'
            );
            return ['id' => $id, 'version' => (int)$p['version'] + 1];
        }
        check(
            query('UPDATE boards SET title=?,graph=?,shared=0,version=version+1 WHERE owner=? AND id=? AND version=? AND shared=0', $title, $graphJson, $uid, $id, (int)$p['version'])->rowCount() === 1,
            '工作流已更新，请重新打开或另存副本'
        );
        return ['id' => $id, 'version' => (int)$p['version'] + 1];
    }

    if ($op === 'quote') {
        $b = query('SELECT graph FROM boards WHERE owner=? AND id=? AND version=? AND shared=0', $uid, $id, (int)$p['version'])->fetch();
        check((bool)$b, '工作流未保存或版本过期');
        $steps = plan(graph(json_decode($b['graph'], true, 32, JSON_THROW_ON_ERROR)), (string)($p['node'] ?? ''));
        $reused = false;
        if (count($steps) === 2 && findReusableImageJob($uid, $id, $steps[0]) !== null) {
            array_shift($steps);
            $reused = true;
        }
        $useOwnPool = poolUserHasOwnAccount($uid);
        $ownPoolUsed = false;
        $withImage = false;
        $mentions = [];
        foreach ($steps as &$step) {
            if ((int)($step['modelId'] ?? 0) === 0 && $useOwnPool) {
                $step['cost'] = 0;
                $ownPoolUsed = true;
            }
            if (imageAsset($uid, $step)) $withImage = true;
            $mentions += $step['mentionOnly'] ?? [];
        }
        unset($step);
        return ['cost' => array_sum(array_column($steps, 'cost')), 'reused_image' => $reused, 'own_pool' => $ownPoolUsed, 'with_image' => $withImage, 'mentions' => array_keys($mentions)];
    }

    check($op === 'run' && preg_match('/^[a-f0-9-]{36}$/D', (string)($p['token'] ?? '')) === 1);

    beginWriteTransaction();
    $b = query('SELECT graph FROM boards WHERE owner=? AND id=? AND version=? AND shared=0' . forUpdateSql(), $uid, $id, (int)$p['version'])->fetch();
    check((bool)$b, '工作流已更新，请重新保存后运行');
    $steps = plan(graph(json_decode($b['graph'], true, 32, JSON_THROW_ON_ERROR)), (string)$p['node']);
    $source = null;
    if (count($steps) === 2) {
        $source = findReusableImageJob($uid, $id, $steps[0]);
        if ($source !== null) array_shift($steps);
    }
    $source ??= imageAsset($uid, $steps[0]);
    checkRoutes($steps, $uid);
    $useOwnPool = poolUserHasOwnAccount($uid);
    foreach ($steps as &$step) {
        if ((int)($step['modelId'] ?? 0) === 0 && $useOwnPool) {
            $step['cost'] = 0;
        }
    }
    unset($step);
    $cost = array_sum(array_column($steps, 'cost'));
    check($cost === (int)$p['cost'], '费用已变化，请刷新后重试');
    if ($cost > 0) {
        check(query('UPDATE users SET balance=balance-? WHERE id=? AND balance>=?', $cost, $uid, $cost)->rowCount() === 1, '积分不足，请充值');
    }

    foreach ($steps as $i => $n) {
        check(!query("SELECT id FROM jobs WHERE owner=? AND board=? AND node=? AND state IN ('queued','running','poll')", $uid, $id, $n['id'])->fetchColumn(), '节点正在执行');
        query(
            'INSERT INTO jobs(owner,board,node,token,kind,prompt,ratio,duration,cost,source_id,account_id) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
            $uid, $id, $n['id'], $i ? bin2hex(random_bytes(16)) : $p['token'], $n['kind'], $n['prompt'], $n['ratio'], (int)$n['duration'], $n['cost'], $source, ((int)($n['modelId'] ?? 0)) ?: null
        );
        $source = (int)db()->lastInsertId();
    }
    $ok = db()->commit();
    ensureWorkerRunning();
    return $ok;
}

try {
    if (isset($_GET['media'])) {
        $uid = (int)($_SESSION['uid'] ?? 0);
        session_write_close();
        $job = query("SELECT id,kind,media,local_media,account_id FROM jobs WHERE owner=? AND id=? AND kind<>'text' AND state='done'", $uid, (int)$_GET['media'])->fetch();
        check((bool)$job, '媒体不存在或无权限');
        if (!empty($job['local_media'])) {
            $local = localMediaFile((string)$job['local_media']);
            if (is_file($local) && filesize($local) > 0) {
                serveFileWithRange($local);
            }
        }
        // Fallback: lazily cache from bound account
        check(!empty($job['media']), '媒体文件已过期');
        $acc = !empty($job['account_id']) ? poolGet((int)$job['account_id']) : null;
        if (!$acc) {
            $acc = ['mode' => 'muse_api', 'base_url' => getenv('MUSE_URL') ?: 'http://127.0.0.1:18610', 'api_key' => getenv('MUSE_KEY') ?: '', 'cookie' => '', 'proxy' => ''];
        }
        $localName = museDownloadMedia($acc, (string)$job['media'], (int)$job['id'], (string)$job['kind']);
        query('UPDATE jobs SET local_media=? WHERE id=?', $localName, (int)$job['id']);
        serveFileWithRange(localMediaFile($localName));
    }

    header('Content-Type: application/json');
    check(($_SERVER['HTTP_X_MUSE'] ?? '') === '1');
    if (isset($_GET['upload'])) {
        $uid=(int)($_SESSION['uid'] ?? 0);
        session_write_close();
        $skipDup = ($_GET['skip_dup'] ?? '') === '1';
        echo json_encode(uploadAsset($uid,(string)$_GET['upload'],$_FILES['asset'] ?? [],$skipDup));
        exit;
    }
    if (isset($_GET['upload_merged'])) {
        $uid=(int)($_SESSION['uid'] ?? 0);
        session_write_close();
        echo json_encode(uploadMergedVideo($uid, (int)($_GET['board'] ?? 0), (int)($_GET['duration'] ?? 10), (string)($_GET['title'] ?? ''), $_FILES['asset'] ?? []));
        exit;
    }
    $payload = json_decode((string)file_get_contents('php://input'), true, 32, JSON_THROW_ON_ERROR);
    check(is_array($payload), '请求格式无效');
    echo json_encode(api($payload), JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    if ($e instanceof PDOException) {
        $msg = (string)$e->getMessage();
        $isDup = $e->getCode() === '23000' || str_contains($msg, 'UNIQUE constraint failed');
        $e = new DomainException($isDup ? '名称或提交已存在，请更换后重试' : '数据库不可用，请检查数据库连接和初始化状态');
    }
    header('Content-Type: application/json');
    http_response_code(400);
    if (!$e instanceof DomainException) error_log(get_class($e) . ' ' . $e->getCode() . ' line ' . $e->getLine() . ': ' . $e->getMessage());
    echo json_encode(['error' => $e instanceof DomainException ? $e->getMessage() : '操作失败，请检查服务配置或重复提交']);
}
