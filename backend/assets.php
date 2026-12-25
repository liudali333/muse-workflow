<?php
declare(strict_types=1);

function ensureAssetNameColumn(): void {
    static $ready = false;
    if ($ready) return;
    if (isSqlite()) {
        $cols = array_column(query('PRAGMA table_info(jobs)')->fetchAll(), 'name');
        if (!in_array('asset_name', $cols, true)) {
            db()->exec("ALTER TABLE jobs ADD COLUMN asset_name TEXT NOT NULL DEFAULT ''");
        }
        $ready = true;
        return;
    }
    try {
        query('SELECT asset_name FROM jobs LIMIT 1')->fetchColumn();
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S22') throw $e;
        db()->exec("ALTER TABLE jobs ADD COLUMN asset_name VARCHAR(120) NOT NULL DEFAULT ''");
    }
    $ready = true;
}

function cleanAssetName(string $raw): string {
    $s = trim(preg_replace('/[\r\n\t]+/u', ' ', $raw) ?? $raw);
    if (strlen($s) > 120) {
        $s = function_exists('mb_strcut') ? trim(mb_strcut($s, 0, 120, 'UTF-8')) : trim(substr($s, 0, 120));
    }
    return $s;
}

function uploadAsset(int $uid, string $kind, array $file, bool $skipDup = false): array {
    check($uid > 0 && query('SELECT id FROM users WHERE id=?', $uid)->fetchColumn(), '请先登录');
    ensureAssetNameColumn();
    $types = [
        'image'=>['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'],
        'audio'=>['audio/mpeg'=>'mp3','audio/wav'=>'wav','audio/x-wav'=>'wav','audio/mp4'=>'m4a','audio/x-m4a'=>'m4a','audio/ogg'=>'ogg'],
        'video'=>['video/mp4'=>'mp4','video/webm'=>'webm']
    ];
    check(isset($types[$kind]), '不支持的素材类型');
    $error=$file['error'] ?? -1;
    check($error===UPLOAD_ERR_OK,match($error){
        UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE=>'文件超过服务器上传限制，请检查 PHP 的 upload_max_filesize 和 post_max_size',
        UPLOAD_ERR_PARTIAL=>'文件没有上传完整，请重新选择文件',
        UPLOAD_ERR_NO_TMP_DIR,UPLOAD_ERR_CANT_WRITE=>'PHP 无法写入上传临时目录，请检查目录权限和磁盘空间',
        UPLOAD_ERR_EXTENSION=>'上传被 PHP 扩展拦截',
        default=>'未收到文件，请检查 PHP 的 post_max_size 和 file_uploads 设置'
    });
    $tmp=$file['tmp_name']??'';
    check(is_string($tmp)&&is_uploaded_file($tmp),'上传临时文件无效，请重新上传');
    $size = @filesize($tmp);
    check($size!==false && $size>0,'文件为空或无法读取');
    $max=$kind==='image'?16:100;
    check($size <= $max*1024*1024, "文件不能超过 {$max} MB");
    $mime = detectMimeFromFile($tmp, '') ?: null;
    if($kind==='image'){
        check(function_exists('getimagesize'),'PHP 未启用 getimagesize，无法校验图片');
        $info=@getimagesize($tmp);
        check($info && $info[0]>0 && $info[1]>0,'无法读取图片，请上传完整的 JPG、PNG 或 WebP 文件');
        $detected=$info['mime']??'';
        check(isset($types['image'][$detected]),'图片仅支持 JPG、PNG 和 WebP');
        check(!$mime || $mime==='application/octet-stream' || $mime===$detected,'图片内容与检测到的文件类型不一致');
        $mime=$detected;
    }else{
        check($mime!==null,'上传音视频需要在宝塔当前站点的 PHP 中安装 fileinfo 扩展');
    }
    $ext = $types[$kind][$mime] ?? null;
    check($ext !== null, '不支持的素材格式');
    $token = bin2hex(random_bytes(16));
    $name = 'asset_'.$token.'.'.$ext;
    $path = localMediaFile($name);
    check(is_writable(dirname($path)),'素材目录不可写，请检查 backend/storage/media 的 PHP 写入权限');
    $origName = cleanAssetName((string)pathinfo((string)($file['name'] ?? ''), PATHINFO_FILENAME));
    if ($skipDup && $origName !== '') {
        $dup = query(
            "SELECT id, asset_name FROM jobs WHERE owner=? AND state='done' AND kind=? AND LOWER(asset_name)=LOWER(?) LIMIT 1",
            $uid, $kind, $origName
        )->fetch();
        if ($dup) {
            return ['id' => (int)$dup['id'], 'ext' => $ext, 'asset_name' => (string)$dup['asset_name'], 'skipped' => true, 'reason' => 'duplicate'];
        }
    }
    beginWriteTransaction();
    query('SELECT id FROM users WHERE id=?'.forUpdateSql(), $uid)->fetchColumn();
    $limit = (int)(getenv('MUSE_DAILY_UPLOAD_LIMIT') ?: 500);
    check(query("SELECT COUNT(*) FROM jobs WHERE owner=? AND board=0 AND node='asset' AND created_at>=" . agoSql(86400), $uid)->fetchColumn() < $limit, '已达到当日上传上限');
    query("INSERT INTO jobs(owner,board,node,token,kind,prompt,ratio,duration,cost,state,local_media,asset_name) VALUES(?,0,'asset',?,?,'','1:1',5,0,'done',?,?)", $uid,$token,$kind,$name,$origName);
    $id=(int)db()->lastInsertId();
    check(@move_uploaded_file($tmp,$path),'素材保存失败，请检查媒体目录权限和磁盘空间');
    try {
        db()->commit();
    } catch (Throwable $e) {
        @unlink($path);
        throw $e;
    }
    return ['id'=>$id,'ext'=>$ext,'asset_name'=>$origName];
}

