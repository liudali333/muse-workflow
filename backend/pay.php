<?php
declare(strict_types=1);
function config(string $key): string {
    $value=getenv("WX_$key");
    check((bool)$value,'微信商户参数未配置');
    return $value;
}
function verifyWx(array $h,string $raw): void {
    $ts=$h['wechatpay-timestamp']??'';
    $nonce=$h['wechatpay-nonce']??'';
    check(($h['wechatpay-serial']??'')===config('PUBLIC_ID') && ctype_digit($ts) && abs(time()-(int)$ts)<=300 && $nonce!=='');
    $sig=base64_decode($h['wechatpay-signature']??'',true);
    check($sig!==false && openssl_verify("$ts\n$nonce\n$raw\n",$sig,'file://'.config('PUBLIC_FILE'),OPENSSL_ALGO_SHA256)===1,'微信验签失败');
}
function nativePay(int $uid,int $yuan): string {
    check(in_array($yuan,[10,50,100],true));
    if (function_exists('reserveRateSlot')) {
        reserveRateSlot('pay:'.$uid, 15, 600, '下单过于频繁，请稍后再试');
    }
    $order=bin2hex(random_bytes(16));
    $merchant=config('MCHID');
    $body=json_encode(['appid'=>config('APPID'),'mchid'=>$merchant,'description'=>'Muse 创作积分',
        'out_trade_no'=>$order,'notify_url'=>config('NOTIFY'),'amount'=>['total'=>$yuan*100,'currency'=>'CNY']],JSON_THROW_ON_ERROR);
    check(strlen(config('V3_KEY'))===32 && is_readable(config('PUBLIC_FILE')) && config('PUBLIC_ID')!=='');
    $path='/v3/pay/transactions/native';
    $ts=time();
    $nonce=bin2hex(random_bytes(16));
    check(openssl_sign("POST\n$path\n$ts\n$nonce\n$body\n",$sig,'file://'.config('PRIVATE_FILE'),OPENSSL_ALGO_SHA256));
    $auth=sprintf('WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",timestamp="%s",serial_no="%s",signature="%s"',
        $merchant,$nonce,$ts,config('SERIAL'),base64_encode($sig));
    $ch=curl_init('https://api.mch.weixin.qq.com'.$path);
    $headers=[];
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>12,CURLOPT_POSTFIELDS=>$body,
        CURLOPT_HTTPHEADER=>["Authorization: $auth",'Accept: application/json','Content-Type: application/json','User-Agent: Muse/1'],
        CURLOPT_HEADERFUNCTION=>static function($ch,string $line) use (&$headers): int {
            if (str_contains($line,':')) {
                [$k,$v]=explode(':',$line,2);
                $headers[strtolower($k)]=trim($v);
            }
            return strlen($line);
        }]);
    $raw=curl_exec($ch);
    check(is_string($raw) && curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===200,'微信下单失败，请核对商户配置');
    verifyWx($headers,$raw);
    $url=json_decode($raw,true,16,JSON_THROW_ON_ERROR)['code_url']??'';
    check(str_starts_with($url,'weixin://'));
    query('INSERT INTO orders(id,owner,amount,points) VALUES(?,?,?,?)',$order,$uid,$yuan*100,$yuan*10);
    return $url;
}
function payment(array $p): void {
    check(($p['appid']??'')===config('APPID') && ($p['mchid']??'')===config('MCHID')
        && ($p['trade_state']??'')==='SUCCESS' && ($p['amount']['currency']??'')==='CNY' && !empty($p['transaction_id']));
    $o=query('SELECT * FROM orders WHERE id=?'.forUpdateSql(),$p['out_trade_no'])->fetch();
    check($o && $o['id']===$p['out_trade_no'] && (int)$o['amount']===(int)$p['amount']['total']);
    if ($o['paid']) {
        check($o['trade']===$p['transaction_id']);
        return;
    }
    $updated=query('UPDATE orders SET trade=?,paid='.nowSql().' WHERE id=? AND paid IS NULL',$p['transaction_id'],$o['id'])->rowCount();
    if ($updated !== 1) {
        $again=query('SELECT trade,paid FROM orders WHERE id=?',$o['id'])->fetch();
        check($again && $again['paid'] && $again['trade']===$p['transaction_id']);
        return;
    }
    query('UPDATE users SET balance=balance+? WHERE id=?',(int)$o['points'],(int)$o['owner']);
}