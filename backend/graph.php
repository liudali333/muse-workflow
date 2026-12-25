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

// Normalize fullwidth ASCII / punctuation for fuzzy asset reference matching.
function normalizeAssetText(string $raw): string {
    static $map = [
        '＠'=>'@','＃'=>'#','－'=>'-','＿'=>'_','　'=>' ',
        '０'=>'0','１'=>'1','２'=>'2','３'=>'3','４'=>'4','５'=>'5','６'=>'6','７'=>'7','８'=>'8','９'=>'9',
        'Ａ'=>'A','Ｂ'=>'B','Ｃ'=>'C','Ｄ'=>'D','Ｅ'=>'E','Ｆ'=>'F','Ｇ'=>'G','Ｈ'=>'H','Ｉ'=>'I','Ｊ'=>'J','Ｋ'=>'K','Ｌ'=>'L','Ｍ'=>'M',
        'Ｎ'=>'N','Ｏ'=>'O','Ｐ'=>'P','Ｑ'=>'Q','Ｒ'=>'R','Ｓ'=>'S','Ｔ'=>'T','Ｕ'=>'U','Ｖ'=>'V','Ｗ'=>'W','Ｘ'=>'X','Ｙ'=>'Y','Ｚ'=>'Z',
        'ａ'=>'a','ｂ'=>'b','ｃ'=>'c','ｄ'=>'d','ｅ'=>'e','ｆ'=>'f','ｇ'=>'g','ｈ'=>'h','ｉ'=>'i','ｊ'=>'j','ｋ'=>'k','ｌ'=>'l','ｍ'=>'m',
        'ｎ'=>'n','ｏ'=>'o','ｐ'=>'p','ｑ'=>'q','ｒ'=>'r','ｓ'=>'s','ｔ'=>'t','ｕ'=>'u','ｖ'=>'v','ｗ'=>'w','ｘ'=>'x','ｙ'=>'y','ｚ'=>'z',
    ];
    return strtr($raw, $map);
}

function cnAssetNum(string $raw): int {
    $s = trim($raw);
    if ($s === '') return 0;
    if (preg_match('/^0*([1-9][0-9]*)$/', $s, $m)) {
        $v = (int)$m[1];
        return ($v >= 1 && $v <= 999999) ? $v : 0;
    }
    $map = ['零'=>0,'一'=>1,'二'=>2,'两'=>2,'三'=>3,'四'=>4,'五'=>5,'六'=>6,'七'=>7,'八'=>8,'九'=>9];
    $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $len = count($chars);
    if ($len === 1) {
        if ($chars[0] === '十') return 10;
        return $map[$chars[0]] ?? 0;
    }
    if ($len === 2 && $chars[0] === '十' && isset($map[$chars[1]])) return 10 + $map[$chars[1]];
    if ($len === 2 && $chars[1] === '十' && isset($map[$chars[0]])) return $map[$chars[0]] * 10;
    if ($len === 3 && $chars[1] === '十' && isset($map[$chars[0]]) && isset($map[$chars[2]])) {
        return $map[$chars[0]] * 10 + $map[$chars[2]];
    }
    return 0;
}

function assetWordFromToken(string $tok): array {
    $t = strtolower(trim($tok));
    if ($t === '尾帧') return ['图片', true];
    if (in_array($t, ['图片','图','参考图','素材图','首帧图','底图','原图','image','img','pic','photo'], true)) {
        return ['图片', false];
    }
    if (in_array($t, ['视频','video','vid'], true)) return ['视频', false];
    if (in_array($t, ['音频','配音','audio','bgm'], true)) return ['音频', false];
    return ['', false];
}