function imageAsset(int $uid, array $step): ?int {
    foreach ($step['mentionOnly'] ?? [] as $tag=>$assetId) {
        $kind=str_starts_with($tag,'@音频')?'audio':(str_starts_with($tag,'@视频')?'video':'image');
        check((bool)query("SELECT id FROM jobs WHERE id=? AND owner=? AND kind=? AND state='done'", $assetId,$uid,$kind)->fetchColumn(), '请重新加载 '.$tag);
    }
    if (empty($step['assetSource'])) return null;
    $id=(int)$step['assetSource'];
    check((bool)query("SELECT id FROM jobs WHERE id=? AND owner=? AND kind='image' AND state='done'", $id,$uid)->fetchColumn(), '请重新加载图片素材');
    return $id;
}

function renameUserAsset(int $uid, int $assetId, string $name): array {
    check($uid > 0, '请先登录');
    check($assetId > 0, '资产 ID 无效');
    $clean = cleanAssetName($name);
    check($clean !== '' && strlen($clean) <= 120, '请填写资产名称，最多 120 字节');
    ensureAssetNameColumn();
    $row = query("SELECT id FROM jobs WHERE id=? AND owner=? AND state='done' AND kind IN ('image','video','audio')", $assetId, $uid)->fetch();
    check((bool)$row, '资产不存在或无权修改');
    query('UPDATE jobs SET asset_name=? WHERE id=? AND owner=?', $clean, $assetId, $uid);
    return ['id' => $assetId, 'asset_name' => $clean];
}

function listUserAssets(int $uid): array {
    check($uid > 0, '请先登录');
    ensureAssetNameColumn();
    $rows = query(
        "SELECT j.id, j.board, j.node, j.kind, j.prompt, j.asset_name, j.ratio, j.duration, j.local_media, j.created_at, b.title AS board_title
         FROM jobs j
         LEFT JOIN boards b ON b.id = j.board
         WHERE j.owner = ? AND j.state = 'done' AND j.kind IN ('image', 'video', 'audio')
         ORDER BY j.id DESC LIMIT 120",
        $uid
    )->fetchAll();
    foreach ($rows as &$r) {
        $isUpload = ((int)$r['board'] === 0 && (string)$r['node'] === 'asset');
        $isMerged = ((string)$r['node'] === 'merged');
        $r['source'] = $isUpload ? 'upload' : ($isMerged ? 'merged' : 'generated');
    }
    unset($r);
    return $rows;
}

function deleteUserAsset(int $uid, int $assetId): bool {
    check($uid > 0 && $assetId > 0, '参数无效');
    beginWriteTransaction();
    $row = query(
        "SELECT id, local_media FROM jobs WHERE id=? AND owner=? AND state='done' AND kind IN ('image','video','audio')" . forUpdateSql(),
        $assetId, $uid
    )->fetch();
    check((bool)$row, '素材不存在或无权删除');
    $inUse = query("SELECT id FROM jobs WHERE source_id=? AND state IN ('queued','running','poll') LIMIT 1", $assetId)->fetchColumn();
    check(!$inUse, '该素材正被进行中的任务引用，请等待完成后再删除');
    check(query('DELETE FROM jobs WHERE id=? AND owner=?', $assetId, $uid)->rowCount() === 1, '删除失败');
    $localName = trim((string)($row['local_media'] ?? ''));
    $stillUsed = false;
    if ($localName !== '') {
        $stillUsed = (bool)query('SELECT id FROM jobs WHERE local_media=? LIMIT 1', $localName)->fetchColumn();
    }
    db()->commit();
    if ($localName !== '' && !$stillUsed) {
        try {
            $file = localMediaFile($localName);
            if (is_file($file)) @unlink($file);
        } catch (Throwable) {
            // ignore invalid filename or filesystem unlink failure
        }
    }
    return true;
}

