<?php
declare(strict_types=1);
require __DIR__ . '/core.php';
require __DIR__ . '/mail.php';
require __DIR__ . '/graph.php';
require __DIR__ . '/models.php';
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
check(count($steps) === 2 && $steps[0]['prompt'] === "海\n日出" && $steps[1]['duration'] === 5 && array_sum(array_column($steps, 'cost')) === 6);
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
rejects(fn() => validateRemoteMediaUrl('http://127.0.0.1/secret.png'));
rejects(fn() => validateRemoteMediaUrl('http://169.254.169.254/latest/meta-data/'));
rejects(fn() => validateRemoteMediaUrl('http://localhost:8080/a.png'));
rejects(fn() => validateRemoteMediaUrl('http://[::1]/a.png'));
rejects(fn() => validateRemoteMediaUrl('http://[::ffff:127.0.0.1]/a.png'));
check(validateRemoteMediaUrl('http://127.0.0.1:18610/v1/media/a.png', true) === 'http://127.0.0.1:18610/v1/media/a.png');
check(museResolveRedirectUrl('https://cdn.example.com/a/b.mp4', '/c/d.mp4') === 'https://cdn.example.com/c/d.mp4');
check(museResolveRedirectUrl('https://cdn.example.com/a/b.mp4', 'e.mp4') === 'https://cdn.example.com/a/e.mp4');
check(charge('text') === PRICE['text']);
rejects(fn() => charge('loadImage'));

// Graph cycle detection
$loopPlain = ['id'=>'nl1','kind'=>'text','text'=>'a','from'=>'','inputs'=>['nl2']] + $n;
$loopWriter = ['id'=>'nl2','kind'=>'text','generator'=>true,'text'=>'b','from'=>'','inputs'=>['nl1']] + $n;
rejects(fn() => graph([$loopPlain, $loopWriter]));
rejects(fn() => graph([['from' => 'n2'] + $i]));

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

// Fuzzy asset matching: 图片1, 图片01, 图1, #01, #02, 尾帧1, @图片01, split relay, and false-positive guards.
$pic1 = ['id'=>'np1','kind'=>'loadImage','assetId'=>21,'assetNo'=>1,'title'=>'角色 #01','filename'=>'01_role.png','text'=>''] + $t;
$pic2 = ['id'=>'np2','kind'=>'loadImage','assetId'=>22,'assetNo'=>2,'title'=>'产品参考图','filename'=>'02_item.png','text'=>''] + $t;
$vid1 = ['id'=>'nv1','kind'=>'loadVideo','assetId'=>23,'assetNo'=>1,'title'=>'加载视频','filename'=>'clip01.mp4','text'=>''] + $t;
$aud1 = ['id'=>'na1','kind'=>'loadAudio','assetId'=>24,'assetNo'=>1,'title'=>'加载音频','filename'=>'bgm01.mp3','text'=>''] + $t;
$tf1 = ['id'=>'nt1','kind'=>'tailFrame','inputs'=>['nv1'],'assetId'=>25,'assetNo'=>3,'title'=>'提取尾帧 1','filename'=>'tail-23.png','text'=>''] + $t;
$fz1 = ['id'=>'nf1','inputs'=>['np1','np2','nv1','na1'],'text'=>'参考 图片1 和 视频01 以及 音频一'] + $t;
$imgFz1 = ['id'=>'ni1','from'=>'nf1','inputs'=>['nf1']] + $i;
$resFz1 = plan(graph([$pic1,$pic2,$vid1,$aud1,$fz1,$imgFz1]), 'ni1')[0];
check($resFz1['assetSource'] === 21 && ($resFz1['mentionOnly']['@视频1'] ?? 0) === 23 && ($resFz1['mentionOnly']['@音频1'] ?? 0) === 24, 'fuzzy media words');

$fzHash1 = ['id'=>'nf2','inputs'=>['np1','np2'],'text'=>'使用 #01 作为主角参考，构图16:9，配色#01a2ff，邮箱user@163.com'] + $t;
$imgFz2 = ['id'=>'ni2','from'=>'nf2','inputs'=>['nf2']] + $i;
$resFz2 = plan(graph([$t,$pic1,$pic2,$fzHash1,$imgFz2]), 'ni2')[0];
check($resFz2['assetSource'] === 21, 'fuzzy #01 match and false-positive guard');

$fzHash2 = ['id'=>'nf3','inputs'=>['np1','np2'],'text'=>'以 #02 为主体，全角测试：图片０２'] + $t;
$imgFz3 = ['id'=>'ni3','from'=>'nf3','inputs'=>['nf3']] + $i;
$resFz3 = plan(graph([$t,$pic1,$pic2,$fzHash2,$imgFz3]), 'ni3')[0];
check($resFz3['assetSource'] === 22, 'fuzzy #02 and fullwidth 图片０２');