function extractAssetRefs(string $rawText): array {
    $norm = normalizeAssetText($rawText);
    if ($norm === '') return [];
    $work = $norm;
    $refs = [];
    $mask = static function (string &$buf, int $offset, int $len): void {
        $buf = substr($buf, 0, $offset) . str_repeat(' ', $len) . substr($buf, $offset + $len);
    };

    // 1. Explicit @ + media word + number (e.g. @图片1, @图片01, @图1, @尾帧1, @视频01, @音频1, @img01)
    if (preg_match_all('/@\s*(参考图|素材图|首帧图|底图|原图|图片|图|尾帧|视频|音频|配音|image|img|pic|photo|video|vid|audio|bgm)\s*(?:[#\-_]\s*)?(0*[1-9][0-9]*|[一二三四五六七八九十两]{1,3})(?![0-9a-zA-Z]|[:：\/]\d)/iu', $work, $ms, PREG_OFFSET_CAPTURE)) {
        foreach ($ms[0] as $idx => $full) {
            $num = cnAssetNum($ms[2][$idx][0]);
            if ($num < 1) continue;
            [$word, $preferTail] = assetWordFromToken($ms[1][$idx][0]);
            if ($word === '') continue;
            $refs[] = ['explicit' => true, 'word' => $word, 'preferTail' => $preferTail, 'num' => $num, 'name' => '', 'raw' => trim($full[0]), 'pos' => $full[1]];
            $mask($work, $full[1], strlen($full[0]));
        }
    }

    // 2. Explicit @ + #/keyword/number (e.g. @#01, @#1, @01, @1, @素材01, @资产#01)
    if (preg_match_all('/(?<![a-zA-Z0-9._+-])@\s*(?:#\s*|(?:素材|资产|节点)\s*#?\s*)?(0*[1-9][0-9]*)(?![0-9a-zA-Z.]|[:：\/]\d)/u', $work, $ms, PREG_OFFSET_CAPTURE)) {
        foreach ($ms[0] as $idx => $full) {
            $num = cnAssetNum($ms[1][$idx][0]);
            if ($num < 1) continue;
            $refs[] = ['explicit' => true, 'word' => '', 'preferTail' => false, 'num' => $num, 'name' => '', 'raw' => trim($full[0]), 'pos' => $full[1]];
            $mask($work, $full[1], strlen($full[0]));
        }
    }

    // 3a. Fuzzy 2+ char Chinese media word + number (e.g. 图片1, 图片01, 图片 1, 图片#01, 参考图1, 尾帧1, 视频01, 音频1)
    if (preg_match_all('/(参考图|素材图|首帧图|底图|原图|图片|尾帧|视频|音频|配音)\s*(?:[#\-_]\s*)?(0*[1-9][0-9]*|[一二三四五六七八九十两]{1,3})(?![0-9a-zA-Z%]|[:：\/.]\d)/u', $work, $ms, PREG_OFFSET_CAPTURE)) {
        foreach ($ms[0] as $idx => $full) {
            $num = cnAssetNum($ms[2][$idx][0]);
            if ($num < 1) continue;
            [$word, $preferTail] = assetWordFromToken($ms[1][$idx][0]);
            if ($word === '') continue;
            $refs[] = ['explicit' => false, 'word' => $word, 'preferTail' => $preferTail, 'num' => $num, 'name' => '', 'raw' => trim($full[0]), 'pos' => $full[1]];
            $mask($work, $full[1], strlen($full[0]));
        }
    }

    // 3b. Fuzzy single-char 图 + number (e.g. 图1, 图01, 图#01), avoiding 构图/地图/蓝图/意图/试图/企图/宏图/版图/贪图/妄图
    if (preg_match_all('/(?<![构地蓝意试企宏版贪妄])图\s*(?:[#\-_]\s*)?(0*[1-9][0-9]*|[一二三四五六七八九十两]{1,3})(?![0-9a-zA-Z%秒分]|[:：\/.]\d)/u', $work, $ms, PREG_OFFSET_CAPTURE)) {
        foreach ($ms[0] as $idx => $full) {
            $num = cnAssetNum($ms[1][$idx][0]);
            if ($num < 1) continue;
            $refs[] = ['explicit' => false, 'word' => '图片', 'preferTail' => false, 'num' => $num, 'name' => '', 'raw' => trim($full[0]), 'pos' => $full[1]];
            $mask($work, $full[1], strlen($full[0]));
        }
    }

    // 3c. Fuzzy English media word + number (e.g. img1, img01, image 01, video1, audio1)
    if (preg_match_all('/(?<![a-zA-Z0-9_])(image|img|pic|photo|video|vid|audio|bgm)\s*(?:[#\-_]\s*)?(0*[1-9][0-9]*)(?![0-9a-zA-Z%]|[:：\/.]\d)/iu', $work, $ms, PREG_OFFSET_CAPTURE)) {
        foreach ($ms[0] as $idx => $full) {
            $num = cnAssetNum($ms[2][$idx][0]);
            if ($num < 1) continue;
            [$word, $preferTail] = assetWordFromToken($ms[1][$idx][0]);
            if ($word === '') continue;
            $refs[] = ['explicit' => false, 'word' => $word, 'preferTail' => $preferTail, 'num' => $num, 'name' => '', 'raw' => trim($full[0]), 'pos' => $full[1]];
            $mask($work, $full[1], strlen($full[0]));
        }
    }

    // 4a. Fuzzy 素材/资产/节点 + number (e.g. 素材01, 资产#01, 节点#1)
    if (preg_match_all('/(?:素材|资产|节点)\s*(?:[#\-_]\s*)?(0*[1-9][0-9]*)(?![0-9a-zA-Z%]|[:：\/.]\d)/u', $work, $ms, PREG_OFFSET_CAPTURE)) {
        foreach ($ms[0] as $idx => $full) {
            $num = cnAssetNum($ms[1][$idx][0]);
            if ($num < 1) continue;
            $refs[] = ['explicit' => false, 'word' => '', 'preferTail' => false, 'num' => $num, 'name' => '', 'raw' => trim($full[0]), 'pos' => $full[1]];
            $mask($work, $full[1], strlen($full[0]));
        }
    }

    // 4b. Fuzzy #01 / #1 standalone hash reference (no space after #, excludes ## headings & hex colors)
    if (preg_match_all('/(?<![#a-zA-Z0-9])#(0*[1-9][0-9]*)(?![0-9a-zA-Z%#]|[:：\/.]\d)/u', $work, $ms, PREG_OFFSET_CAPTURE)) {
        foreach ($ms[0] as $idx => $full) {
            $num = cnAssetNum($ms[1][$idx][0]);
            if ($num < 1) continue;
            $refs[] = ['explicit' => false, 'word' => '', 'preferTail' => false, 'num' => $num, 'name' => '', 'raw' => trim($full[0]), 'pos' => $full[1]];
            $mask($work, $full[1], strlen($full[0]));
        }
    }

    // 5. Optional @title / @filename match (non-strict: only resolves when an asset title/filename matches)
    if (preg_match_all('/(?<![a-zA-Z0-9._+-])@([^\s@，。；：、！？,.!?;:()（）\[\]【】]{1,32})/u', $work, $ms, PREG_OFFSET_CAPTURE)) {
        foreach ($ms[0] as $idx => $full) {
            $name = trim($ms[1][$idx][0]);
            if ($name === '') continue;
            $refs[] = ['explicit' => false, 'word' => '', 'preferTail' => false, 'num' => 0, 'name' => $name, 'raw' => trim($full[0]), 'pos' => $full[1]];
            $mask($work, $full[1], strlen($full[0]));
        }
    }

    usort($refs, static fn(array $a, array $b): int => $a['pos'] <=> $b['pos']);
    return $refs;
}

