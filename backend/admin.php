<?php
declare(strict_types=1);

function ensureCreditLog(): void {
    try {
        query('SELECT token FROM admin_credits WHERE 1=0');
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02','HY000'], true)) throw $e;
        $sql = file_get_contents(__DIR__.'/admin-credits.sql');
        check($sql !== false, '缺少 admin-credits.sql');
        try {
            db()->exec($sql . (isSqlite() ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'));
        } catch (PDOException $failure) {
            throw new DomainException('请在 Muse 数据库执行 backend/admin-credits.sql 初始化积分记录表');
        }
    }
}

function adjustCredits(int $admin, array $p): array {
    $uid=$p['userId'] ?? null;
    $delta=$p['delta'] ?? null;
    $expected=$p['balance'] ?? null;
    $reason=trim((string)($p['reason'] ?? ''));
    $token=(string)($p['token'] ?? '');
    check(is_int($uid) && $uid>0 && is_int($expected) && $expected>=0, '请刷新用户余额');
    check(is_int($delta) && $delta!==0 && abs($delta)<=2147483647, '请输入有效的整数积分');
    check($reason!=='' && preg_match('/^.{1,255}$/usD',$reason)===1, '请填写 1 至 255 字的操作说明');
    check(preg_match('/^[a-f0-9]{32}$/D',$token)===1, '请求编号无效');
    ensureCreditLog();
    beginWriteTransaction();
    try {
        $user=query('SELECT id,balance FROM users WHERE id=?'.forUpdateSql(),$uid)->fetch();
        check((bool)$user,'用户不存在');
        $old=query('SELECT * FROM admin_credits WHERE token=?'.forUpdateSql(),$token)->fetch();
        if ($old) {
            check((int)$old['operator_id']===$admin && (int)$old['owner']===$uid &&
                (int)$old['delta']===$delta && $old['reason']===$reason && (int)$old['old_balance']===$expected, '请求编号已使用');
            db()->commit();
            return ['balance'=>(int)$old['new_balance'],'duplicate'=>true];
        }
        check((int)$user['balance']===$expected,'用户余额已变化，请刷新后重新确认');
        $after=$expected+$delta;
        check($after>=0 && $after<=9007199254740991,'余额不足或超出范围');
        query('INSERT INTO admin_credits(token,operator_id,owner,delta,old_balance,new_balance,reason) VALUES(?,?,?,?,?,?,?)',
              $token,$admin,$uid,$delta,$expected,$after,$reason);
        check(query('UPDATE users SET balance=? WHERE id=? AND balance=?',$after,$uid,$expected)->rowCount()===1,'余额已变化，请刷新重试');
        db()->commit();
        return ['balance'=>$after,'duplicate'=>false];
    } catch (Throwable $e) {
        if(db()->inTransaction())db()->rollBack();
        throw $e;
    }
}

function adminPage(array $p): array {
    $page=max(1,min(1000000,(int)($p['page'] ?? 1)));
    $kind=(string)($p['section'] ?? '');
    $q=trim((string)($p['search'] ?? ''));
    $filter=(string)($p['filter'] ?? '');
    $args=[];$where=['1=1'];
    switch ($kind) {
        case 'users':
            $cols='u.id,u.name,u.admin,u.balance';
            $from='users u';$sort='u.id DESC';
            break;
        case 'orders':
            $cols='o.id,u.id AS uid,u.name,o.amount,o.points,o.trade,o.paid';
            $from='orders o JOIN users u ON u.id=o.owner';
            $sort='o.paid DESC,o.id DESC';
            if ($filter==='paid') $where[]='o.paid IS NOT NULL';
            if ($filter==='pending') $where[]='o.paid IS NULL';
            break;
        case 'history':
            ensureCreditLog();
            $cols='l.token,u.id AS uid,u.name,a.name AS operator_name,l.delta,l.old_balance,l.new_balance,l.reason,l.created_at';
            $from='admin_credits l JOIN users u ON u.id=l.owner JOIN users a ON a.id=l.operator_id';
            $sort='l.created_at DESC,l.token DESC';
            break;
        case 'jobs':
            $cols='j.id,u.id AS uid,u.name,j.kind,j.cost,j.state,j.error,j.prompt,j.remote,j.attempts,j.created_at,m.name AS account';
            $from='jobs j JOIN users u ON u.id=j.owner LEFT JOIN muse_accounts m ON m.id=j.account_id';
            $sort='j.id DESC';$where[]='j.board>0';
            if ($filter==='active') $where[]="j.state IN ('queued','running','poll')";
            if (in_array($filter,['review','failed','done'],true)) {$where[]='j.state=?';$args[]=$filter;}
            break;
        default: throw new DomainException('未知管理页面');
    }
    if (preg_match('/^#([0-9]+)$/D',$q,$match)) {
        $where[]='u.id=?';
        $args[]=(int)$match[1];
    } elseif ($q!=='') {
        $search=['u.name LIKE ?',"u.id=?"];
        $args[]='%'.strtr($q,['%'=>'!%','_'=>'!_','!'=>'!!']).'%';
        $search[0].=" ESCAPE '!'";
        $args[]=ctype_digit($q)?(int)$q:-1;
        if ($kind==='orders') {$search[]='o.id=?';$search[]='o.trade=?';$args[]=$q;$args[]=$q;}
        if ($kind==='jobs' && ctype_digit($q)) {$search[]='j.id=?';$args[]=(int)$q;}
        if ($kind==='jobs') {$search[]='j.remote=?';$args[]=$q;}
        $where[]='('.implode(' OR ',$search).')';
    }
    $source=' FROM '.$from.' WHERE '.implode(' AND ',$where);
    $total=(int)query('SELECT COUNT(*)'.$source,...$args)->fetchColumn();
    $page=min($page,max(1,(int)ceil($total/20)));
    $rows=query('SELECT '.$cols.$source.' ORDER BY '.$sort.' LIMIT 20 OFFSET '.(($page-1)*20),...$args)->fetchAll();
    return ['rows'=>$rows,'page'=>$page,'total'=>$total];
}

function maskProxyUrl(string $proxy): string {
    $p = parse_url($proxy);
    if (!is_array($p) || empty($p['host'])) return $proxy;
    $scheme = $p['scheme'] ?? 'http';
    $port = isset($p['port']) ? ':' . $p['port'] : '';
    return "{$scheme}://{$p['host']}{$port}";
}

function adminProxyStatus(): array {
    $proxy = trim((string)(getenv('MUSE_PROXY') ?: appConfig('muse_proxy', '')));
    $perAcc = (int)query("SELECT COUNT(*) FROM muse_accounts WHERE proxy IS NOT NULL AND proxy<>'' AND mode IN ('muse_cookie','muse_api')")->fetchColumn();
    if ($proxy === '') {
        return ['configured' => false, 'ok' => false, 'proxy' => '', 'ms' => null, 'account_proxies' => $perAcc, 'detail' => '未配置全局代理（直连模式）'];
    }
    $p = parse_url($proxy);
    $host = (string)($p['host'] ?? '');
    $scheme = strtolower((string)($p['scheme'] ?? 'http'));
    $port = (int)($p['port'] ?? ($scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : 1080)));
    $masked = maskProxyUrl($proxy);
    if ($host === '' || $port <= 0) {
        return ['configured' => true, 'ok' => false, 'proxy' => $masked, 'ms' => null, 'account_proxies' => $perAcc, 'detail' => '代理地址格式无效'];
    }
    $t0 = microtime(true);
    $errno = 0;
    $errstr = '';
    $sock = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 2.0);
    $ms = (int)round((microtime(true) - $t0) * 1000);
    if (is_resource($sock)) {
        fclose($sock);
        return ['configured' => true, 'ok' => true, 'proxy' => $masked, 'ms' => $ms, 'account_proxies' => $perAcc, 'detail' => "代理端口可达 ({$ms}ms)"];
    }
    return ['configured' => true, 'ok' => false, 'proxy' => $masked, 'ms' => null, 'account_proxies' => $perAcc, 'detail' => '代理端口不可达：' . ($errstr ?: "errno $errno")];
}

