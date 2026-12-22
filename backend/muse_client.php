<?php
declare(strict_types=1);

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

function museCurlRequest(array $account, string $url, string $method = 'GET', ?array $jsonBody = null, int $timeout = 60, array $extraHeaders = []): array {
    $ch = curl_init($url);
    $setCookies = [];
    $headers = [
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        'Accept: application/json, text/plain, */*',
    ];
    if (($account['mode'] ?? '') === 'muse_cookie') {
        $base = rtrim((string)($account['base_url'] ?: 'https://muse.ai'), '/');
        $headers[] = 'Origin: ' . $base;
        $headers[] = 'Referer: ' . $base . '/';
        if (!empty($account['cookie'])) {
            $headers[] = 'Cookie: ' . $account['cookie'];
        }
    } else {
        if (!empty($account['api_key'])) {
            $headers[] = 'Authorization: Bearer ' . $account['api_key'];
        }
    }
    if ($jsonBody !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    foreach ($extraHeaders as $h) {
        $headers[] = $h;
    }

    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$setCookies): int {
            if (stripos($line, 'set-cookie:') === 0) {
                $setCookies[] = trim(substr($line, 11));
            }
            return strlen($line);
        },
    ];
    if ($jsonBody !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($jsonBody, JSON_THROW_ON_ERROR);
    }
    if (!empty($account['proxy'])) {
        $opts[CURLOPT_PROXY] = $account['proxy'];
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $ctype = (string)(curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: '');
    curl_close($ch);

    if ($setCookies && !empty($account['id']) && ($account['mode'] ?? '') === 'muse_cookie') {
        $merged = poolMergeSetCookies((string)$account['cookie'], $setCookies);
        if ($merged !== (string)$account['cookie']) {
            poolUpdateCookie((int)$account['id'], $merged);
        }
    }

    if ($body === false) {
        throw new MuseApiException('网络请求失败：' . $err, 'transient');
    }
    return ['code' => $code, 'body' => $body, 'content_type' => $ctype, 'set_cookies' => $setCookies];
}