function assetMetaMatchesHash(array $node, int $num): bool {
    $title = normalizeAssetText((string)($node['title'] ?? ''));
    $filename = normalizeAssetText((string)($node['filename'] ?? ''));
    $stem = preg_replace('/\.[a-z0-9]{1,8}$/i', '', $filename) ?? $filename;
    foreach ([$title, $stem] as $text) {
        if ($text === '') continue;
        if (preg_match_all('/(?<![#a-zA-Z0-9])#(0*[1-9][0-9]*)(?![0-9a-zA-Z])/u', $text, $ms)) {
            foreach ($ms[1] as $d) if (cnAssetNum($d) === $num) return true;
        }
    }
    if ($stem !== '' && preg_match('/^0*([1-9][0-9]*)(?:$|[\s_\-.\x{4e00}-\x{9fa5}])/u', $stem, $m)) {
        if (cnAssetNum($m[1]) === $num) return true;
    }
    return false;
}

function assetMetaMatchesNum(array $node, int $num): bool {
    if (assetMetaMatchesHash($node, $num)) return true;
    $title = normalizeAssetText((string)($node['title'] ?? ''));
    $filename = normalizeAssetText((string)($node['filename'] ?? ''));
    $stem = preg_replace('/\.[a-z0-9]{1,8}$/i', '', $filename) ?? $filename;
    foreach ([$title, $stem] as $text) {
        if ($text === '') continue;
        if (preg_match_all('/(?:图片|图|尾帧|视频|音频|素材|资产|img|image|video|audio)\s*[#\-_]?\s*(0*[1-9][0-9]*)(?![0-9])/iu', $text, $ms)) {
            foreach ($ms[1] as $d) if (cnAssetNum($d) === $num) return true;
        }
    }
    return false;
}

