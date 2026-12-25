<?php
declare(strict_types=1);

function checkPort(array $a, array $b): void {
    $writer = static fn(array $v): bool => $v['kind']==='text' && (!empty($v['generator']) || !empty($v['modelId']));
    $type = match ($a['kind']) {
        'text' => $writer($a) ? 'written' : 'prompt',
        'plan' => 'prompt',
        'split' => 'written',
        'subject' => 'prompt',
        'loadImage','tailFrame' => 'image',
        'image' => 'frame',
        'loadVideo','video' => 'video',
        'loadAudio','audio' => 'audio',
        default => ''
    };
    $allowed = match ($b['kind']) {
        'text' => $writer($b) ? ['prompt'] : ['image','written','audio','video'],
        'split' => ['written','prompt'],
        'image' => ['prompt','image'],
        'video' => ['prompt','image','frame'],
        'tailFrame','timeline' => ['video'],
        'audio' => ['prompt'],
        'output' => ['image','frame','video','audio','written','prompt'],
        default => []
    };
    // Existing storyboard references are annotations, not generation inputs.
    if (($b['role'] ?? '')==='firstFrame' && in_array($a['role'] ?? '', ['scene','product','shotVideo'],true)) return;
    if (($b['role'] ?? '')==='shotVideo' && ($a['role'] ?? '')==='voiceover') return;
    check(in_array($type,$allowed,true), '端口类型不匹配，请连接同色端口');
}

function graph(array $nodes): array {
    check(count($nodes) <= 40 && array_is_list($nodes));
    $map = [];
    foreach ($nodes as $n) {
        check(
            is_array($n)
            && is_string($n['id'] ?? null) && preg_match('/^n[a-z0-9]{1,36}$/D', $n['id'])
            && !isset($map[$n['id']])
            && in_array($n['kind'] ?? null, ['text', 'plan', 'image', 'video', 'audio', 'subject', 'timeline', 'loadImage', 'loadAudio', 'loadVideo', 'output', 'tailFrame', 'split'], true)
            && is_string($n['text'] ?? null) && strlen($n['text']) <= 16000
            && is_string($n['from'] ?? null)
            && in_array($n['ratio'] ?? null, ['16:9', '9:16', '1:1'], true)
        );
        if (isset($n['modelId'])) check(is_int($n['modelId']) && $n['modelId'] >= 0);
        if (isset($n['duration'])) {
            check(is_int($n['duration']) && $n['duration'] >= 1 && $n['duration'] <= 30, '视频时长仅支持 1–30 秒');
        } else {
            $n['duration'] = 10;
        }
        foreach (['x', 'y'] as $k) {
            check(is_int($n[$k] ?? null) && $n[$k] >= -10000 && $n[$k] <= 10000);
        }
        $map[$n['id']] = $n;
    }
    foreach ($map as $n) {
        if (isset($n['inputs'])) {
            check(is_array($n['inputs']) && array_is_list($n['inputs']) && count($n['inputs']) <= 40);
            foreach ($n['inputs'] as $ref) {
                check(is_string($ref) && isset($map[$ref]) && $ref !== $n['id']);
            }
        }
        if (isset($n['channel'])) check(is_int($n['channel']) && $n['channel']>=0);
        if ($n['from'] === '') continue;
        check($n['from'] !== $n['id'], '不能循环连接');
        $src = $map[$n['from']]['kind'] ?? '';
        check($src !== '' && in_array($src,['text','image'],true));
        checkPort($map[$n['from']], $n);
    }
    // Reject cycles across inputs and legacy from links before resolving relays.
    $color = [];
    $walk = static function(string $nid) use (&$walk, &$color, $map): void {
        $color[$nid] = 1;
        $node = $map[$nid];
        $refs = $node['inputs'] ?? ($node['from'] !== '' ? [$node['from']] : []);
        foreach ($refs as $ref) {
            if (!isset($map[$ref])) continue;
            $st = $color[$ref] ?? 0;
            check($st !== 1, '不能循环连接');
            if ($st === 0) $walk($ref);
        }
        $color[$nid] = 2;
    };
    foreach (array_keys($map) as $nid) {
        if (($color[$nid] ?? 0) === 0) $walk($nid);
    }
    // Resolve output relays for execution only. The saved workflow retains its wiring.
    foreach ($map as $key=>$n) {
        if ($n['kind'] === 'output') {
            $channel=$n['channel'] ?? 0;
            check(is_int($channel) && $channel>=0 && $channel<max(1,count($n['inputs'] ?? [])), '无效的输出通道');
            foreach ($n['inputs'] ?? [] as $source) checkPort($map[$source],$n);
            continue;
        }
        if (!isset($n['inputs'])) continue;
        $refs=[];
        foreach ($n['inputs'] as $source) {
            $src=$map[$source];
            if ($src['kind']==='output') {
                $source=$src['inputs'][$src['channel'] ?? 0] ?? '';
                check(isset($map[$source]) && $key!==$source && $map[$source]['kind']!=='output', '请先选择有效的输出素材');
            }
            checkPort($map[$source],$n);
            $refs[]=$source;
        }
        $map[$key]['inputs']=array_values(array_unique($refs));
        if ($n['kind']==='tailFrame') {
            check(count($refs)<=1 && (!$refs || in_array($map[$refs[0]]['kind'],['video','loadVideo'],true)), '提取尾帧仅支持视频输入');
        }
        if ($n['kind']==='split') {
            check(count($refs)<=1 && (!$refs || $map[$refs[0]]['kind']==='text'), '分镜分配节点仅支持连接 1 个文本模型或总稿节点');
        }
        if (in_array($n['kind'],['image','video'],true)) {
            $prompt='';$frame='';
            foreach ($refs as $source) {
                $src=$map[$source];
                if ($src['kind']==='text' && !$prompt) $prompt=$source;
                if ($n['kind']==='video' && $src['kind']==='image' && !in_array($src['role'] ?? '', ['scene','product'], true)) $frame=$source;
            }
            $map[$key]['from']=$frame ?: $prompt;
        }
    }
    return $map;
}