$fzTail = ['id'=>'nf4','inputs'=>['nt1'],'text'=>'衔接 尾帧1 继续推进'] + $t;
$vidFz4 = ['id'=>'nv4','from'=>'nf4','inputs'=>['nf4']] + $v;
$resFz4 = plan(graph([$vid1,$tf1,$fzTail,$vidFz4]), 'nv4')[0];
check($resFz4['assetSource'] === 25 && empty($resFz4['mentionOnly']), 'tailFrame referenced via text resolves as image');

$spSrc = ['id'=>'nsp0','inputs'=>['np1'],'text'=>'原稿 图片1'] + $t;
$spW = ['id'=>'nspw','inputs'=>['nsp0'],'generator'=>true,'text'=>'导演'] + $t;
$spNode = ['id'=>'nsp','kind'=>'split','inputs'=>['nspw'],'text'=>''] + $t;
$spShot = ['id'=>'nsps','inputs'=>['nsp'],'text'=>'分镜1 使用 #01 出场'] + $t;
$spImg = ['id'=>'nspi','from'=>'nsps','inputs'=>['nsps']] + $i;
$resSplit = plan(graph([$pic1,$spSrc,$spW,$spNode,$spShot,$spImg]), 'nspi')[0];
check($resSplit['assetSource'] === 21, 'split node preserves upstream asset lookup');

// Explicit @#01 when disconnected must still reject
$unwired = ['id'=>'nfw','inputs'=>[],'text'=>'参考 @#01'] + $t;
$unwiredImg = ['id'=>'niw','from'=>'nfw','inputs'=>['nfw']] + $i;
rejects(fn() => plan(graph([$pic1,$unwired,$unwiredImg]), 'niw'));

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
check(museInspectSession(['status' => 'assigned', 'vm_id' => 'vm-123', 'vm_state' => 'RUNNING'])['ok'] === true);
check(museInspectSession(['status' => 'assigned', 'vm_id' => 'vm-123'])['vm_id'] === 'vm-123');
check(museInspectSession(['success' => true, 'data' => ['vmId' => 'vm-9', 'user' => ['viewer_id' => 'u1']]])['ok'] === true);
check(museInspectSession(['authenticated' => false, 'vm_id' => 'vm-1'])['ok'] === false);
check(museInspectSession(['status' => 'unauthenticated'])['reason'] === 'unauthenticated');
check(museInspectSession(['status' => 'unassigned'])['reason'] === 'unassigned');
check(museInspectSession([])['ok'] === false);

// Hatch pure-PHP X25519 (RFC 7748 Section 6.1 official test vectors)
$baseU = "\x09" . str_repeat("\x00", 31);
$alicePriv = hex2bin('77076d0a7318a57d3c16c17251b26645df4c2f87ebc0992ab177fba51db92c2a');
$alicePubExpected = '8520f0098930a754748b7ddcb43ef75a0dbf3a0d26381af4eba4a98eaa9b4e6a';
$bobPriv = hex2bin('5dab087e624a8a4b79e17f8b83800ee66f3bb1292618b6fd1c2f8b27ff88e0eb');
$bobPubExpected = 'de9edb7d7b7dc1b4d35b61c2ece435373f8343c85b78674dadfc7e146f882b4f';
$sharedExpected = '4a5d9d5ba4ce2de1728e3bf480350f25e07e21c947d19e3376f09b3c1e161742';
$alicePub = hatchX25519Pure($alicePriv, $baseU);
$bobPub = hatchX25519Pure($bobPriv, $baseU);
check(bin2hex($alicePub) === $alicePubExpected, 'RFC 7748 Alice pubkey');
check(bin2hex($bobPub) === $bobPubExpected, 'RFC 7748 Bob pubkey');
check(bin2hex(hatchX25519Pure($alicePriv, $bobPub)) === $sharedExpected, 'RFC 7748 Alice shared');
check(bin2hex(hatchX25519Pure($bobPriv, $alicePub)) === $sharedExpected, 'RFC 7748 Bob shared');

// Hatch Noise_XX_25519_AESGCM_SHA256 full initiator <-> responder handshake + transport
$init = new HatchNoiseXXInitiator();
$respSS = new HatchSymmetricState();
$respStatic = hatchX25519Keypair();
$respEph = hatchX25519Keypair();
$m1 = $init->writeMessage1("\x0a\x20" . str_repeat("\x42", 32));
$re = substr($m1, 0, 32);
$respSS->mixHash($re);
$m1Payload = $respSS->decryptAndHash(substr($m1, 32));
check($m1Payload === "\x0a\x20" . str_repeat("\x42", 32), 'Noise m1 payload');
$respSS->mixHash($respEph['pub']);
$respSS->mixKey(hatchX25519($respEph['priv'], $re));
$encRespStatic = $respSS->encryptAndHash($respStatic['pub']);
$respSS->mixKey(hatchX25519($respStatic['priv'], $re));
$encRespPayload = $respSS->encryptAndHash('hello-init');
$m2 = $respEph['pub'] . $encRespStatic . $encRespPayload;
check($init->readMessage2($m2) === 'hello-init', 'Noise m2 payload');
$m3 = $init->writeMessage3('hello-resp');
$initStaticPub = $respSS->decryptAndHash(substr($m3, 0, 48));
$respSS->mixKey(hatchX25519($respEph['priv'], $initStaticPub));
check($respSS->decryptAndHash(substr($m3, 48)) === 'hello-resp', 'Noise m3 payload');
[$initTx, $initRx] = $init->split();
[$respRx, $respTx] = $respSS->split();
check($respRx->decryptWithAD('', $initTx->encryptWithAD('', 'ping-1')) === 'ping-1', 'Noise init->resp');
check($initRx->decryptWithAD('', $respTx->encryptWithAD('', 'pong-1')) === 'pong-1', 'Noise resp->init');

