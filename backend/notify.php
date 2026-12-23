<?php
declare(strict_types=1);
require __DIR__ . '/core.php';
require __DIR__ . '/pay.php';

if (isSqlite()) {
    ensureSqliteSchema();
}

function requestHeadersLower(): array {
    if (function_exists('getallheaders')) {
        $h = getallheaders();
        if (is_array($h)) return array_change_key_case($h);
    }
    $out = [];
    foreach ($_SERVER as $k => $v) {
        if (str_starts_with($k, 'HTTP_')) {
            $out[strtolower(str_replace('_', '-', substr($k, 5)))] = (string)$v;
        }
    }
    return $out;
}

header('Content-Type: application/json; charset=utf-8');

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
    http_response_code(405);
    echo json_encode(['code' => 'FAIL', 'message' => '仅支持 POST 回调'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $raw = (string)file_get_contents('php://input');
    check($raw !== '', '回调报文为空');
    verifyWx(requestHeadersLower(), $raw);

    $event = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    check(is_array($event), '回调报文 JSON 无效');
    $r = $event['resource'] ?? [];
    check(
        ($event['event_type'] ?? '') === 'TRANSACTION.SUCCESS'
        && ($r['algorithm'] ?? '') === 'AEAD_AES_256_GCM',
        '非支付成功事件或加密算法不支持'
    );

    $v3Key = config('V3_KEY');
    $data = base64_decode((string)($r['ciphertext'] ?? ''), true);
    check($data !== false && strlen($data) > 16 && strlen($v3Key) === 32, '密文或 APIv3 密钥无效');

    $plain = openssl_decrypt(
        substr($data, 0, -16),
        'aes-256-gcm',
        $v3Key,
        OPENSSL_RAW_DATA,
        (string)($r['nonce'] ?? ''),
        substr($data, -16),
        (string)($r['associated_data'] ?? '')
    );
    check(is_string($plain), '微信回调解密失败');

    $payload = json_decode($plain, true, 16, JSON_THROW_ON_ERROR);
    check(is_array($payload), '解密报文 JSON 无效');

    beginWriteTransaction();
    payment($payload);
    db()->commit();

    http_response_code(200);
    echo json_encode(['code' => 'SUCCESS', 'message' => '成功'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    error_log('WeChatPay notify error: ' . $e->getMessage());
    http_response_code(400);
    echo json_encode(['code' => 'FAIL', 'message' => '处理失败'], JSON_UNESCAPED_UNICODE);
}
