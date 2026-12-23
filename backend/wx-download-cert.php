<?php
declare(strict_types=1);

/**
 * 一键下载微信支付平台证书到 cert/platform_cert.pem
 * 用法：php backend/wx-download-cert.php
 */
require __DIR__ . '/core.php';
require __DIR__ . '/pay.php';

check(PHP_SAPI === 'cli', '请通过终端 CLI 运行：php backend/wx-download-cert.php');

$mchid = config('MCHID');
$serial = config('SERIAL');
$v3Key = config('V3_KEY');
check(strlen($v3Key) === 32, 'wx_v3_key 必须为 32 位');
$privPem = wxReadPem(config('PRIVATE_FILE'), '商户私钥');

$path = '/v3/certificates';
$ts = (string)time();
$nonce = bin2hex(random_bytes(16));
check(openssl_sign("GET\n$path\n$ts\n$nonce\n\n", $sig, $privPem, OPENSSL_ALGO_SHA256), '商户私钥签名失败');

$auth = sprintf(
    'WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",timestamp="%s",serial_no="%s",signature="%s"',
    $mchid, $nonce, $ts, $serial, base64_encode($sig)
);

$ch = curl_init('https://api.mch.weixin.qq.com' . $path);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_HTTPHEADER => [
        "Authorization: $auth",
        'Accept: application/json',
        'User-Agent: Muse/1',
    ],
]);
$raw = curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$err = curl_error($ch);
curl_close($ch);

if (!is_string($raw) || $code !== 200) {
    fwrite(STDERR, "下载平台证书失败（HTTP $code）：" . ($err ?: $raw) . "\n");
    fwrite(STDERR, "若你的商户已全面切换为「微信支付公钥模式」，请到微信支付商户平台 -> 账户中心 -> API安全 -> 微信支付公钥 下载 pub_key.pem。\n");
    exit(1);
}

$json = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
$list = $json['data'] ?? [];
if (!is_array($list) || !$list) {
    fwrite(STDERR, "微信未返回平台证书，请确认商户是否已切换为微信支付公钥模式。\n");
    exit(1);
}

// 选取有效期最晚的平台证书
usort($list, static fn(array $a, array $b): int => strcmp((string)($b['expire_time'] ?? ''), (string)($a['expire_time'] ?? '')));
$certItem = $list[0];
$enc = $certItem['encrypt_certificate'] ?? [];
$data = base64_decode((string)($enc['ciphertext'] ?? ''), true);
check($data !== false && strlen($data) > 16, '证书密文无效');

$pem = openssl_decrypt(
    substr($data, 0, -16),
    'aes-256-gcm',
    $v3Key,
    OPENSSL_RAW_DATA,
    (string)($enc['nonce'] ?? ''),
    substr($data, -16),
    (string)($enc['associated_data'] ?? '')
);
check(is_string($pem) && str_contains($pem, '-----BEGIN CERTIFICATE-----'), '平台证书解密失败，请核对 wx_v3_key');

$target = (string)appConfig('wx_public_file', __DIR__ . '/../cert/platform_cert.pem');
$dir = dirname($target);
if (!is_dir($dir)) mkdir($dir, 0755, true);
check(file_put_contents($target, $pem) !== false, '写入证书文件失败：' . $target);
@chmod($target, 0644);

echo "下载成功！\n";
echo "证书序列号：" . ($certItem['serial_no'] ?? '') . "\n";
echo "有效期至：" . ($certItem['expire_time'] ?? '') . "\n";
echo "已保存至：$target\n";
