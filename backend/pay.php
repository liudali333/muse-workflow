<?php
declare(strict_types=1);

const DEFAULT_PAY_TIERS = [
    ['yuan' => 10, 'cents' => 1000, 'points' => 100, 'label' => ''],
    ['yuan' => 50, 'cents' => 5000, 'points' => 500, 'label' => ''],
    ['yuan' => 100, 'cents' => 10000, 'points' => 1000, 'label' => ''],
];

function ensureSettingsTable(): void {
    static $ready = false;
    if ($ready) return;
    $sql = isSqlite()
        ? 'CREATE TABLE IF NOT EXISTS muse_settings (k TEXT PRIMARY KEY, v TEXT NOT NULL, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)'
        : 'CREATE TABLE IF NOT EXISTS muse_settings (k VARCHAR(64) PRIMARY KEY, v TEXT NOT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    db()->exec($sql);
    $ready = true;
}

function normalizePayTiers(array $raw): array {
    check(count($raw) >= 1 && count($raw) <= 12, '充值档位数量需在 1–12 个之间');
    $seen = [];
    $out = [];
    foreach ($raw as $item) {
        check(is_array($item), '充值档位格式无效');
        $yuanVal = $item['yuan'] ?? ($item[0] ?? null);
        $pointsVal = $item['points'] ?? ($item[1] ?? null);
        $label = trim((string)($item['label'] ?? ($item[2] ?? '')));
        check(is_numeric($yuanVal) && is_numeric($pointsVal), '金额和积分必须为数字');
        $cents = (int)round((float)$yuanVal * 100);
        $points = (int)$pointsVal;
        check($cents >= 1 && $cents <= 10000000, '单档金额需在 0.01 元至 100000 元之间');
        check($points >= 1 && $points <= 100000000 && (float)$pointsVal == $points, '积分必须为正整数');
        check(!isset($seen[$cents]), '存在重复金额的充值档位');
        check(mb_strlen($label) <= 20, '档位备注最多 20 字');
        $seen[$cents] = true;
        $out[] = [
            'yuan' => round($cents / 100, 2),
            'cents' => $cents,
            'points' => $points,
            'label' => $label,
        ];
    }
    usort($out, static fn(array $a, array $b): int => $a['cents'] <=> $b['cents']);
    return $out;
}

function payTiers(): array {
    try {
        ensureSettingsTable();
        $row = query("SELECT v FROM muse_settings WHERE k='pay_tiers'")->fetchColumn();
        if (is_string($row) && $row !== '') {
            $decoded = json_decode($row, true);
            if (is_array($decoded) && $decoded) {
                return normalizePayTiers($decoded);
            }
        }
    } catch (Throwable) {
        // fallback to config/defaults
    }
    $cfg = appConfig('pay_tiers');
    if (is_array($cfg) && $cfg) {
        try {
            return normalizePayTiers($cfg);
        } catch (Throwable) {
            // fallback to defaults
        }
    }
    return DEFAULT_PAY_TIERS;
}