// Only expose fixed labels, never response bodies, raw headers or transport errors.
function museCheckFailure(?array $response): string {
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
    try {
        $base = rtrim((string)$account['base_url'], '/');
        if ($account['mode'] === 'muse_cookie') {
            $res = museCurlRequest($account, $base . '/api/session', 'GET', null, 15);
            if ($res['code'] === 401 || $res['code'] === 403) {
                throw new MuseApiException('认证或访问受限', 'auth');
            }
            if ($res['code'] < 200 || $res['code'] >= 300) {
                throw new MuseApiException('会话检测异常 HTTP ' . $res['code'], museClassifyHttpError($res['code'], $res['body']));
            }
            $data = json_decode($res['body'], true);
            $authed = is_array($data) && (!empty($data['user']) || !empty($data['authenticated']) || !empty($data['id']) || !empty($data['email']) || !empty($data['session']));
            if (!$authed) {
                throw new MuseApiException('无法确认登录状态', 'auth');
            }
            // Silent VM wake keep-alive (best-effort)
            try {
                museCurlRequest($account, $base . '/api/hatch/vm/wake', 'POST', [], 12);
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
        $message = museCheckFailure($res ?? null);
        $newStatus = $e->kind === 'rate_limit' ? 'cooldown' : 'invalid';
        query(
            'UPDATE muse_accounts SET status=?, last_error=?, last_check_at=' . nowSql() . ' WHERE id=?',
            $newStatus, $message, $id
        );
        return ['ok' => false, 'message' => $message, 'kind' => $e->kind];
    }
}

function museRunNodeDriver(array $account, array $payload): array {
    $node = getenv('MUSE_NODE') ?: (string)appConfig('muse_node', 'node');
    $driver = __DIR__ . '/muse-driver.mjs';
    check(is_file($driver), '缺少 muse-driver.mjs 驱动脚本');
    $spec = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $env = null;
    $cfgBrowser = (string)appConfig('muse_browser', '');
    if ($cfgBrowser !== '' && !getenv('MUSE_BROWSER')) {
        $env = array_merge($_ENV, getenv() ?: [], ['MUSE_BROWSER' => $cfgBrowser]);
    }
    $proc = proc_open([$node, $driver], $spec, $pipes, __DIR__, $env);
    if (!is_resource($proc)) {
        throw new MuseApiException('无法启动 Node 浏览器驱动，请确认已安装 Node.js 22+', 'transient');
    }
    fwrite($pipes[0], json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);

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
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    check(in_array($mime, ['image/png','image/jpeg','image/webp'], true), '参考图格式不支持');
    return 'data:'.$mime.';base64,'.base64_encode($bytes);
}

function museSubmitJob(array $account, array $job, ?string $sourceLocalPath = null): array {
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
        $out = json_decode($res['body'], true)['choices'][0]['message']['content'] ?? null;
        if ($res['code'] !== 200 || !is_string($out) || trim($out)==='' || strlen($out)>64000) {
            throw new MuseApiException('文字模型未返回可用文本，HTTP '.$res['code'], 'fatal');
        }
        return ['state'=>'done','media_url'=>$out,'local_media'=>''];
    }
    if (getenv('MUSE_MOCK') === '1') {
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
        $ext = $job['kind'] === 'video' ? 'mp4' : 'png';
        $outName = 'job_' . $job['id'] . '.' . $ext;
        $outPath = localMediaFile($outName);
        $res = museRunNodeDriver($account, [
            'action' => 'generate',
            'kind' => $job['kind'],
            'prompt' => $job['prompt'],
            'ratio' => $job['ratio'],
            'duration' => (int)($job['duration'] ?? 10),
            'base_url' => rtrim((string)($account['base_url'] ?: 'https://muse.ai'), '/'),
            'cookie' => (string)$account['cookie'],
            'proxy' => (string)($account['proxy'] ?? ''),
            'source_image_path' => $sourceLocalPath,
            'output_path' => $outPath,
            'timeout_ms' => $job['kind'] === 'video' ? 420000 : 180000,
        ]);
        if (!empty($res['saved_path']) && is_file($res['saved_path']) && filesize($res['saved_path']) > 0) {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($res['saved_path']) ?: '';
            $realExt = extFromMime($mime, $ext);
            $finalName = 'job_' . $job['id'] . '.' . $realExt;
            $finalPath = localMediaFile($finalName);
            if ($res['saved_path'] !== $finalPath) {
                @rename($res['saved_path'], $finalPath);
            }
            return [
                'state' => 'done',
                'media_url' => (string)($res['media_url'] ?? ('/v1/media/' . $finalName)),
                'local_media' => $finalName,
            ];
        }
        if (!empty($res['media_url'])) {
            $local = museDownloadMedia($account, (string)$res['media_url'], (int)$job['id'], $job['kind']);
            return ['state' => 'done', 'media_url' => (string)$res['media_url'], 'local_media' => $local];
        }
        throw new MuseApiException('Muse 未返回媒体地址', 'transient');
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
    $validated = validateRemoteMediaUrl($url);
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
        return ['status' => 'succeeded', 'media_url' => validateRemoteMediaUrl($url)];
    }
    if (in_array($state, ['queued', 'running', 'processing', 'in_progress', 'pending'], true)) {
        return ['status' => 'processing'];
    }
    throw new MuseApiException('未知的视频任务状态：' . $state, 'transient');
}

function museDownloadMedia(array $account, string $remoteUrl, int $jobId, string $kind): string {
    $url = str_starts_with($remoteUrl, '/')
        ? rtrim((string)$account['base_url'], '/') . $remoteUrl
        : $remoteUrl;

    $tmp = mediaDir() . '/tmp_' . $jobId . '_' . bin2hex(random_bytes(4));
    $fp = fopen($tmp, 'wb');
    check($fp !== false, '无法写入本地媒体缓存目录');

    $ch = curl_init($url);
    $headers = [
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    ];
    $sameOrigin = static fn(string $s) => [parse_url($s, PHP_URL_SCHEME), parse_url($s, PHP_URL_HOST), parse_url($s, PHP_URL_PORT)];
    if ($sameOrigin($url) !== $sameOrigin($account['base_url'])) {
        // Signed CDN URLs must not receive provider credentials.
    } elseif (($account['mode'] ?? '') === 'muse_cookie' && !empty($account['cookie'])) {
        $headers[] = 'Cookie: ' . $account['cookie'];
    } elseif (!empty($account['api_key'])) {
        $headers[] = 'Authorization: Bearer ' . $account['api_key'];
    }
    $opts = [
        CURLOPT_FILE => $fp,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 240,
    ];
    if (!empty($account['proxy'])) {
        $opts[CURLOPT_PROXY] = $account['proxy'];
    }
    curl_setopt_array($ch, $opts);
    $ok = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $ctype = (string)(curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: '');
    curl_close($ch);
    fclose($fp);

    if (!$ok || $code < 200 || $code >= 300 || !is_file($tmp) || filesize($tmp) === 0) {
        @unlink($tmp);
        throw new MuseApiException('下载媒体失败 HTTP ' . $code . ' ' . $err, museClassifyHttpError($code, $err));
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: $ctype;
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
