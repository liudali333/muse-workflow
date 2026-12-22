<?php
declare(strict_types=1);
require __DIR__.'/core.php';
require __DIR__.'/pay.php';
try {
    $raw=file_get_contents('php://input');
    verifyWx(array_change_key_case(getallheaders()),$raw);
    $event=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
    $r=$event['resource'];
    check($event['event_type']==='TRANSACTION.SUCCESS' && $r['algorithm']==='AEAD_AES_256_GCM');
    $data=base64_decode($r['ciphertext'],true);
    check($data!==false && strlen($data)>16 && strlen(config('V3_KEY'))===32);
    $plain=openssl_decrypt(substr($data,0,-16),'aes-256-gcm',config('V3_KEY'),OPENSSL_RAW_DATA,
        $r['nonce'],substr($data,-16),$r['associated_data']??'');
    check(is_string($plain));
    db()->beginTransaction();
    payment(json_decode($plain,true,16,JSON_THROW_ON_ERROR));
    db()->commit();
    http_response_code(204);
} catch(Throwable $e) {
    error_log($e->getMessage());
    http_response_code(400);
}