function deleteUserAssetsBatch(int $uid, array $assetIds): array {
    check($uid > 0, '请先登录');
    $ids = [];
    foreach ($assetIds as $raw) {
        $n = (int)$raw;
        if ($n > 0 && !in_array($n, $ids, true)) $ids[] = $n;
        if (count($ids) >= 120) break;
    }
    check(count($ids) > 0, '请先选择要删除的资产');
    $deleted = [];
    $skipped = [];
    foreach ($ids as $aid) {
        try {
            if (deleteUserAsset($uid, $aid)) $deleted[] = $aid;
        } catch (DomainException $e) {
            $skipped[] = ['id' => $aid, 'reason' => $e->getMessage()];
        }
    }
    return ['deleted' => $deleted, 'skipped' => $skipped, 'count' => count($deleted)];
}

function findFfmpegBin(): ?string {
    $candidates = [];
    $cfg = trim((string)(getenv('MUSE_FFMPEG_BIN') ?: appConfig('ffmpeg_bin', '')));
    if ($cfg !== '') $candidates[] = $cfg;
    if (PHP_OS_FAMILY === 'Windows') {
        $candidates[] = 'ffmpeg.exe';
    } else {
        $candidates[] = '/usr/bin/ffmpeg';
        $candidates[] = '/usr/local/bin/ffmpeg';
        $candidates[] = '/www/server/ffmpeg/bin/ffmpeg';
        $candidates[] = '/opt/homebrew/bin/ffmpeg';
        $candidates[] = 'ffmpeg';
    }
    foreach (array_unique($candidates) as $bin) {
        if ($bin === 'ffmpeg' || $bin === 'ffmpeg.exe') {
            $probe = runProcessCommand([$bin, '-version'], 6);
            if ($probe['ok']) return $bin;
            continue;
        }
        if (is_file($bin) && is_executable($bin)) return $bin;
    }
    return null;
}

