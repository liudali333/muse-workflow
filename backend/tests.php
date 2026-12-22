<?php
declare(strict_types=1);
require __DIR__ . '/core.php';
require __DIR__ . '/graph.php';
require __DIR__ . '/pay.php';
require __DIR__ . '/pool.php';
require __DIR__ . '/muse_client.php';

function rejects(Closure $fn): void {
    try { $fn(); } catch (DomainException) { return; }
    throw new RuntimeException('expected rejection');
}

// Graph & core unit tests
$n = ['ratio' => '16:9', 'x' => 0, 'y' => 0];
$t = $n + ['id' => 'n1', 'kind' => 'text', 'text' => '海', 'from' => ''];
$i = $n + ['id' => 'n2', 'kind' => 'image', 'text' => '日出', 'from' => 'n1'];
$v = $n + ['id' => 'n3', 'kind' => 'video', 'text' => '推近', 'from' => 'n2', 'duration' => 5];
$steps = plan(graph([$t, $i, $v]), 'n3');
check(count($steps) === 2 && $steps[0]['prompt'] === "海\n日出" && $steps[1]['duration'] === 5 && array_sum(array_column($steps, 'cost')) === 11);
check(plan(graph([$t, ['from' => 'n1'] + $v]), 'n3')[0]['prompt'] === "海\n推近");
rejects(fn() => graph([$i, $v]));
rejects(fn() => graph([$t, $t]));
rejects(fn() => graph([['from' => 'n3'] + $i, $v]));
rejects(fn() => graph([['duration' => 99] + $v]));
rejects(fn() => plan(graph([$t]), 'n1'));
rejects(fn() => mediaPath('/v1/media/../admin.png'));
check(mediaPath('http://localhost:18610/v1/media/img_a.webp') === '/v1/media/img_a.webp');
check(validateRemoteMediaUrl('https://cdn.muse.ai/out/v1.mp4?sig=abc') === 'https://cdn.muse.ai/out/v1.mp4?sig=abc');
rejects(fn() => validateRemoteMediaUrl('file:///etc/passwd'));
check(charge('text') === PRICE['text']);
rejects(fn() => charge('loadImage'));

// Loading nodes -> editable prompt -> writer -> editable result -> image.
$pic = ['id'=>'na','kind'=>'loadImage','assetId'=>11,'assetNo'=>1,'text'=>''] + $t;
$sound = ['id'=>'nb','kind'=>'loadAudio','assetId'=>12,'assetNo'=>1,'text'=>''] + $t;
$clip = ['id'=>'nc','kind'=>'loadVideo','assetId'=>13,'assetNo'=>1,'text'=>''] + $t;
$prompt = ['inputs'=>['na','nb','nc'],'text'=>'参考@图片1 @音频1 @视频1'] + $t;
$writer = ['id'=>'nw','inputs'=>['n1'],'generator'=>true,'text'=>'改写'] + $t;
$result = ['id'=>'nr','inputs'=>['nw'],'text'=>'@图片1 海岸'] + $t;
$target = ['from'=>'nr','inputs'=>['nr']] + $i;
$flow = graph([$pic,$sound,$clip,$prompt,$writer,$result,$target]);
$rewrite = plan($flow,'nw')[0];
check($rewrite['prompt'] === "参考@图片1 @音频1 @视频1\n改写");
check($rewrite['assetSource']===11 && $rewrite['mentionOnly']['@音频1']===12 && $rewrite['mentionOnly']['@视频1']===13);
$render = plan($flow,'n2')[0];
check($render['prompt'] === "@图片1 海岸\n日出" && $render['assetSource']===11);
$flow['n1']['inputs']=['nb','nc'];
rejects(fn() => plan($flow,'nw'));