function savePayTiers(array $raw): array {
    $tiers = normalizePayTiers($raw);
    ensureSettingsTable();
    $json = json_encode($tiers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    if (isSqlite()) {
        query("INSERT INTO muse_settings(k,v,updated_at) VALUES('pay_tiers',?,datetime('now')) ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')", $json);
    } else {
        query("INSERT INTO muse_settings(k,v) VALUES('pay_tiers',?) ON DUPLICATE KEY UPDATE v=VALUES(v), updated_at=NOW()", $json);
    }
    return ['tiers' => $tiers];
}

function config(string $key, bool $required = true): string {
    $env = getenv("WX_$key");
    if ($env !== false && $env !== '') {
        return trim($env);
    }
    $val = trim((string)appConfig('wx_' . strtolower($key), ''));
    if ($required) {
        check($val !== '', '微信商户参数未配置：WX_' . $key);
    }
    return $val;
}

function wxReadPem(string $value, string $label): string {
    if (str_contains($value, '-----BEGIN ')) {
        return $value;
    }
    $path = str_starts_with($value, 'file://') ? substr($value, 7) : $value;
    check(is_file($path) && is_readable($path), $label . '文件不存在或不可读（' . basename($path) . '）');
    $content = file_get_contents($path);
    check(is_string($content) && str_contains($content, '-----BEGIN '), $label . ' 文件内容格式无效');
    return $content;
}

function wxExpectedVerifySerial(string $pubPem): string {
    $configured = config('PUBLIC_ID', false);
    if ($configured !== '') {
        return $configured;
    }
    // 平台证书模式（platform_cert.pem）：自动从 X.509 证书解析序列号
    if (str_contains($pubPem, '-----BEGIN CERTIFICATE-----')) {
        $info = @openssl_x509_parse($pubPem);
        $hex = is_array($info) ? (string)($info['serialNumberHex'] ?? '') : '';
        check($hex !== '', '无法从平台证书解析序列号，请检查 platform_cert.pem');
        return strtoupper($hex);
    }
    check(false, '公钥模式必须配置 wx_public_id（PUB_KEY_ID_...），或改用平台证书 platform_cert.pem');
    return '';
}

function verifyWx(array $h, string $raw): void {
    $ts = (string)($h['wechatpay-timestamp'] ?? '');
    $nonce = (string)($h['wechatpay-nonce'] ?? '');
    $serial = (string)($h['wechatpay-serial'] ?? '');
    $pubPem = wxReadPem(config('PUBLIC_FILE'), '微信验签证书/公钥');
    $expected = wxExpectedVerifySerial($pubPem);

    $serialOk = str_starts_with($expected, 'PUB_KEY_ID_')
        ? ($serial === $expected)
        : (ltrim(strtoupper($serial), '0') === ltrim(strtoupper($expected), '0'));
    check($serialOk, '微信验签证书/公钥序列号不匹配');
    check(ctype_digit($ts) && abs(time() - (int)$ts) <= 300 && $nonce !== '', '微信回调时间戳或随机串无效');

    $sig = base64_decode((string)($h['wechatpay-signature'] ?? ''), true);
    $pubKey = openssl_pkey_get_public($pubPem);
    check($pubKey !== false, '无法加载微信验签公钥，请检查证书文件');
    check($sig !== false && openssl_verify("$ts\n$nonce\n$raw\n", $sig, $pubKey, OPENSSL_ALGO_SHA256) === 1, '微信验签失败');
}

function wxRequest(string $method, string $path, ?string $body = null): array {
    $merchant = config('MCHID');
    $publicId = config('PUBLIC_ID', false);
    $ts = (string)time();
    $nonce = bin2hex(random_bytes(16));
    $payload = $body ?? '';
    $privPem = wxReadPem(config('PRIVATE_FILE'), '商户私钥');
    check(openssl_sign("$method\n$path\n$ts\n$nonce\n$payload\n", $sig, $privPem, OPENSSL_ALGO_SHA256), '商户私钥签名失败，请检查 PRIVATE_FILE');

    $auth = sprintf(
        'WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",timestamp="%s",serial_no="%s",signature="%s"',
        $merchant, $nonce, $ts, config('SERIAL'), base64_encode($sig)
    );
    $reqHeaders = [
        "Authorization: $auth",
        'Accept: application/json',
        'User-Agent: Muse/1',
    ];
    // 仅微信支付公钥模式（PUB_KEY_ID_...）需要携带 Wechatpay-Serial
    if (str_starts_with($publicId, 'PUB_KEY_ID_')) {
        $reqHeaders[] = "Wechatpay-Serial: $publicId";
    }
    if ($body !== null) {
        $reqHeaders[] = 'Content-Type: application/json';
    }

    $ch = curl_init('https://api.mch.weixin.qq.com' . $path);
    $respHeaders = [];
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => $reqHeaders,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $respHeaders[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        },
    ];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if (!is_string($raw) || $code !== 200) {
        error_log("WeChatPay $method $path failed HTTP $code: " . ($err ?: mb_substr((string)$raw, 0, 300)));
        $wxErr = is_string($raw) ? json_decode($raw, true) : null;
        $detail = is_array($wxErr) && (!empty($wxErr['code']) || !empty($wxErr['message']))
            ? trim(($wxErr['code'] ?? '') . ' ' . ($wxErr['message'] ?? ''))
            : '';
        throw new DomainException('微信支付请求失败（HTTP ' . $code . ($detail !== '' ? '：' . $detail : '') . '）');
    }
    verifyWx($respHeaders, $raw);
    return json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
}