function runProcessCommand(array $cmd, int $timeoutSec = 180): array {
    if (function_exists('proc_open')) {
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = @proc_open($cmd, $spec, $pipes, __DIR__);
        if (!is_resource($proc)) return ['ok' => false, 'code' => -1, 'stderr' => 'proc_open 失败'];
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeoutSec;
        while (true) {
            $status = proc_get_status($proc);
            $stdout .= (string)stream_get_contents($pipes[1]);
            $stderr .= (string)stream_get_contents($pipes[2]);
            if (!$status['running']) break;
            if (microtime(true) > $deadline) {
                @proc_terminate($proc, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                @proc_close($proc);
                return ['ok' => false, 'code' => -2, 'stderr' => '合并超时'];
            }
            usleep(50000);
        }
        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = $status['exitcode'] ?? @proc_close($proc);
        if (!is_int($code) || $code < 0) $code = @proc_close($proc);
        return ['ok' => $code === 0, 'code' => (int)$code, 'stdout' => $stdout, 'stderr' => $stderr];
    }
    if (function_exists('exec')) {
        $escaped = implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1';
        $lines = [];
        $code = 0;
        @exec($escaped, $lines, $code);
        return ['ok' => $code === 0, 'code' => (int)$code, 'stdout' => '', 'stderr' => implode("\n", $lines)];
    }
    return ['ok' => false, 'code' => -3, 'stderr' => 'PHP 未启用 proc_open/exec'];
}

function mediaHasAudioStream(string $ffmpeg, string $filePath): bool {
    $res = runProcessCommand([$ffmpeg, '-hide_banner', '-i', $filePath], 12);
    return preg_match('/Stream #\d+:\d+[^:]*:\s*Audio:/i', (string)($res['stderr'] ?? '')) === 1;
}

function ensureLocalJobVideo(array $job): string {
    if (!empty($job['local_media'])) {
        $local = localMediaFile((string)$job['local_media']);
        if (is_file($local) && filesize($local) > 0) return $local;
    }
    check(!empty($job['media']), '分镜任务 #' . $job['id'] . ' 媒体文件不可用');
    $acc = !empty($job['account_id']) ? poolGet((int)$job['account_id']) : null;
    if (!$acc) {
        $acc = ['mode' => 'muse_api', 'base_url' => getenv('MUSE_URL') ?: 'http://127.0.0.1:18610', 'api_key' => getenv('MUSE_KEY') ?: '', 'cookie' => '', 'proxy' => ''];
    }
    $localName = museDownloadMedia($acc, (string)$job['media'], (int)$job['id'], 'video');
    query('UPDATE jobs SET local_media=? WHERE id=?', $localName, (int)$job['id']);
    return localMediaFile($localName);
}

function mergeWorkflowVideos(int $uid, int $boardId, array $jobIds, string $title = ''): array {
    check($uid > 0 && $boardId > 0, '请先保存工作流');
    $board = query('SELECT id, title FROM boards WHERE id=? AND owner=?', $boardId, $uid)->fetch();
    check((bool)$board, '工作流不存在或无权限');
    $cleanIds = [];
    foreach ($jobIds as $jid) {
        $n = (int)$jid;
        if ($n > 0 && !in_array($n, $cleanIds, true)) $cleanIds[] = $n;
    }
    check(count($cleanIds) >= 1 && count($cleanIds) <= 30, '请选择 1–30 个已完成的分镜视频');

    $paths = [];
    $rawDuration = 0;
    $ratio = '16:9';
    foreach ($cleanIds as $jid) {
        $job = query("SELECT id, kind, ratio, duration, media, local_media, account_id FROM jobs WHERE id=? AND owner=? AND board=? AND kind='video' AND state='done'", $jid, $uid, $boardId)->fetch();
        check((bool)$job, '分镜视频 #' . $jid . ' 未完成或不存在');
        $paths[] = ensureLocalJobVideo($job);
        $rawDuration += max(1, (int)($job['duration'] ?? 10));
        if (!empty($job['ratio'])) $ratio = (string)$job['ratio'];
    }

    $boardTitle = trim($title) !== '' ? trim($title) : (string)$board['title'];
    $segCount = count($paths);
    $summary = $boardTitle . ' · ' . ($segCount > 1 ? "共 {$segCount} 段分镜自动合并（{$rawDuration}秒）" : "完整成片（{$rawDuration}秒）");
    $token = bin2hex(random_bytes(16));
    $outName = 'merged_' . $token . '.mp4';
    $outPath = localMediaFile($outName);

    if ($segCount === 1) {
        check(@copy($paths[0], $outPath) && is_file($outPath) && filesize($outPath) > 0, '生成成片副本失败，请检查媒体目录写入权限');
    } else {
        $ffmpeg = findFfmpegBin();
        if ($ffmpeg === null) {
            return [
                'needs_client_merge' => true,
                'job_ids' => $cleanIds,
                'duration' => $rawDuration,
                'ratio' => $ratio,
                'title' => $boardTitle,
                'reason' => '服务器未安装 ffmpeg 或禁用了命令执行，切换浏览器端自动合成',
            ];
        }
        $listFile = dirname($outPath) . '/concat_' . $token . '.txt';
        $listLines = [];
        foreach ($paths as $p) {
            $listLines[] = "file '" . str_replace("'", "'\\''", str_replace('\\', '/', $p)) . "'";
        }
        check(@file_put_contents($listFile, implode("\n", $listLines) . "\n") !== false, '无法写入合并临时清单');
        try {
            $res = runProcessCommand([$ffmpeg, '-y', '-f', 'concat', '-safe', '0', '-i', $listFile, '-c', 'copy', '-movflags', '+faststart', $outPath], 120);
            if (!$res['ok'] || !is_file($outPath) || filesize($outPath) < 1024) {
                @unlink($outPath);
                // Fallback: normalized re-encode concat (handles mixed resolutions/fps/audio)
                [$tw, $th] = match ($ratio) {
                    '9:16' => [720, 1280],
                    '1:1' => [720, 720],
                    default => [1280, 720],
                };
                $audioFlags = array_map(static fn(string $p): bool => mediaHasAudioStream($ffmpeg, $p), $paths);
                $anyAudio = in_array(true, $audioFlags, true);
                $cmd = [$ffmpeg, '-y'];
                foreach ($paths as $p) {
                    $cmd[] = '-i';
                    $cmd[] = $p;
                }
                $filters = [];
                $concatInputs = '';
                foreach ($paths as $idx => $_) {
                    $filters[] = "[{$idx}:v]scale={$tw}:{$th}:force_original_aspect_ratio=decrease,pad={$tw}:{$th}:(ow-iw)/2:(oh-ih)/2,setsar=1,fps=24,format=yuv420p[v{$idx}]";
                    if ($anyAudio) {
                        if ($audioFlags[$idx]) {
                            $filters[] = "[{$idx}:a]aformat=sample_rates=44100:channel_layouts=stereo[a{$idx}]";
                        } else {
                            $filters[] = "anullsrc=r=44100:cl=stereo:d=1[a{$idx}]";
                        }
                        $concatInputs .= "[v{$idx}][a{$idx}]";
                    } else {
                        $concatInputs .= "[v{$idx}]";
                    }
                }
                if ($anyAudio) {
                    $filters[] = "{$concatInputs}concat=n={$segCount}:v=1:a=1[vout][aout]";
                    array_push($cmd, '-filter_complex', implode(';', $filters), '-map', '[vout]', '-map', '[aout]', '-c:v', 'libx264', '-preset', 'fast', '-crf', '20', '-c:a', 'aac', '-b:a', '128k', '-movflags', '+faststart', $outPath);
                } else {
                    $filters[] = "{$concatInputs}concat=n={$segCount}:v=1:a=0[vout]";
                    array_push($cmd, '-filter_complex', implode(';', $filters), '-map', '[vout]', '-c:v', 'libx264', '-preset', 'fast', '-crf', '20', '-movflags', '+faststart', $outPath);
                }
                $res = runProcessCommand($cmd, 240);
                if (!$res['ok'] || !is_file($outPath) || filesize($outPath) < 1024) {
                    @unlink($outPath);
                    return [
                        'needs_client_merge' => true,
                        'job_ids' => $cleanIds,
                        'duration' => $rawDuration,
                        'ratio' => $ratio,
                        'title' => $boardTitle,
                        'reason' => '服务端合并失败，切换浏览器端自动合成',
                    ];
                }
            }
        } finally {
            @unlink($listFile);
        }
    }

    $storedDuration = min(255, max(1, $rawDuration));
    query(
        "INSERT INTO jobs(owner, board, node, token, kind, prompt, ratio, duration, cost, state, local_media) VALUES(?, ?, 'merged', ?, 'video', ?, ?, ?, 0, 'done', ?)",
        $uid, $boardId, $token, $summary, $ratio, $storedDuration, $outName
    );
    $newId = (int)db()->lastInsertId();
    return [
        'ok' => true,
        'id' => $newId,
        'local_media' => $outName,
        'duration' => $rawDuration,
        'segments' => $segCount,
        'prompt' => $summary,
    ];
}

function uploadMergedVideo(int $uid, int $boardId, int $duration, string $title, array $file): array {
    check($uid > 0 && $boardId > 0, '参数无效');
    $board = query('SELECT id, title FROM boards WHERE id=? AND owner=?', $boardId, $uid)->fetch();
    check((bool)$board, '工作流不存在或无权限');
    $error = $file['error'] ?? -1;
    check($error === UPLOAD_ERR_OK, '合并成片上传失败，请检查服务器上传大小限制');
    $tmp = $file['tmp_name'] ?? '';
    check(is_string($tmp) && is_uploaded_file($tmp), '上传临时文件无效');
    $size = @filesize($tmp);
    check($size !== false && $size > 0 && $size <= 200 * 1024 * 1024, '成片大小需在 1B–200MB 之间');
    $mime = detectMimeFromFile($tmp, '');
    $extMap = ['video/mp4' => 'mp4', 'video/webm' => 'webm'];
    $ext = $extMap[$mime] ?? null;
    if ($ext === null) {
        $origExt = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
        if (in_array($origExt, ['mp4', 'webm'], true)) $ext = $origExt;
    }
    check($ext !== null, '成片仅支持 MP4 或 WebM 格式');
    $token = bin2hex(random_bytes(16));
    $name = 'merged_' . $token . '.' . $ext;
    $path = localMediaFile($name);
    check(is_writable(dirname($path)), '媒体目录不可写');
    $boardTitle = trim($title) !== '' ? trim($title) : (string)$board['title'];
    $storedDur = min(255, max(1, $duration));
    $summary = $boardTitle . " · 分镜自动合并完整成片（{$duration}秒）";
    beginWriteTransaction();
    query(
        "INSERT INTO jobs(owner, board, node, token, kind, prompt, ratio, duration, cost, state, local_media) VALUES(?, ?, 'merged', ?, 'video', ?, '16:9', ?, 0, 'done', ?)",
        $uid, $boardId, $token, $summary, $storedDur, $name
    );
    $newId = (int)db()->lastInsertId();
    check(@move_uploaded_file($tmp, $path), '成片保存失败');
    try {
        db()->commit();
    } catch (Throwable $e) {
        @unlink($path);
        throw $e;
    }
    return ['ok' => true, 'id' => $newId, 'ext' => $ext, 'prompt' => $summary];
}
