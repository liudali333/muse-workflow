<?php
declare(strict_types=1);

// Dedicated providers share pool capacity accounting, never default routing.
function onlineModels(bool $admin): array {
    $fields = $admin ? ',base_url' : '';
    $rows = query("SELECT id,name,mode,status$fields FROM muse_accounts WHERE mode IN ('model_text','model_image','model_video') ORDER BY id DESC")->fetchAll();
    foreach ($rows as &$row) {
        $row['kind'] = substr($row['mode'], 6);
        $row['id'] = (int)$row['id'];
    }
    return $rows;
}

function saveOnlineModel(array $p): int {
    $kind = $p['kind'] ?? '';
    check(in_array($kind, ['text','image','video'], true));
    $name = trim((string)($p['name'] ?? ''));
    check((bool)preg_match('~^[A-Za-z0-9_./:@+-]{1,64}$~D', $name), '请输入服务商的模型 ID，最多 64 个字符');
    $url = preg_replace('~/v1$~', '', rtrim(trim((string)($p['base_url'] ?? '')), '/'));
    check(strlen($url) <= 255 && filter_var($url, FILTER_VALIDATE_URL) && str_starts_with($url, 'https://')
        && !preg_match('~[?#@]~', $url), '请使用 HTTPS 接口根地址');
    $key = trim((string)($p['api_key'] ?? ''));
    check(strlen($key) <= 255 && !preg_match('/[[:cntrl:]]/', $key), '密钥格式不正确');
    $id = (int)($p['id'] ?? 0);
    db()->beginTransaction();
    if ($id) {
        $old = query('SELECT * FROM muse_accounts WHERE id=?' . forUpdateSql(), $id)->fetch();
        check($old && $old['mode'] === 'model_'.$kind && $old['name'] === $name, '修改模型 ID 请新增模型');
        check($old['base_url'] === $url || $key !== '', '更改接口地址时需要重新输入密钥');
        check(!query("SELECT id FROM jobs WHERE account_id=? AND state IN ('queued','running','poll') LIMIT 1", $id)->fetchColumn(), '请等待模型任务完成');
        query("UPDATE muse_accounts SET base_url=?,api_key=?,status='active',fail_count=0,cooldown_until=NULL WHERE id=?", $url, $key ?: $old['api_key'], $id);
    } else {
        check($key !== '', '请填写 API Key');
        check(!query('SELECT id FROM muse_accounts WHERE name=?', $name)->fetchColumn(), '该模型或账号名已存在');
        query("INSERT INTO muse_accounts(name,mode,base_url,api_key,cookie) VALUES(?,?,?,?,'')", $name, 'model_'.$kind, $url, $key);
        $id = (int)db()->lastInsertId();
    }
    db()->commit();
    return $id;
}

function checkRoutes(array $steps): void {
    foreach ($steps as $step) {
        $id = (int)($step['modelId'] ?? 0);
        if ($id) {
            check((bool)query("SELECT id FROM muse_accounts WHERE id=? AND mode=? AND status='active'" . forUpdateSql(), $id, 'model_'.$step['kind'])->fetchColumn(), '所选模型不可用，请重新选择');
        } else {
            if ($step['kind'] === 'text') {
                check((bool)query("SELECT id FROM muse_accounts WHERE mode='muse_api' AND status='active' LIMIT 1")->fetchColumn(), 'Muse 本地文字需要支持聊天接口的 HTTP API 账号，或选择第三方模型');
                continue;
            }
            check(query("SELECT id FROM muse_accounts WHERE mode IN ('muse_cookie','muse_api') AND status IN ('active','cooldown') LIMIT 1")->fetchColumn(), '默认号池不可用，请选择在线模型');
        }
    }
}
