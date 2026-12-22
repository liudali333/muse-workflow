<?php
declare(strict_types=1);
require __DIR__.'/core.php';
require __DIR__.'/pay.php';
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
try {
    $raw=(string)file_get_contents('php://input');
    verifyWx(requestHeadersLower(),$raw);
    $event=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
    $r=$event['resource']??[];
    check(($event['event_type']??'')==='TRANSACTION.SUCCESS' && ($r['algorithm']??'')==='AEAD_AES_256_GCM');
    $data=base64_decode((string)($r['ciphertext']??''),true);
    check($data!==false && strlen($data)>16 && strlen(config('V3_KEY'))===32);
    $plain=openssl_decrypt(substr($data,0,-16),'aes-256-gcm',config('V3_KEY'),OPENSSL_RAW_DATA,
        (string)($r['nonce']??''),substr($data,-16),(string)($r['associated_data']??''));
    check(is_string($plain));
    beginWriteTransaction();
    payment(json_decode($plain,true,16,JSON_THROW_ON_ERROR));
    db()->commit();
    http_response_code(204);
} catch(Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    error_log($e->getMessage());
    header('Content-Type: application/json');
    http_response_code(400);
    echo json_encode(['code'=>'FAIL','message'=>'处理失败']);
}
