<?php
declare(strict_types=1);

require_once __DIR__ . '/hatch.php';

class MuseApiException extends RuntimeException {
    public function __construct(string $message, public string $kind = 'transient', int $code = 0) {
        parent::__construct($message, $code);
    }
}

function museClassifyHttpError(int $code, string $body): string {
    $low = strtolower($body);
    if (in_array($code, [401, 403], true) || str_contains($low, 'unauthorized') || str_contains($low, 'invalid session') || str_contains($low, 'login required')) {
        return 'auth';
    }
    if ($code === 429 || str_contains($low, 'rate limit') || str_contains($low, 'quota') || str_contains($low, 'too many requests')) {
        return 'rate_limit';
    }
    if ($code === 400 && (str_contains($low, 'policy') || str_contains($low, 'safety') || str_contains($low, 'moderation') || str_contains($low, 'nsfw'))) {
        return 'fatal';
    }
    return 'transient';
}

function museResolveRedirectUrl(string $currentUrl, string $location): string {
    $location = trim($location);
    check($location !== '' && strlen($location) <= 2048, '重定向地址无效');
    if (preg_match('~^https?://~i', $location)) {
        return $location;
    }
    $base = parse_url($currentUrl);
    $scheme = strtolower($base['scheme'] ?? '');
    $host = $base['host'] ?? '';
    check(in_array($scheme, ['http', 'https'], true) && $host !== '', '重定向地址无效');
    $port = isset($base['port']) ? ':' . $base['port'] : '';
    if (str_starts_with($location, '//')) {
        return $scheme . ':' . $location;
    }
    if (str_starts_with($location, '/')) {
        return $scheme . '://' . $host . $port . $location;
    }
    $dir = preg_replace('~/[^/]*$~', '/', (string)($base['path'] ?? '/'));
    return $scheme . '://' . $host . $port . $dir . $location;
}

function museResolveProxy(array $account, string $targetUrl = ''): string {
    $own = trim((string)($account['proxy'] ?? ''));
    if ($own !== '') return $own;
    if ($targetUrl !== '') {
        $host = strtolower(trim((string)(parse_url($targetUrl, PHP_URL_HOST) ?? ''), '[]'));
        if (in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            return '';
        }
    }
    $global = trim((string)(getenv('MUSE_PROXY') ?: appConfig('muse_proxy', '')));
    if ($global !== '') return $global;
    $envProxy = getenv('HTTPS_PROXY') ?: getenv('https_proxy') ?: getenv('ALL_PROXY') ?: getenv('all_proxy') ?: '';
    return is_string($envProxy) ? trim($envProxy) : '';
}