function nativePay(int $uid, float|int $yuan): array {
    $cents = (int)round((float)$yuan * 100);
    $tier = null;
    foreach (payTiers() as $item) {
        if ($item['cents'] === $cents) {
            $tier = $item;
            break;
        }
    }
    check($tier !== null, '所选充值档位已更新，请刷新页面后重试');
    if (function_exists('reserveRateSlot')) {
        reserveRateSlot('pay:' . $uid, 15, 600, '下单过于频繁，请稍后再试');
    }
    $notifyUrl = config('NOTIFY');
    check(str_starts_with($notifyUrl, 'https://'), '微信支付回调地址必须为公网 HTTPS');
    check(strlen(config('V3_KEY')) === 32, '微信 APIv3 密钥必须为 32 字节');
    wxExpectedVerifySerial(wxReadPem(config('PUBLIC_FILE'), '微信验签证书/公钥'));

    $order = bin2hex(random_bytes(16));
    $body = json_encode([
        'appid' => config('APPID'),
        'mchid' => config('MCHID'),
        'description' => 'Muse 创作积分',
        'out_trade_no' => $order,
        'notify_url' => $notifyUrl,
        'amount' => ['total' => $tier['cents'], 'currency' => 'CNY'],
    ], JSON_THROW_ON_ERROR);

    $res = wxRequest('POST', '/v3/pay/transactions/native', $body);
    $url = (string)($res['code_url'] ?? '');
    check(str_starts_with($url, 'weixin://'), '微信未返回有效支付二维码');
    query('INSERT INTO orders(id,owner,amount,points) VALUES(?,?,?,?)', $order, $uid, $tier['cents'], $tier['points']);
    return ['order' => $order, 'code_url' => $url, 'yuan' => $tier['yuan'], 'points' => $tier['points']];
}

function payment(array $p): void {
    check(
        ($p['appid'] ?? '') === config('APPID')
        && ($p['mchid'] ?? '') === config('MCHID')
        && ($p['trade_state'] ?? '') === 'SUCCESS'
        && ($p['amount']['currency'] ?? '') === 'CNY'
        && !empty($p['transaction_id'])
        && !empty($p['out_trade_no']),
        '微信支付订单参数校验失败'
    );
    $o = query('SELECT * FROM orders WHERE id=?' . forUpdateSql(), (string)$p['out_trade_no'])->fetch();
    check($o && $o['id'] === $p['out_trade_no'] && (int)$o['amount'] === (int)($p['amount']['total'] ?? -1), '订单不存在或金额不匹配');
    if ($o['paid']) {
        check($o['trade'] === $p['transaction_id'], '交易单号冲突');
        return;
    }
    $updated = query('UPDATE orders SET trade=?,paid=' . nowSql() . ' WHERE id=? AND paid IS NULL', (string)$p['transaction_id'], $o['id'])->rowCount();
    if ($updated !== 1) {
        $again = query('SELECT trade,paid FROM orders WHERE id=?', $o['id'])->fetch();
        check($again && $again['paid'] && $again['trade'] === $p['transaction_id'], '订单状态并发冲突');
        return;
    }
    query('UPDATE users SET balance=balance+? WHERE id=?', (int)$o['points'], (int)$o['owner']);
}

function queryWxOrder(string $orderId, ?int $ownerUid = null): array {
    check(preg_match('/^[a-f0-9]{32}$/D', $orderId) === 1, '订单号格式无效');
    $o = $ownerUid !== null
        ? query('SELECT * FROM orders WHERE id=? AND owner=?', $orderId, $ownerUid)->fetch()
        : query('SELECT * FROM orders WHERE id=?', $orderId)->fetch();
    check((bool)$o, '订单不存在');
    if ($o['paid']) {
        return ['paid' => true, 'trade_state' => 'SUCCESS', 'points' => (int)$o['points'], 'trade' => (string)$o['trade']];
    }
    $path = '/v3/pay/transactions/out-trade-no/' . rawurlencode($orderId) . '?mchid=' . rawurlencode(config('MCHID'));
    $res = wxRequest('GET', $path);
    $state = (string)($res['trade_state'] ?? 'NOTPAY');
    if ($state === 'SUCCESS') {
        beginWriteTransaction();
        try {
            payment($res);
            db()->commit();
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            throw $e;
        }
        return ['paid' => true, 'trade_state' => 'SUCCESS', 'points' => (int)$o['points'], 'trade' => (string)($res['transaction_id'] ?? '')];
    }
    return ['paid' => false, 'trade_state' => $state, 'points' => (int)$o['points'], 'trade' => ''];
}