function resolveAssetCandidates(array $ref, array $candidates): array {
    if (!$candidates) return [];
    $kindRank = ['loadImage' => 0, 'tailFrame' => 1, 'loadVideo' => 2, 'loadAudio' => 3];
    $sortCands = static function (array $list) use ($kindRank): array {
        usort($list, static fn(array $a, array $b): int =>
            ($kindRank[$a['node']['kind']] ?? 9) <=> ($kindRank[$b['node']['kind']] ?? 9)
            ?: ($a['serial'] <=> $b['serial'])
        );
        return $list;
    };

    if ($ref['name'] !== '') {
        $q = strtolower(normalizeAssetText($ref['name']));
        $exact = [];
        $partial = [];
        foreach ($candidates as $c) {
            $title = strtolower(normalizeAssetText((string)($c['node']['title'] ?? '')));
            $file = strtolower(normalizeAssetText((string)($c['node']['filename'] ?? '')));
            $stem = preg_replace('/\.[a-z0-9]{1,8}$/i', '', $file) ?? $file;
            if (($title !== '' && $title === $q) || ($file !== '' && $file === $q) || ($stem !== '' && $stem === $q)) {
                $exact[] = $c;
            } elseif (strlen($q) >= 2 && (($title !== '' && str_contains($title, $q)) || ($stem !== '' && str_contains($stem, $q)))) {
                $partial[] = $c;
            }
        }
        if ($exact) return $sortCands($exact);
        return count($partial) === 1 ? $partial : [];
    }

    $num = (int)$ref['num'];
    if ($num < 1) return [];

    if ($ref['word'] !== '') {
        $pool = array_values(array_filter($candidates, static fn(array $c): bool => $c['word'] === $ref['word']));
        if (!$pool) return [];
        if (!empty($ref['preferTail'])) {
            $tails = array_values(array_filter($pool, static fn(array $c): bool => $c['node']['kind'] === 'tailFrame'));
            $m = array_values(array_filter($tails, static fn(array $c): bool => $c['tailOrdinal'] === $num || assetMetaMatchesNum($c['node'], $num) || $c['assetNo'] === $num));
            if ($m) return $sortCands($m);
        }
        $byNo = array_values(array_filter($pool, static fn(array $c): bool => $c['assetNo'] === $num));
        if ($byNo) return $sortCands($byNo);
        $byMeta = array_values(array_filter($pool, static fn(array $c): bool => assetMetaMatchesNum($c['node'], $num)));
        if ($byMeta) return $sortCands($byMeta);
        $byAssetId = array_values(array_filter($pool, static fn(array $c): bool => $c['assetId'] === $num));
        if ($byAssetId) return $sortCands($byAssetId);
        return [];
    }

    // Generic hash/number reference (#01, #1, @#01, 素材01, 资产#01) — match by assetNo (1/01, 2/02), NOT canvas node serial
    $byMeta = array_values(array_filter($candidates, static fn(array $c): bool => assetMetaMatchesHash($c['node'], $num)));
    if ($byMeta) return $sortCands($byMeta);
    $byNo = array_values(array_filter($candidates, static fn(array $c): bool => $c['assetNo'] === $num));
    if ($byNo) return $sortCands($byNo);
    $byAssetId = array_values(array_filter($candidates, static fn(array $c): bool => $c['assetId'] === $num));
    if ($byAssetId) return $sortCands($byAssetId);
    return [];
}