function museCurlRequest(array $account, string $url, string $method = 'GET', ?array $jsonBody = null, int $timeout = 60, array $extraHeaders = []): array {
    $baseOrigin = urlOrigin((string)($account['base_url'] ?: 'https://muse.ai'));
    $currentUrl = $url;
    $currentMethod = strtoupper($method);
    $currentBody = $jsonBody;
    $maxRedirects = 5;

    for ($hop = 0; $hop <= $maxRedirects; $hop++) {
        $sameOrigin = urlOrigin($currentUrl) === $baseOrigin;
        if (!$sameOrigin) {
            validateRemoteMediaUrl($currentUrl);
            assertPublicHost((string)(parse_url($currentUrl, PHP_URL_HOST) ?? ''));
        }

        $ch = curl_init($currentUrl);
        $setCookies = [];
        $location = '';
        $headerMap = [
            'user-agent' => 'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            'accept' => 'Accept: application/json, text/plain, */*',
        ];
        if ($sameOrigin) {
            if (($account['mode'] ?? '') === 'muse_cookie') {
                $base = rtrim((string)($account['base_url'] ?: 'https://muse.ai'), '/');
                $headerMap['origin'] = 'Origin: ' . $base;
                $headerMap['referer'] = 'Referer: ' . $base . '/';
                if (!empty($account['cookie'])) {
                    $headerMap['cookie'] = 'Cookie: ' . $account['cookie'];
                }
            } elseif (!empty($account['api_key'])) {
                $headerMap['authorization'] = 'Authorization: Bearer ' . $account['api_key'];
            }
        }
        if ($currentBody !== null) {
            $headerMap['content-type'] = 'Content-Type: application/json';
        }
        foreach ($extraHeaders as $h) {
            $pos = strpos($h, ':');
            if ($pos !== false) {
                $headerMap[strtolower(trim(substr($h, 0, $pos)))] = $h;
            } else {
                $headerMap[] = $h;
            }
        }
        $headers = array_values($headerMap);

        $opts = [
            CURLOPT_CUSTOMREQUEST => $currentMethod,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$setCookies, &$location): int {
                if (stripos($line, 'set-cookie:') === 0) {
                    $setCookies[] = trim(substr($line, 11));
                } elseif (stripos($line, 'location:') === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            },
        ];
        if ($currentBody !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($currentBody, JSON_THROW_ON_ERROR);
        }
        $proxy = museResolveProxy($account, $currentUrl);
        if ($proxy !== '') {
            $opts[CURLOPT_PROXY] = $proxy;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $ctype = (string)(curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: '');
        curl_close($ch);

        if ($sameOrigin && $setCookies && !empty($account['id']) && ($account['mode'] ?? '') === 'muse_cookie') {
            $merged = poolMergeSetCookies((string)$account['cookie'], $setCookies);
            if ($merged !== (string)$account['cookie']) {
                $account['cookie'] = $merged;
                poolUpdateCookie((int)$account['id'], $merged);
            }
        }

        if ($body === false) {
            throw new MuseApiException('网络请求失败：' . $err, 'transient');
        }
        if (in_array($code, [301, 302, 303, 307, 308], true) && $location !== '' && $hop < $maxRedirects) {
            $currentUrl = museResolveRedirectUrl($currentUrl, $location);
            if (in_array($code, [301, 302, 303], true) && $currentMethod !== 'HEAD') {
                $currentMethod = 'GET';
                $currentBody = null;
            }
            continue;
        }
        return ['code' => $code, 'body' => $body, 'content_type' => $ctype, 'set_cookies' => $setCookies];
    }
    throw new MuseApiException('重定向次数过多', 'transient');
}

function museInspectSession(mixed $data): array {
    if (!is_array($data)) return ['ok' => false, 'vm_id' => '', 'reason' => 'format'];
    $scopes = [$data];
    if (isset($data['data']) && is_array($data['data'])) {
        $scopes[] = $data['data'];
    }
    foreach ($scopes as $p) {
        if (($p['authenticated'] ?? null) === false || ($p['loggedIn'] ?? null) === false || ($p['logged_in'] ?? null) === false) {
            return ['ok' => false, 'vm_id' => '', 'reason' => 'unauthenticated'];
        }
        $status = strtolower(trim((string)($p['status'] ?? '')));
        if (in_array($status, ['unauthenticated', 'unauthorized', 'expired', 'invalid', 'logged_out', 'guest', 'error'], true)) {
            return ['ok' => false, 'vm_id' => '', 'reason' => 'unauthenticated'];
        }
        if ($status === 'unassigned') {
            return ['ok' => false, 'vm_id' => '', 'reason' => 'unassigned'];
        }
    }
    foreach ($scopes as $p) {
        $vmId = trim((string)($p['vm_id'] ?? $p['vmId'] ?? ''));
        $status = strtolower(trim((string)($p['status'] ?? '')));
        $vmState = trim((string)($p['vm_state'] ?? $p['vmState'] ?? ''));
        $hatchOk = isset($p['hatch']) && is_array($p['hatch']) && (!empty($p['hatch']['enabled']) || !empty($p['hatch']['gateway']) || !empty($p['hatch']['vm_id']) || !empty($p['hatch']['vmId']));
        $hasIdentity = !empty($p['user']) || !empty($p['authenticated']) || !empty($p['loggedIn']) || !empty($p['logged_in'])
            || !empty($p['id']) || !empty($p['uid']) || !empty($p['viewer_id']) || !empty($p['email']) || !empty($p['session']);
        if ($vmId !== '' || $status === 'assigned' || $vmState !== '' || $hatchOk || $hasIdentity) {
            return ['ok' => true, 'vm_id' => $vmId, 'reason' => 'ok'];
        }
    }
    return ['ok' => false, 'vm_id' => '', 'reason' => 'unknown'];
}

// Only expose fixed labels, never response bodies, raw headers or transport errors.
function museCheckFailure(?array $response, string $detailReason = ''): string {
    if (!$response) return '网络连接异常，未收到 HTTP 响应';
    $code = (int)$response['code'];
    $mime = strtolower(trim(explode(';', $response['content_type'] ?? '')[0]));
    $type = match ($mime) {
        'application/json','text/json','application/problem+json' => 'JSON',
        'text/html','application/xhtml+xml' => 'HTML',
        'text/plain' => '纯文本',
        '' => '类型未知',
        default => '其他类型'
    };
    $reason = match (true) {
        $code === 401 => '认证失败',
        $code === 403 => '访问受限，无法确认登录状态',
        $code === 429 => '请求过于频繁',
        $code >= 500 => '上游服务异常',
        $code >= 300 && $code < 400 => '收到重定向，无法确认登录状态',
        $code < 200 || $code >= 300 => '检测请求异常',
        !is_array(json_decode($response['body'] ?? '', true)) => '响应格式异常，无法确认登录状态',
        $detailReason === 'unauthenticated' => 'Cookie 登录态已失效，请重新获取',
        $detailReason === 'unassigned' => '会话未分配可用工作区，请先在网页端打开 Muse',
        default => '无法确认登录状态'
    };
    return "{$reason}（HTTP {$code} · {$type}）";
}

function museCheckAccount(array $account): array {
    if ($account['status'] === 'disabled') {
        return ['ok' => false, 'message' => '账号已停用，未执行检测', 'kind' => 'disabled'];
    }
    $id = (int)$account['id'];
    if (getenv('MUSE_MOCK') === '1') {
        query("UPDATE muse_accounts SET status='active', fail_count=0, cooldown_until=NULL, last_error='', last_check_at=" . nowSql() . ' WHERE id=?', $id);
        return ['ok' => true, 'message' => '模拟模式测活通过'];
    }
    $detailReason = '';
    try {
        $base = rtrim((string)$account['base_url'], '/');
        if ($account['mode'] === 'muse_cookie') {
            $res = museCurlRequest($account, $base . '/api/session?vm_state=live', 'GET', null, 15, hatchCookieHeaders($base));
            if ($res['code'] === 401 || $res['code'] === 403) {
                throw new MuseApiException('认证或访问受限', 'auth');
            }
            if ($res['code'] < 200 || $res['code'] >= 300) {
                throw new MuseApiException('会话检测异常 HTTP ' . $res['code'], museClassifyHttpError($res['code'], $res['body']));
            }
            $data = json_decode($res['body'], true);
            $session = museInspectSession($data);
            if (!$session['ok']) {
                $detailReason = $session['reason'];
                throw new MuseApiException('无法确认登录状态', 'auth');
            }
            // Silent VM wake keep-alive (best-effort, using latest refreshed cookies)
            try {
                $freshAcc = poolGet($id) ?: $account;
                $wakeBody = $session['vm_id'] !== ''
                    ? ['vm_id' => $session['vm_id'], 'retry_count' => 0, 'connect_attempt_id' => bin2hex(random_bytes(16))]
                    : [];
                museCurlRequest($freshAcc, $base . '/api/hatch/vm/wake', 'POST', $wakeBody, 12, hatchCookieHeaders($base));
            } catch (Throwable) {
                // ignore optional wake failures
            }
            query("UPDATE muse_accounts SET status='active', fail_count=0, cooldown_until=NULL, last_error='', last_check_at=" . nowSql() . ' WHERE id=?', $id);
            return ['ok' => true, 'message' => 'Muse 会话检测通过'];
        }

        // muse_api mode
        $res = museCurlRequest($account, $base . '/v1/models', 'GET', null, 15);
        if ($res['code'] < 200 || $res['code'] >= 300) {
            throw new MuseApiException('API 测活失败 HTTP ' . $res['code'], museClassifyHttpError($res['code'], $res['body']));
        }
        query("UPDATE muse_accounts SET status='active', fail_count=0, cooldown_until=NULL, last_error='', last_check_at=" . nowSql() . ' WHERE id=?', $id);
        return ['ok' => true, 'message' => 'API 节点可用'];
    } catch (MuseApiException $e) {
        $message = museCheckFailure($res ?? null, $detailReason);
        if ($e->kind === 'auth') {
            query(
                "UPDATE muse_accounts SET status='invalid', cooldown_until=NULL, last_error=?, last_check_at=" . nowSql() . ' WHERE id=?',
                $message, $id
            );
        } else {
            $cooldownSec = $e->kind === 'rate_limit' ? 300 : 60;
            query(
                "UPDATE muse_accounts SET status='cooldown', cooldown_until=" . futureSql($cooldownSec) . ', last_error=?, last_check_at=' . nowSql() . ' WHERE id=?',
                $message, $id
            );
        }
        return ['ok' => false, 'message' => $message, 'kind' => $e->kind];
    }
}

function museRunNodeDriver(array $account, array $payload): array {
    $node = getenv('MUSE_NODE') ?: (string)appConfig('muse_node', 'node');
    $driver = __DIR__ . '/muse-driver.mjs';
    check(is_file($driver), '缺少 muse-driver.mjs 驱动脚本');
    $outFile = sys_get_temp_dir() . '/muse_node_' . bin2hex(random_bytes(6)) . '.out';
    $errFile = sys_get_temp_dir() . '/muse_node_' . bin2hex(random_bytes(6)) . '.err';
    $spec = [
        0 => ['pipe', 'r'],
        1 => ['file', $outFile, 'w'],
        2 => ['file', $errFile, 'w'],
    ];
    $env = null;
    $cfgBrowser = (string)appConfig('muse_browser', '');
    if ($cfgBrowser !== '' && !getenv('MUSE_BROWSER')) {
        $env = array_merge($_ENV, getenv() ?: [], ['MUSE_BROWSER' => $cfgBrowser]);
    }
    $proc = proc_open([$node, $driver], $spec, $pipes, __DIR__, $env);
    if (!is_resource($proc)) {
        @unlink($outFile);
        @unlink($errFile);
        throw new MuseApiException('无法启动 Node 浏览器驱动，请确认已安装 Node.js 22+', 'transient');
    }
    try {
        fwrite($pipes[0], json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        fclose($pipes[0]);
        $deadline = microtime(true) + max(30, (int)(($payload['timeout_ms'] ?? 300000) / 1000) + 60);
        $timedOut = false;
        while (proc_get_status($proc)['running']) {
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($proc, 9);
                break;
            }
            usleep(100000);
        }
        $exit = proc_close($proc);
        $stdout = is_file($outFile) ? (string)@file_get_contents($outFile) : '';
        $stderr = is_file($errFile) ? (string)@file_get_contents($errFile) : '';
    } finally {
        @unlink($outFile);
        @unlink($errFile);
    }
    if ($timedOut) {
        throw new MuseApiException('Muse 浏览器驱动执行超时', 'transient');
    }

    $parsed = json_decode(trim((string)$stdout), true);
    if (!is_array($parsed)) {
        throw new MuseApiException('Muse 驱动返回异常（exit ' . $exit . '）：' . mb_substr(trim((string)$stderr ?: (string)$stdout), 0, 260), 'transient');
    }
    if (!empty($parsed['cookies']) && is_string($parsed['cookies']) && !empty($account['id'])) {
        $merged = poolMergeSetCookies((string)$account['cookie'], array_map(static fn($p) => $p, explode(';', $parsed['cookies'])));
        if ($merged !== (string)$account['cookie']) {
            poolUpdateCookie((int)$account['id'], $merged);
        }
    }
    if (empty($parsed['ok'])) {
        $kind = match ($parsed['error_kind'] ?? 'transient') {
            'auth' => 'auth',
            'rate_limit' => 'rate_limit',
            'fatal' => 'fatal',
            default => 'transient',
        };
        throw new MuseApiException((string)($parsed['error'] ?? 'Muse 浏览器生成失败'), $kind);
    }
    return $parsed;
}

function sourceImageData(string $sourceLocalPath): string {
    $bytes = file_get_contents($sourceLocalPath);
    check($bytes !== false && $bytes !== '', '上游参考图读取失败');
    $mime = detectMimeFromBytes($bytes);
    check(in_array($mime, ['image/png','image/jpeg','image/webp'], true), '参考图格式不支持');
    return 'data:'.$mime.';base64,'.base64_encode($bytes);
}

function museSubmitJob(array $account, array $job, ?string $sourceLocalPath = null): array {
    if (getenv('MUSE_MOCK') === '1') {
        if ($job['kind'] === 'text') {
            return ['state' => 'done', 'media_url' => 'Mock text output for: ' . $job['prompt'], 'local_media' => ''];
        }
        $ext = $job['kind'] === 'video' ? 'mp4' : 'png';
        $fileName = 'job_' . $job['id'] . '.' . $ext;
        $target = localMediaFile($fileName);
        if ($ext === 'png') {
            file_put_contents($target, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        } else {
            // Minimal valid ftyp+moov MP4 header bytes for mock tests
            file_put_contents($target, "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08free");
        }
        return ['state' => 'done', 'media_url' => '/v1/media/' . $fileName, 'local_media' => $fileName];
    }

    if ($account['mode'] === 'muse_cookie') {
        // Direct pure-PHP Hatch Noise WebSocket protocol (no Chrome or Node.js required)
        return hatchRunJob($account, $job, $sourceLocalPath);
    }

    if ($job['kind'] === 'text') {
        $content=$job['prompt'];
        if ($sourceLocalPath) {
            $content=[
                ['type'=>'text','text'=>$job['prompt']],
                ['type'=>'image_url','image_url'=>['url'=>sourceImageData($sourceLocalPath)]],
            ];
        }
        $res = museCurlRequest($account, rtrim($account['base_url'], '/') . '/v1/chat/completions', 'POST', [
            'model' => $account['mode']==='model_text' ? $account['name'] : (getenv('MUSE_TEXT_MODEL') ?: 'muse-text'), 'messages' => [['role'=>'user','content'=>$content]], 'stream'=>false
        ], 120);
        if ($res['code'] < 200 || $res['code'] >= 300) {
            throw new MuseApiException('文字模型返回 HTTP ' . $res['code'], museClassifyHttpError($res['code'], $res['body']));
        }
        $out = json_decode($res['body'], true)['choices'][0]['message']['content'] ?? null;
        if (!is_string($out) || trim($out)==='' || strlen($out)>64000) {
            throw new MuseApiException('文字模型未返回可用文本', 'transient');
        }
        return ['state'=>'done','media_url'=>$out,'local_media'=>''];
    }

    // muse_api mode (HTTP REST)
    $base = rtrim((string)$account['base_url'], '/');
    $body = ['prompt' => $job['prompt'], 'size' => $job['ratio']];
    if (str_starts_with($account['mode'], 'model_')) {
        $body['model'] = $account['name'];
        if ($job['kind'] === 'image') {
            $body['size'] = ['16:9'=>'1536x1024','9:16'=>'1024x1536','1:1'=>'1024x1024'][$job['ratio']];
        }
    }
    if ($sourceLocalPath && is_file($sourceLocalPath)) {
        $body['images'] = [sourceImageData($sourceLocalPath)];
    }

    if ($job['kind'] === 'image') {
        $res = museCurlRequest($account, $base . '/v1/images/generations', 'POST', $body + ['model' => 'muse-image', 'response_format' => 'url'], 180);
    } else {
        $res = museCurlRequest($account, $base . '/v1/videos', 'POST', $body + ['duration' => (int)($job['duration'] ?? 10)], 120);
    }

    if ($res['code'] < 200 || $res['code'] >= 300) {
        if (str_starts_with($account['mode'], 'model_')) {
            throw new MuseApiException('模型服务返回 HTTP '.$res['code'], museClassifyHttpError($res['code'], $res['body']));
        }
        throw new MuseApiException('上游返回 HTTP ' . $res['code'] . '：' . mb_substr($res['body'], 0, 200), museClassifyHttpError($res['code'], $res['body']));
    }
    $r = json_decode($res['body'], true);
    if (!is_array($r)) {
        throw new MuseApiException('上游返回非 JSON 数据', 'transient');
    }
    $state = (string)($r['status'] ?? '');
    if (in_array($state, ['failed', 'cancelled', 'canceled'], true)) {
        $errMsg = (string)($r['error']['message'] ?? $r['error'] ?? '上游任务失败');
        throw new MuseApiException($errMsg, 'fatal');
    }
    if ($job['kind'] === 'video' && !in_array($state, ['succeeded','completed'], true)) {
        $remote = (string)($r['id'] ?? '');
        if ($remote === '' || !in_array($state, ['queued', 'running', 'processing', 'in_progress', 'pending'], true)) {
            throw new MuseApiException('上游视频任务状态异常：' . $state, 'transient');
        }
        return ['state' => 'poll', 'remote' => $remote];
    }
    $url = $job['kind'] === 'image' ? (string)($r['data'][0]['url'] ?? '') : (string)($r['result']['url'] ?? $r['url'] ?? '');
    if ($url === '' && $job['kind'] === 'image' && !empty($r['data'][0]['b64_json']) && is_string($r['data'][0]['b64_json'])) {
        $bytes = base64_decode($r['data'][0]['b64_json'], true);
        if ($bytes === false || $bytes === '') {
            throw new MuseApiException('图片模型返回了无效的 Base64 数据', 'transient');
        }
        $mime = detectMimeFromBytes($bytes);
        $ext = extFromMime($mime, '');
        if (!in_array($ext, ['png', 'jpg', 'webp'], true)) {
            throw new MuseApiException('图片模型返回了不支持的图片类型：' . $mime, 'transient');
        }
        $local = 'job_' . $job['id'] . '.' . $ext;
        $tmp = mediaDir() . '/tmp_' . $job['id'] . '_' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $bytes) === false || !rename($tmp, localMediaFile($local))) {
            @unlink($tmp);
            throw new MuseApiException('保存本地图片失败', 'transient');
        }
        return ['state' => 'done', 'media_url' => '/v1/media/' . $local, 'local_media' => $local];
    }
    $allowPrivate = $url !== '' && !str_starts_with($url, '/') && urlOrigin($url) === urlOrigin($base);
    $validated = validateRemoteMediaUrl($url, $allowPrivate);
    $local = museDownloadMedia($account, $validated, (int)$job['id'], $job['kind']);
    return ['state' => 'done', 'media_url' => $validated, 'local_media' => $local];
}

function musePollVideo(array $account, string $remoteId): array {
    if (getenv('MUSE_MOCK') === '1') {
        return ['status' => 'succeeded', 'media_url' => '/v1/media/mock_' . $remoteId . '.mp4'];
    }
    $base = rtrim((string)$account['base_url'], '/');
    $res = museCurlRequest($account, $base . '/v1/videos/' . rawurlencode($remoteId), 'GET', null, 30);
    if ($res['code'] < 200 || $res['code'] >= 300) {
        throw new MuseApiException('轮询视频失败 HTTP ' . $res['code'], museClassifyHttpError($res['code'], $res['body']));
    }
    $r = json_decode($res['body'], true);
    if (!is_array($r)) {
        throw new MuseApiException('轮询返回非 JSON 数据', 'transient');
    }
    $state = (string)($r['status'] ?? '');
    if (in_array($state, ['failed', 'cancelled', 'canceled'], true)) {
        return ['status' => 'failed', 'error' => (string)($r['error']['message'] ?? $r['error'] ?? '视频生成失败')];
    }
    if ($state === 'succeeded' || $state === 'completed') {
        $url = (string)($r['result']['url'] ?? $r['url'] ?? '');
        $allowPrivate = $url !== '' && !str_starts_with($url, '/') && urlOrigin($url) === urlOrigin($base);
        return ['status' => 'succeeded', 'media_url' => validateRemoteMediaUrl($url, $allowPrivate)];
    }
    if (in_array($state, ['queued', 'running', 'processing', 'in_progress', 'pending'], true)) {
        return ['status' => 'processing'];
    }
    throw new MuseApiException('未知的视频任务状态：' . $state, 'transient');
}

function museDownloadMedia(array $account, string $remoteUrl, int $jobId, string $kind): string {
    $base = rtrim((string)$account['base_url'], '/');
    $baseOrigin = urlOrigin($base);
    $currentUrl = str_starts_with($remoteUrl, '/') ? $base . $remoteUrl : $remoteUrl;
    $tmp = mediaDir() . '/tmp_' . $jobId . '_' . bin2hex(random_bytes(4));
    $maxRedirects = 5;
    $code = 0;
    $err = '';
    $ctype = '';
    $ok = false;

    for ($hop = 0; $hop <= $maxRedirects; $hop++) {
        $sameOrigin = urlOrigin($currentUrl) === $baseOrigin;
        if (!$sameOrigin) {
            validateRemoteMediaUrl($currentUrl);
            assertPublicHost((string)(parse_url($currentUrl, PHP_URL_HOST) ?? ''));
        }

        $fp = fopen($tmp, 'wb');
        check($fp !== false, '无法写入本地媒体缓存目录');
        $location = '';
        $ch = curl_init($currentUrl);
        $headers = [
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        ];
        if ($sameOrigin) {
            if (($account['mode'] ?? '') === 'muse_cookie' && !empty($account['cookie'])) {
                $headers[] = 'Cookie: ' . $account['cookie'];
            } elseif (!empty($account['api_key'])) {
                $headers[] = 'Authorization: Bearer ' . $account['api_key'];
            }
        }
        $opts = [
            CURLOPT_FILE => $fp,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 240,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$location): int {
                if (stripos($line, 'location:') === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            },
        ];
        $proxy = museResolveProxy($account, $currentUrl);
        if ($proxy !== '') {
            $opts[CURLOPT_PROXY] = $proxy;
        }
        curl_setopt_array($ch, $opts);
        $ok = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $ctype = (string)(curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: '');
        curl_close($ch);
        fclose($fp);

        if ($ok && in_array($code, [301, 302, 303, 307, 308], true) && $location !== '' && $hop < $maxRedirects) {
            $currentUrl = museResolveRedirectUrl($currentUrl, $location);
            continue;
        }
        break;
    }

    if (!$ok || $code < 200 || $code >= 300 || !is_file($tmp) || filesize($tmp) === 0) {
        @unlink($tmp);
        throw new MuseApiException('下载媒体失败 HTTP ' . $code . ' ' . $err, museClassifyHttpError($code, $err));
    }
    $mime = detectMimeFromFile($tmp, $ctype);
    $fallback = $kind === 'video' ? 'mp4' : 'png';
    $ext = extFromMime($mime, $fallback);
    if (!in_array($ext, ['mp4', 'png', 'jpg', 'webp'], true)) {
        @unlink($tmp);
        throw new MuseApiException('媒体文件类型不受支持：' . $mime, 'transient');
    }
    $name = 'job_' . $jobId . '.' . $ext;
    $dest = localMediaFile($name);
    if (!rename($tmp, $dest)) {
        @unlink($tmp);
        throw new MuseApiException('保存本地媒体失败', 'transient');
    }
    return $name;
}
