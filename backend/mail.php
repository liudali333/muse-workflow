<?php
declare(strict_types=1);

function mailTables(): void {
    try {
        query('SELECT m.id,c.ticket FROM muse_mail m, muse_codes c WHERE 1=0');
    } catch(PDOException $e) {
        $engine=isSqlite()?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
        query('CREATE TABLE IF NOT EXISTS muse_mail (id INT PRIMARY KEY, host VARCHAR(255) NOT NULL, port INT NOT NULL, security VARCHAR(12) NOT NULL, sender VARCHAR(254) NOT NULL, username VARCHAR(254) NOT NULL, secret TEXT NOT NULL)'.$engine);
        query('CREATE TABLE IF NOT EXISTS muse_codes (ticket VARCHAR(64) PRIMARY KEY, digest VARCHAR(255) NOT NULL, expires BIGINT NOT NULL, attempts INT NOT NULL)'.$engine);
    }
}
function emailAddress(string $name): string {
    $email=strtolower(trim($name));
    check(strlen($email)<=254 && filter_var($email,FILTER_VALIDATE_EMAIL)!==false,'请填写有效的邮箱地址');
    return $email;
}
function mailSettings(): array {
    mailTables();
    return query('SELECT * FROM muse_mail WHERE id=1')->fetch() ?: [];
}
function mailAdmin(string $op,array $p): array {
    $old=mailSettings();
    if($op==='admin_mail_test'){
        sendMuseMail($old,emailAddress((string)($p['to']??'')),'Muse 发件测试','发件邮箱配置正常，可以发送注册验证码。',true);
        return ['sent'=>true];
    }
    if($op==='admin_mail_save'){
        $host=strtolower(trim((string)$p['host']));
        $port=(int)$p['port'];
        $security=(string)$p['security'];
        $sender=emailAddress((string)$p['sender']);
        $username=trim((string)$p['username'])?:$sender;
        checkMailUsername($host,$username);
        $secret=(string)($p['secret']??'');
        check(filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) && str_contains($host,'.') && !filter_var($host,FILTER_VALIDATE_IP),'请填写 SMTP 服务器域名');
        check(in_array($security,['ssl','tls'],true)&&$port>=1&&$port<=65535,'请检查加密方式和端口');
        check(strlen($username)<=254&&!preg_match('/[\r\n]/',$username),'请检查 SMTP 用户名');
        if($secret===''&&$old&&$host===$old['host']&&$username===$old['username']&&$port===(int)$old['port']&&$security===$old['security'])$secret=$old['secret'];
        check($secret!==''&&strlen($secret)<=1024,'新增或更换服务器、端口、加密方式、账号时需填写授权码');
        if(!isSqlite()){
            $field=query("SHOW COLUMNS FROM users LIKE 'name'")->fetch();
            if(preg_match('/^varchar\((\d+)\)$/i',$field['Type'],$match)&&(int)$match[1]<254)
                query('ALTER TABLE users MODIFY name VARCHAR(254) NOT NULL');
        }
        query('REPLACE INTO muse_mail(id,host,port,security,sender,username,secret) VALUES(1,?,?,?,?,?,?)',$host,$port,$security,$sender,$username,$secret);
        $old=mailSettings();
    }
    unset($old['secret']);
    return ['config'=>$old,'configured'=>!!$old];
}
function checkMailUsername(string $host,string $username): void {
    if($host==='smtp.qq.com'){
        check((bool)filter_var($username,FILTER_VALIDATE_EMAIL),'QQ 邮箱的 SMTP 用户名请填完整邮箱地址，或留空使用发件邮箱。修改后请重新输入授权码并保存。');
    }
}
function smtpFailureHint(string $detail): string {
    $message=strtolower($detail);
    return match(true){
        str_contains($message,'could not authenticate'),str_contains($message,'535 ')=>'SMTP 认证失败，请检查完整邮箱地址、SMTP 服务是否开启及授权码。请勿使用邮箱登录密码。',
        str_contains($message,'certificate verify failed')=>'TLS 证书校验失败，请检查服务器时间、域名和 CA 证书。',
        str_contains($message,'getaddrinfo')=>'SMTP 域名解析失败，请检查发件服务器域名及 DNS。',
        str_contains($message,'timed out')=>'SMTP 连接超时，请检查宝塔服务器是否允许出站访问所选端口。',
        str_contains($message,'connect to smtp'),str_contains($message,'smtp connect() failed')=>'SMTP 连接失败，请检查服务器地址、出站端口和加密方式。',
        str_contains($message,'from address failed')=>'发件地址被拒绝，请核对发件邮箱与授权账号。',
        str_contains($message,'recipients failed')=>'收件地址被拒绝，请检查测试收件邮箱。',
        str_contains($message,'data not accepted')=>'邮件内容被服务器拒绝，请检查发信限制。',
        default=>'邮件发送失败，请检查 SMTP 服务状态和发件限制。'
    };
}
function sendMuseMail(array $cfg,string $to,string $subject,string $body,bool $diagnose=false): void {
    check(!!$cfg,'尚未配置发件邮箱，请联系管理员');
    if($diagnose)checkMailUsername($cfg['host'],$cfg['username']);
    check(extension_loaded('openssl'),'发件服务缺少 PHP OpenSSL 扩展');
    foreach(['Exception','SMTP','PHPMailer'] as $class)require_once __DIR__.'/PHPMailer/'.$class.'.php';
    $mail=new PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->CharSet='UTF-8';
        $mail->Timeout=12;
        $mail->Host=$cfg['host'];
        $mail->Port=(int)$cfg['port'];
        $mail->SMTPSecure=$cfg['security'];
        $mail->SMTPAuth=true;
        $mail->Username=$cfg['username'];
        $mail->Password=$cfg['secret'];
        $mail->setFrom($cfg['sender'],'Muse');
        $mail->addAddress($to);
        $mail->Subject=$subject;
        $mail->Body=$body;
        $mail->send();
    } catch(Throwable $e) {
        throw new DomainException($diagnose?smtpFailureHint($e->getMessage().' '.$mail->ErrorInfo):'验证码发送失败，请稍后重试或联系管理员');
    }
}
function reserveRateSlot(string $key,int $limit,int $ttl,string $error='操作过于频繁，请稍后再试'): void {
    mailTables();
    $now=time();
    $ticket=hash('sha256',$key);
    query('DELETE FROM muse_codes WHERE ticket=? AND expires<=?',$ticket,$now);
    $verb=isSqlite()?'INSERT OR IGNORE':'INSERT IGNORE';
    query("$verb INTO muse_codes(ticket,digest,expires,attempts) VALUES(?,'',?,0)",$ticket,$now+$ttl);
    check(query('UPDATE muse_codes SET attempts=attempts+1 WHERE ticket=? AND attempts<?',$ticket,$limit)->rowCount()===1,$error);
}
function checkRateAvailable(string $key,int $limit,string $error='尝试次数过多，请稍后再试'): void {
    mailTables();
    $ticket=hash('sha256',$key);
    $row=query('SELECT attempts,expires FROM muse_codes WHERE ticket=?',$ticket)->fetch();
    if($row && (int)$row['expires']>time()){
        check((int)$row['attempts']<$limit,$error);
    }
}
function recordRateFailure(string $key,int $ttl): void {
    mailTables();
    $now=time();
    $ticket=hash('sha256',$key);
    query('DELETE FROM muse_codes WHERE ticket=? AND expires<=?',$ticket,$now);
    $verb=isSqlite()?'INSERT OR IGNORE':'INSERT IGNORE';
    query("$verb INTO muse_codes(ticket,digest,expires,attempts) VALUES(?,'',?,0)",$ticket,$now+$ttl);
    query('UPDATE muse_codes SET attempts=attempts+1 WHERE ticket=?',$ticket);
}
function clearRateKey(string $key): void {
    mailTables();
    query('DELETE FROM muse_codes WHERE ticket=?',hash('sha256',$key));
}
function reserveMailSlot(string $key,int $limit,int $ttl): void {
    reserveRateSlot($key,$limit,$ttl,'发送次数过多，请稍后再试');
}
function sendSignupCode(string $email): bool {
    $cfg=mailSettings();
    check(!!$cfg,'尚未配置发件邮箱，请联系管理员');
    query('DELETE FROM muse_codes WHERE expires<=?',time());
    reserveMailSlot('ip:'.clientIp(),30,3600);
    reserveMailSlot('wait:'.$email,1,60);
    reserveMailSlot('mail:'.$email,6,3600);
    check(!query('SELECT id FROM users WHERE name=?',$email)->fetch(),'邮箱已注册，请直接登录');
    $code=(string)random_int(100000,999999);
    $ticket=hash('sha256','code:'.$email);
    $digest=password_hash($code,PASSWORD_DEFAULT);
    query('REPLACE INTO muse_codes(ticket,digest,expires,attempts) VALUES(?,?,?,0)',$ticket,$digest,time()+600);
    try{
        sendMuseMail($cfg,$email,'Muse 注册验证码',"您的注册验证码为 {$code}，10 分钟内有效。请勿向他人透露。如非本人操作，请忽略。");
    }catch(Throwable $e){
        query('DELETE FROM muse_codes WHERE ticket=? AND digest=?',$ticket,$digest);
        throw $e;
    }
    return true;
}
function registerEmail(string $email,string $password,array $p): void {
    check($password===($p['repeat']??null),'两次输入的密码不一致');
    $code=trim((string)($p['code']??''));
    check((bool)preg_match('/^[0-9]{6}$/D',$code),'请输入 6 位邮箱验证码');
    mailTables();
    $ticket=hash('sha256','code:'.$email);
    $row=query('SELECT digest FROM muse_codes WHERE ticket=? AND expires>? AND attempts<5',$ticket,time())->fetch();
    $error='验证码无效、已过期或错误次数过多，请重新获取';
    check((bool)$row,$error);
    check(query('UPDATE muse_codes SET attempts=attempts+1 WHERE ticket=? AND digest=? AND attempts<5',$ticket,$row['digest'])->rowCount()===1,$error);
    check(password_verify($code,$row['digest']),'验证码错误，请核对邮件');
    $hash=password_hash($password,PASSWORD_DEFAULT);
    db()->beginTransaction();
    check(query('DELETE FROM muse_codes WHERE ticket=? AND digest=? AND expires>?',$ticket,$row['digest'],time())->rowCount()===1,$error);
    query('INSERT INTO users(name,hash) VALUES(?,?)',$email,$hash);
    db()->commit();
}