// Resolve media referenced (strictly or fuzzily) by an upstream text node.
// A rewritten or split prompt can retain references to earlier upstream asset nodes.
function promptAssets(array $map, array $text): array {
    $refs = extractAssetRefs((string)($text['text'] ?? ''));
    if (!$refs) return [];
    $labels = ['tailFrame'=>'图片','loadImage'=>'图片', 'loadVideo'=>'视频', 'loadAudio'=>'音频'];

    // Build 1-based canvas serial numbers and fallback assetNos consistent with frontend order.
    $serialOf = [];
    $fallbackNo = [];
    $tailOrdOf = [];
    $wordCounters = [];
    $tailCounter = 0;
    $idx = 0;
    foreach ($map as $nid => $node) {
        $idx++;
        $serialOf[$nid] = $idx;
        if (!isset($labels[$node['kind']])) continue;
        $w = $labels[$node['kind']];
        if ($node['kind'] === 'tailFrame') $tailOrdOf[$nid] = ++$tailCounter;
        if (is_int($node['assetNo'] ?? null) && $node['assetNo'] >= 1) {
            $fallbackNo[$nid] = $node['assetNo'];
        } else {
            $wordCounters[$w] = ($wordCounters[$w] ?? 0) + 1;
            $fallbackNo[$nid] = $wordCounters[$w];
        }
    }

    // Collect connected upstream asset nodes (traversing text and split relays).
    $queue = [$text];
    $seen = [];
    $upstream = [];
    while ($queue) {
        $node = array_pop($queue);
        if (isset($seen[$node['id']])) continue;
        $seen[$node['id']] = true;
        foreach ($node['inputs'] ?? [] as $id) {
            if (!isset($map[$id])) continue;
            $a = $map[$id];
            if (in_array($a['kind'], ['text', 'split'], true)) {
                $queue[] = $a;
                continue;
            }
            if (!isset($labels[$a['kind']])) continue;
            if (isset($upstream[$id])) continue;
            $upstream[$id] = [
                'node' => $a,
                'word' => $labels[$a['kind']],
                'assetNo' => $fallbackNo[$id] ?? 0,
                'serial' => $serialOf[$id] ?? 0,
                'tailOrdinal' => $tailOrdOf[$id] ?? 0,
                'assetId' => is_int($a['assetId'] ?? null) ? $a['assetId'] : 0,
            ];
        }
    }
    $candidates = array_values($upstream);
    $found = [];

    foreach ($refs as $ref) {
        $matches = resolveAssetCandidates($ref, $candidates);
        if (!$matches) {
            if ($ref['explicit']) {
                $label = $ref['word'] !== '' ? ('@' . $ref['word'] . $ref['num']) : $ref['raw'];
                check(false, '请先连接 ' . $label . ' 对应的素材节点');
            }
            continue;
        }
        if ($ref['word'] !== '' && count($matches) > 1 && $matches[0]['assetNo'] === $ref['num'] && $matches[1]['assetNo'] === $ref['num']) {
            check(false, '@' . $ref['word'] . $ref['num'] . ' 编号重复');
        }
        $picked = $matches[0];
        $a = $picked['node'];
        $tag = '@' . $picked['word'] . $picked['assetNo'];
        check(!isset($found[$tag]) || $found[$tag]['id'] === $a['id'], $tag . ' 编号重复');
        check(is_int($a['assetId'] ?? null) && $a['assetId'] > 0, '请先加载 ' . $tag);
        $found[$tag] = $a;
    }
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
                if (in_array($asset['kind'], ['loadImage', 'tailFrame'], true)) $images[$asset['id']]=$asset;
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