// Resolve only media explicitly referenced by an upstream text node.
// A rewritten prompt can retain tags from earlier text nodes.
function promptAssets(array $map, array $text): array {
    preg_match_all('/@(图片|视频|音频)[1-9][0-9]*/u', $text['text'], $matches);
    $wanted = array_fill_keys($matches[0], true);
    if (!$wanted) return [];
    $labels = ['tailFrame'=>'图片','loadImage'=>'图片', 'loadVideo'=>'视频', 'loadAudio'=>'音频'];
    $queue = [$text];
    $seen = $found = [];
    while ($queue) {
        $node = array_pop($queue);
        if (isset($seen[$node['id']])) continue;
        $seen[$node['id']] = true;
        foreach ($node['inputs'] ?? [] as $id) {
            $a = $map[$id];
            if ($a['kind'] === 'text') {
                $queue[] = $a;
                continue;
            }
            if (!isset($labels[$a['kind']]) || !is_int($a['assetNo'] ?? null)) continue;
            $tag = '@'.$labels[$a['kind']].$a['assetNo'];
            if (!isset($wanted[$tag])) continue;
            check(!isset($found[$tag]) || $found[$tag]['id']===$id, $tag.' 编号重复');
            check(is_int($a['assetId'] ?? null) && $a['assetId']>0, '请先加载 '.$tag);
            $found[$tag]=$a;
        }
    }
    foreach ($wanted as $tag => $_) check(isset($found[$tag]), '请先连接 '.$tag.' 对应的素材节点');
    return $found;
}

function plan(array $map, string $id): array {
    $list = [];
    $visited = [];
    while ($id !== '') {
        check(!isset($visited[$id]), '不能循环连接');
        $visited[$id] = true;
        $n = $map[$id] ?? null;
        check($n !== null);
        check(empty($n['bypassed']), '节点「' . ($n['title'] ?? $n['id']) . '」已设为跳过（按 Ctrl+B 或打开分组开关后再运行）');
        if ($n['kind'] === 'text' && $list) break;
        unset($n['assetSource'], $n['mentionOnly']);
        $images=[];
        foreach ($n['inputs'] ?? [] as $key) {
            $input=$map[$key];
            if (in_array($input['kind'],['loadImage','tailFrame'],true)) $images[$key]=$input;
            if ($input['kind']!=='text') continue;
            foreach (promptAssets($map,$input) as $tag=>$asset) {
                if ($asset['kind']==='loadImage') $images[$asset['id']]=$asset;
                else $n['mentionOnly'][$tag]=$asset['assetId'];
            }
        }
        if ($images) {
            check(count($images)===1 && ($map[$n['from']]['kind'] ?? '') !== 'image', '当前模型只支持一张参考图片');
            $asset=reset($images);
            check(!empty($asset['assetId']) && is_int($asset['assetId']), '请先加载图片');
            $n['assetSource']=$asset['assetId'];
        }
        if ($n['kind'] === 'text') {
            $parts=[];
            foreach ($n['inputs'] ?? [] as $k) if (in_array($map[$k]['kind'], ['text', 'plan'], true)) $parts[]=$map[$k]['text'];
            $parts[]=$n['text'];
            $n['prompt']=trim(implode("\n",$parts));
            check((!empty($n['modelId']) || !empty($n['generator'])) && $n['prompt'] !== '' && strlen($n['prompt'])<=32000, '请选择文字模型并填写提示词');
            $n['cost'] = charge('text');
            $list[] = $n;
            break;
        }
        check(in_array($n['kind'], ['image','video'], true), '该节点不支持生成');
        $id = $n['from'];
        $prefix = ($map[$id]['kind'] ?? '') === 'text' ? $map[$id]['text'] : '';
        if (isset($n['inputs'])) {
            $parts = [];
            foreach ($n['inputs'] as $ref) {
                $a = $map[$ref];
                if (in_array($a['kind'], ['text','plan','subject'], true) || in_array($a['role'] ?? '', ['scene','product'], true)) {
                    $parts[] = $a['text'];
                }
            }
            $prefix = implode("\n", $parts);
        }
        $n['prompt'] = trim($prefix . "\n" . $n['text']);
        check(strlen($n['prompt']) <= 32000, '组合提示词过长');
        check($n['prompt'] !== '', '请填写生成提示词');
        $n['duration'] = (int)($n['duration'] ?? 10);
        $n['cost'] = charge($n['kind'], $n['duration']);
        array_unshift($list, $n);
    }
    check(count($list) > 0);
    return $list;
}
