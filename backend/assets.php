<?php
declare(strict_types=1);

function uploadAsset(int $uid, string $kind, array $file): array {
    check($uid > 0 && query('SELECT id FROM users WHERE id=?', $uid)->fetchColumn(), '请先登录');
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
    $mime=null;
    if(class_exists('finfo')){
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    }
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
    beginWriteTransaction();
    query('SELECT id FROM users WHERE id=?'.forUpdateSql(), $uid)->fetchColumn();
    $limit = (int)(getenv('MUSE_DAILY_UPLOAD_LIMIT') ?: 500);
    check(query("SELECT COUNT(*) FROM jobs WHERE owner=? AND board=0 AND node='asset' AND created_at>=" . agoSql(86400), $uid)->fetchColumn() < $limit, '已达到当日上传上限');
    query("INSERT INTO jobs(owner,board,node,token,kind,prompt,ratio,duration,cost,state,local_media) VALUES(?,0,'asset',?,?,'','1:1',5,0,'done',?)", $uid,$token,$kind,$name);
    $id=(int)db()->lastInsertId();
    check(@move_uploaded_file($tmp,$path),'素材保存失败，请检查媒体目录权限和磁盘空间');
    try {
        db()->commit();
    } catch (Throwable $e) {
        @unlink($path);
        throw $e;
    }
    return ['id'=>$id,'ext'=>$ext];
}

function imageAsset(int $uid, array $step): ?int {
    foreach ($step['mentionOnly'] ?? [] as $tag=>$assetId) {
        $kind=str_starts_with($tag,'@音频')?'audio':'video';
        check((bool)query("SELECT id FROM jobs WHERE id=? AND owner=? AND board=0 AND node='asset' AND kind=? AND state='done'", $assetId,$uid,$kind)->fetchColumn(), '请重新加载 '.$tag);
    }
    if (empty($step['assetSource'])) return null;
    $id=(int)$step['assetSource'];
    check((bool)query("SELECT id FROM jobs WHERE id=? AND owner=? AND board=0 AND node='asset' AND kind='image' AND state='done'", $id,$uid)->fetchColumn(), '请重新加载图片素材');
    return $id;
}