// Hatch protobuf framing & chunk reassembly + history media extraction
$appRespBytes = hatchFieldVarint(1, 200)
    . hatchFieldBytes(2, hatchFieldBytes(1, 'Content-Type') . hatchFieldBytes(2, 'application/json'))
    . hatchFieldBytes(3, '{"ok":true}')
    . hatchFieldBool(4, true);
$svcFrameBytes = hatchFieldVarint(1, 7) . hatchFieldBytes(3, $appRespBytes);
$svcRespBytes = hatchFieldBytes(1, $svcFrameBytes);
$reasm = new HatchReassembler();
$assembled = null;
foreach (hatchSplitNoisePayload($svcRespBytes) as $chunk) {
    $assembled = $reasm->feed($chunk);
}
check($assembled === $svcRespBytes, 'Noise chunk reassembly');
$decodedFrame = hatchDecodeServiceFrame(hatchDecodeServiceResponse($assembled));
check($decodedFrame['stream_id'] === 7 && $decodedFrame['kind'] === 'response' && $decodedFrame['response']['status'] === 200 && $decodedFrame['response']['body'] === '{"ok":true}' && $decodedFrame['response']['end_body'] === true, 'ServiceFrame decode');
$histMedia = hatchExtractMedia([
    ['event_name' => 'message.assistant', 'payload' => ['text' => 'Here is your image: sandbox:///outputs/pic1.png', 'resources' => [['kind' => 'video', 'path' => '/outputs/v1.mp4']]]],
]);
check(count($histMedia) === 2 && $histMedia[0]['kind'] === 'image' && $histMedia[0]['path'] === 'outputs/pic1.png' && $histMedia[1]['kind'] === 'video', 'extractMedia');
check(hatchIsRefusal('Sorry, content policy violation') === true && hatchIsRefusal('Generating your lighthouse image now...') === false, 'refusal detection');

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

    // Account pool DB tests & model isolation
    $a1 = poolSave(['name' => 't-acc-' . bin2hex(random_bytes(3)), 'mode' => 'muse_cookie', 'cookie' => 'hatch_sess=s1; hatch_vml=v1', 'max_concurrency' => 1]);
    $a2 = poolSave(['name' => 't-acc-' . bin2hex(random_bytes(3)), 'mode' => 'muse_cookie', 'cookie' => 'hatch_sess=s2; hatch_vml=v2', 'max_concurrency' => 1]);
    query("INSERT INTO muse_accounts(name,mode,base_url,api_key,cookie,status) VALUES(?,?,?,?,'','active')", 't-model-' . bin2hex(random_bytes(3)), 'model_image', 'https://api.example.com', 'k');
    $mId = (int)db()->lastInsertId();
    $listed = poolList(true);
    check($listed['stats']['total'] === 2 && $listed['stats']['active'] === 2);
    checkRoutes([['kind' => 'image', 'modelId' => 0], ['kind' => 'video', 'modelId' => 0], ['kind' => 'image', 'modelId' => $mId]]);
    poolRelease($a1, false, '429 limit', 'rate_limit');
    check(poolGet($a1)['status'] === 'cooldown');
    poolRelease($a2, false, '401 expired', 'auth');
    check(poolGet($a2)['status'] === 'invalid');
    // Resetting an account with an active running job keeps accurate active_jobs count
    query("INSERT INTO jobs(owner,board,node,token,kind,prompt,ratio,cost,state,account_id) VALUES(?,1,'n1',?,'image','x','1:1',1,'running',?)", $uid, bin2hex(random_bytes(16)), $a1);
    poolResetAccount($a1);
    check((int)poolGet($a1)['active_jobs'] === 1 && poolGet($a1)['status'] === 'active');
    poolResetAccount($a2);
    check(poolGet($a2)['status'] === 'active');
    query('DELETE FROM jobs WHERE account_id=?', $a1);
    poolDelete($a1);
    poolDelete($a2);
    query('DELETE FROM muse_accounts WHERE id=?', $mId);

    // Rate-limit helpers
    $rk = 'login_test:' . bin2hex(random_bytes(4));
    checkRateAvailable($rk, 2);
    recordRateFailure($rk, 300);
    recordRateFailure($rk, 300);
    rejects(fn() => checkRateAvailable($rk, 2));
    clearRateKey($rk);
    checkRateAvailable($rk, 2);

    echo "DB tests OK\n";
} finally {
    db()->rollBack();
}