function adminProxyTest(): array {
    $proxy = trim((string)(getenv('MUSE_PROXY') ?: appConfig('muse_proxy', '')));
    $t0 = microtime(true);
    $ch = curl_init('https://hatch.metaaivm.com/');
    $opts = [
        CURLOPT_NOBODY => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_TIMEOUT => 10,
    ];
    if ($proxy !== '') {
        $opts[CURLOPT_PROXY] = $proxy;
    }
    curl_setopt_array($ch, $opts);
    $ok = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $ms = (int)round((microtime(true) - $t0) * 1000);
    if ($ok === false || $code <= 0) {
        throw new DomainException(($proxy !== '' ? '通过代理连接' : '直连') . ' hatch.metaaivm.com 失败：' . ($err ?: '无响应'));
    }
    return ['ok' => true, 'code' => $code, 'ms' => $ms, 'proxy' => $proxy !== '' ? maskProxyUrl($proxy) : '直连'];
}

function adminDashboard(): array {
    return [
        'users'=>query('SELECT COUNT(*) AS total, COALESCE(SUM(balance),0) AS balance FROM users')->fetch(),
        'paid'=>query('SELECT COUNT(*) AS total, COALESCE(SUM(amount),0) AS amount FROM orders WHERE paid IS NOT NULL')->fetch(),
        'pool'=>query("SELECT COUNT(*) AS total, COUNT(CASE WHEN status='active' THEN 1 END) AS available FROM muse_accounts WHERE mode IN ('muse_cookie','muse_api')")->fetch(),
        'jobs'=>query("SELECT COUNT(CASE WHEN state='review' THEN 1 END) AS review,COUNT(CASE WHEN state IN ('queued','running','poll') THEN 1 END) AS active FROM jobs WHERE board>0")->fetch(),
        'worker'=>workerStatus(),
        'proxy'=>adminProxyStatus(),
        'recent'=>query('SELECT o.id,u.name,o.amount,o.points,o.paid FROM orders o JOIN users u ON u.id=o.owner WHERE o.paid IS NOT NULL ORDER BY o.paid DESC LIMIT 6')->fetchAll()
    ];
}