// Output relays preserve their media type. A frame is a private image asset.
$relay=['id'=>'no','kind'=>'output','inputs'=>['nc'],'text'=>''] + $t;
$tail=['id'=>'nf','kind'=>'tailFrame','inputs'=>['no'],'assetId'=>15,'assetNo'=>2,'text'=>''] + $t;
$movie=['inputs'=>['nf','n1'],'from'=>'n1'] + $v;
$map=graph([$clip,$relay,$tail,$t,$movie]);
check($map['nf']['inputs']===['nc']);
check(plan($map,'n3')[0]['assetSource']===15);
rejects(fn()=>graph([$sound,['inputs'=>['nb']]+$relay,$tail]));
rejects(fn()=>graph([$clip,['inputs'=>['nc'],'from'=>'']+$i]));
rejects(fn()=>graph([$pic,['inputs'=>['na']]+$tail]));

// Pool & Cookie unit tests
check(poolNormalizeCookie("Cookie: hatch_sess=a1;\nhatch_vml=b2;") === 'hatch_sess=a1; hatch_vml=b2');
$merged = poolMergeSetCookies('hatch_sess=old; hatch_vml=keep', ['hatch_sess=new; Path=/; HttpOnly', 'other=1']);
$pairs = poolParseCookiePairs($merged);
check(($pairs['hatch_sess'] ?? '') === 'new' && ($pairs['hatch_vml'] ?? '') === 'keep' && ($pairs['other'] ?? '') === '1');
check(museClassifyHttpError(401, '') === 'auth');
check(museClassifyHttpError(429, 'rate limit') === 'rate_limit');
check(museClassifyHttpError(400, 'violates safety policy') === 'fatal');
check(museClassifyHttpError(502, 'bad gateway') === 'transient');

echo "Unit tests OK\n";
if (($argv[1] ?? '') !== '--db') exit;

if (isSqlite()) {
    ensureSqliteSchema();
}
putenv('WX_APPID=test');
putenv('WX_MCHID=merchant');
db()->beginTransaction();
try {
    // Payment & refund DB tests
    query('INSERT INTO users(name,hash) VALUES(?,?)', bin2hex(random_bytes(8)), 'test');
    $uid = (int)db()->lastInsertId();
    $oid = bin2hex(random_bytes(16));
    query('INSERT INTO orders(id,owner,amount,points) VALUES(?,?,1000,100)', $oid, $uid);
    $p = ['appid' => 'test', 'mchid' => 'merchant', 'trade_state' => 'SUCCESS', 'amount' => ['currency' => 'CNY', 'total' => 1000], 'transaction_id' => $oid, 'out_trade_no' => $oid];
    rejects(fn() => payment(['amount' => ['currency' => 'CNY', 'total' => 1]] + $p));
    payment($p);
    payment($p);
    check((int)query('SELECT balance FROM users WHERE id=?', $uid)->fetchColumn() === 100);
    query("INSERT INTO jobs(owner,board,node,token,kind,prompt,ratio,cost,state) VALUES(?,0,'n1',?,'image','x','1:1',1,'review')", $uid, $oid);
    $job = (int)db()->lastInsertId();
    refund($job, 'review', 'test refund');
    rejects(fn() => refund($job, 'review'));
    check((int)query('SELECT balance FROM users WHERE id=?', $uid)->fetchColumn() === 101);
    check(query('SELECT error FROM jobs WHERE id=?', $job)->fetchColumn() === 'test refund');

    // Account pool DB tests
    $a1 = poolSave(['name' => 't-acc-' . bin2hex(random_bytes(3)), 'mode' => 'muse_cookie', 'cookie' => 'hatch_sess=s1; hatch_vml=v1', 'max_concurrency' => 1]);
    $a2 = poolSave(['name' => 't-acc-' . bin2hex(random_bytes(3)), 'mode' => 'muse_cookie', 'cookie' => 'hatch_sess=s2; hatch_vml=v2', 'max_concurrency' => 1]);
    poolRelease($a1, false, '429 limit', 'rate_limit');
    check(poolGet($a1)['status'] === 'cooldown');
    poolRelease($a2, false, '401 expired', 'auth');
    check(poolGet($a2)['status'] === 'invalid');
    poolResetAccount($a1);
    poolResetAccount($a2);
    check(poolGet($a1)['status'] === 'active' && poolGet($a2)['status'] === 'active');
    poolDelete($a1);
    poolDelete($a2);

    echo "DB tests OK\n";
} finally {
    db()->rollBack();
}
