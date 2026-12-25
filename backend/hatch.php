<?php
declare(strict_types=1);

/**
 * Pure-PHP implementation of the Muse "hatch" gateway protocol:
 * Noise_XX_25519_AESGCM_SHA256 over WebSocket carrying protobuf-framed RPC.
 *
 * Adapted from the MIT-licensed muse2api project:
 * Copyright (c) 2026 MUSE2API Authors (https://github.com/czg86389-hub/muse2api)
 */

const HATCH_DEFAULT_LB_HOST = 'hatch.metaaivm.com';
const HATCH_DEFAULT_WS_PATH = '/v1/noise';
const HATCH_DEFAULT_APP_ID = 'hatch-web';
const HATCH_MAX_CHUNK_PAYLOAD = 49152; // 48 KiB (strictly under Noise 65,535-byte transport limit)
const HATCH_BODY_CHUNK_SIZE = 16384; // 16 KiB ServiceFrame body chunks for payloads > 48 KiB
const HATCH_MAX_CHUNKS = 512;
const HATCH_MAX_ASSEMBLY = 25165824; // 24 MiB
const HATCH_SERVICE_DAEMON = 0;
const HATCH_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/156.0.0.0 Safari/537.36';

// ===========================================================================
// 1. X25519 (RFC 7748) — uses ext-sodium when available, pure-PHP fallback
// ===========================================================================

function hatchX25519Pure(string $scalar, string $uCoord): string {
    $k = array_values(unpack('C32', $scalar));
    $k[0] &= 248;
    $k[31] &= 127;
    $k[31] |= 64;

    $unpackFe = static function (string $s): array {
        $b = array_values(unpack('C32', $s));
        $b[31] &= 127;
        $o = array_fill(0, 16, 0);
        for ($i = 0; $i < 16; $i++) {
            $o[$i] = $b[2 * $i] | ($b[2 * $i + 1] << 8);
        }
        return $o;
    };
    $carry = static function (array &$o): void {
        for ($i = 0; $i < 16; $i++) {
            $o[$i] += 65536;
            $c = $o[$i] >> 16;
            $o[($i + 1) * ($i < 15 ? 1 : 0)] += $c - 1 + 37 * ($c - 1) * ($i === 15 ? 1 : 0);
            $o[$i] -= $c << 16;
        }
    };
    $add = static function (array $a, array $b): array {
        $o = array_fill(0, 16, 0);
        for ($i = 0; $i < 16; $i++) $o[$i] = $a[$i] + $b[$i];
        return $o;
    };
    $sub = static function (array $a, array $b): array {
        $o = array_fill(0, 16, 0);
        for ($i = 0; $i < 16; $i++) $o[$i] = $a[$i] - $b[$i];
        return $o;
    };
    $mul = static function (array $a, array $b) use ($carry): array {
        $t = array_fill(0, 31, 0);
        for ($i = 0; $i < 16; $i++) {
            $ai = $a[$i];
            for ($j = 0; $j < 16; $j++) {
                $t[$i + $j] += $ai * $b[$j];
            }
        }
        for ($i = 0; $i < 15; $i++) {
            $t[$i] += 38 * $t[$i + 16];
        }
        $o = array_slice($t, 0, 16);
        $carry($o);
        $carry($o);
        return $o;
    };
    $sq = static fn(array $a): array => $mul($a, $a);
    $inv = static function (array $a) use ($mul, $sq): array {
        $c = $a;
        for ($i = 253; $i >= 0; $i--) {
            $c = $sq($c);
            if ($i !== 2 && $i !== 4) $c = $mul($c, $a);
        }
        return $c;
    };
    $sel = static function (array &$p, array &$q, int $b): void {
        $mask = ~$b + 1;
        for ($i = 0; $i < 16; $i++) {
            $t = $mask & ($p[$i] ^ $q[$i]);
            $p[$i] ^= $t;
            $q[$i] ^= $t;
        }
    };
    $packFe = static function (array $n) use ($carry, $sel): string {
        $t = $n;
        $carry($t);
        $carry($t);
        $carry($t);
        $m = array_fill(0, 16, 0);
        for ($j = 0; $j < 2; $j++) {
            $m[0] = $t[0] - 0xffed;
            for ($i = 1; $i < 15; $i++) {
                $m[$i] = $t[$i] - 0xffff - (($m[$i - 1] >> 16) & 1);
                $m[$i - 1] &= 0xffff;
            }
            $m[15] = $t[15] - 0x7fff - (($m[14] >> 16) & 1);
            $b = ($m[15] >> 16) & 1;
            $m[14] &= 0xffff;
            $sel($t, $m, 1 - $b);
        }
        $out = '';
        for ($i = 0; $i < 16; $i++) {
            $out .= chr($t[$i] & 0xff) . chr(($t[$i] >> 8) & 0xff);
        }
        return $out;
    };

    $x1 = $unpackFe($uCoord);
    $x2 = array_fill(0, 16, 0);
    $x2[0] = 1;
    $z2 = array_fill(0, 16, 0);
    $x3 = $x1;
    $z3 = array_fill(0, 16, 0);
    $z3[0] = 1;
    $a24 = array_fill(0, 16, 0);
    $a24[0] = 0xdb41;
    $a24[1] = 1;

    $swap = 0;
    for ($pos = 254; $pos >= 0; $pos--) {
        $bit = ($k[$pos >> 3] >> ($pos & 7)) & 1;
        $swap ^= $bit;
        $sel($x2, $x3, $swap);
        $sel($z2, $z3, $swap);
        $swap = $bit;

        $a = $add($x2, $z2);
        $aa = $sq($a);
        $b = $sub($x2, $z2);
        $bb = $sq($b);
        $e = $sub($aa, $bb);
        $c = $add($x3, $z3);
        $d = $sub($x3, $z3);
        $da = $mul($d, $a);
        $cb = $mul($c, $b);
        $x3 = $sq($add($da, $cb));
        $z3 = $mul($x1, $sq($sub($da, $cb)));
        $x2 = $mul($aa, $bb);
        $z2 = $mul($e, $add($aa, $mul($a24, $e)));
    }
    $sel($x2, $x3, $swap);
    $sel($z2, $z3, $swap);

    return $packFe($mul($x2, $inv($z2)));
}

function hatchX25519(string $privateKey, string $publicKey): string {
    if (strlen($privateKey) !== 32 || strlen($publicKey) !== 32) {
        throw new MuseApiException('Noise X25519 密钥长度无效', 'transient');
    }
    if (function_exists('sodium_crypto_scalarmult')) {
        try {
            return sodium_crypto_scalarmult($privateKey, $publicKey);
        } catch (Throwable $e) {
            throw new MuseApiException('Noise X25519 密钥协商失败', 'transient');
        }
    }
    $shared = hatchX25519Pure($privateKey, $publicKey);
    if ($shared === str_repeat("\x00", 32)) {
        throw new MuseApiException('Noise X25519 共享密钥无效', 'transient');
    }
    return $shared;
}

function hatchX25519Keypair(): array {
    $priv = random_bytes(32);
    $base = "\x09" . str_repeat("\x00", 31);
    $pub = function_exists('sodium_crypto_scalarmult_base')
        ? sodium_crypto_scalarmult_base($priv)
        : hatchX25519Pure($priv, $base);
    return ['priv' => $priv, 'pub' => $pub];
}

// ===========================================================================
// 2. Noise_XX_25519_AESGCM_SHA256
// ===========================================================================

class HatchCipherState {
    public string $key = '';
    public int $nonce = 0;

    public function __construct(string $key = '') {
        $this->key = $key;
        $this->nonce = 0;
    }

    public function hasKey(): bool {
        return strlen($this->key) === 32;
    }

    private function nonceBytes(): string {
        return "\x00\x00\x00\x00" . pack('J', $this->nonce);
    }

    public function encryptWithAD(string $ad, string $plaintext): string {
        if (!$this->hasKey()) return $plaintext;
        $tag = '';
        $ct = openssl_encrypt($plaintext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $this->nonceBytes(), $tag, $ad, 16);
        if (!is_string($ct) || strlen($tag) !== 16) {
            throw new MuseApiException('Noise AES-GCM 加密失败', 'transient');
        }
        $this->nonce++;
        return $ct . $tag;
    }

    public function decryptWithAD(string $ad, string $ciphertext): string {
        if (!$this->hasKey()) return $ciphertext;
        if (strlen($ciphertext) < 16) {
            throw new MuseApiException('Noise 密文长度不足', 'transient');
        }
        $ct = substr($ciphertext, 0, -16);
        $tag = substr($ciphertext, -16);
        $pt = openssl_decrypt($ct, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $this->nonceBytes(), $tag, $ad);
        if (!is_string($pt)) {
            throw new MuseApiException('Noise AES-GCM 解密失败', 'transient');
        }
        $this->nonce++;
        return $pt;
    }
}

class HatchSymmetricState {
    public string $h;
    public string $ck;
    public HatchCipherState $cipher;

    public function __construct() {
        $name = str_pad('Noise_XX_25519_AESGCM_SHA256', 32, "\x00");
        $this->h = $name;
        $this->ck = $name;
        $this->cipher = new HatchCipherState();
        $this->mixHash('');
    }

    public function mixHash(string $data): void {
        $this->h = hash('sha256', $this->h . $data, true);
    }

    public static function hkdf(string $ck, string $ikm): array {
        $temp = hash_hmac('sha256', $ikm, $ck, true);
        $out1 = hash_hmac('sha256', "\x01", $temp, true);
        $out2 = hash_hmac('sha256', $out1 . "\x02", $temp, true);
        return [$out1, $out2];
    }

    public function mixKey(string $ikm): void {
        [$ck, $k] = self::hkdf($this->ck, $ikm);
        $this->ck = $ck;
        $this->cipher = new HatchCipherState($k);
    }

    public function encryptAndHash(string $plaintext): string {
        $ct = $this->cipher->encryptWithAD($this->h, $plaintext);
        $this->mixHash($ct);
        return $ct;
    }

    public function decryptAndHash(string $ciphertext): string {
        $pt = $this->cipher->decryptWithAD($this->h, $ciphertext);
        $this->mixHash($ciphertext);
        return $pt;
    }

    public function split(): array {
        [$k1, $k2] = self::hkdf($this->ck, '');
        return [new HatchCipherState($k1), new HatchCipherState($k2)];
    }
}

class HatchNoiseXXInitiator {
    private HatchSymmetricState $ss;
    private ?array $ephemeral = null;
    private ?array $static = null;
    private string $remoteEph = '';
    private string $remoteStatic = '';
    private int $phase = 1;

    public function __construct() {
        $this->ss = new HatchSymmetricState();
    }

    public function writeMessage1(string $payload = ''): string {
        if ($this->phase !== 1) throw new MuseApiException('Noise 握手阶段错误(1)', 'transient');
        $this->ephemeral = hatchX25519Keypair();
        $this->ss->mixHash($this->ephemeral['pub']);
        $enc = $this->ss->encryptAndHash($payload);
        $this->phase = 2;
        return $this->ephemeral['pub'] . $enc;
    }

    public function readMessage2(string $message): string {
        if ($this->phase !== 2 || $this->ephemeral === null || strlen($message) < 96) {
            throw new MuseApiException('Noise 握手消息 2 异常', 'transient');
        }
        $this->remoteEph = substr($message, 0, 32);
        $this->ss->mixHash($this->remoteEph);
        $this->ss->mixKey(hatchX25519($this->ephemeral['priv'], $this->remoteEph));
        $staticRaw = $this->ss->decryptAndHash(substr($message, 32, 48));
        if (strlen($staticRaw) !== 32) {
            throw new MuseApiException('Noise 服务端静态公钥长度错误', 'transient');
        }
        $this->remoteStatic = $staticRaw;
        $this->ss->mixKey(hatchX25519($this->ephemeral['priv'], $this->remoteStatic));
        $payload = $this->ss->decryptAndHash(substr($message, 80));
        $this->phase = 3;
        return $payload;
    }

    public function writeMessage3(string $payload = ''): string {
        if ($this->phase !== 3 || $this->remoteEph === '') {
            throw new MuseApiException('Noise 握手阶段错误(3)', 'transient');
        }
        $this->static = hatchX25519Keypair();
        $encStatic = $this->ss->encryptAndHash($this->static['pub']);
        $this->ss->mixKey(hatchX25519($this->static['priv'], $this->remoteEph));
        $encPayload = $this->ss->encryptAndHash($payload);
        $this->phase = 4;
        return $encStatic . $encPayload;
    }

    public function split(): array {
        if ($this->phase !== 4) throw new MuseApiException('Noise split 阶段错误', 'transient');
        $this->phase = 5;
        return $this->ss->split();
    }
}

// ===========================================================================
// 3. Protobuf wire framing (mirroring muse2api wire.go)
// ===========================================================================

function hatchEncodeVarint(int $v): string {
    $out = '';
    if ($v < 0) {
        // Unsigned 64-bit two's complement varint encoding
        for ($i = 0; $i < 9; $i++) {
            $out .= chr(($v & 0x7f) | 0x80);
            $v = ($v >> 7) & 0x01ffffffffffffff;
        }
        return $out . chr($v & 0x01);
    }
    while ($v >= 0x80) {
        $out .= chr(($v & 0x7f) | 0x80);
        $v >>= 7;
    }
    return $out . chr($v);
}

function hatchFieldVarint(int $field, int $v): string {
    return hatchEncodeVarint(($field << 3) | 0) . hatchEncodeVarint($v);
}

function hatchFieldBytes(int $field, string $b): string {
    return hatchEncodeVarint(($field << 3) | 2) . hatchEncodeVarint(strlen($b)) . $b;
}

function hatchFieldBool(int $field, bool $v): string {
    return hatchFieldVarint($field, $v ? 1 : 0);
}

function hatchReadVarint(string $data, int &$pos): int {
    $len = strlen($data);
    $v = 0;
    $shift = 0;
    while (true) {
        if ($pos >= $len) throw new MuseApiException('Protobuf varint 截断', 'transient');
        $b = ord($data[$pos++]);
        $v |= ($b & 0x7f) << $shift;
        if (($b & 0x80) === 0) return $v;
        $shift += 7;
        if ($shift > 70) throw new MuseApiException('Protobuf varint 过长', 'transient');
    }
}

function hatchParseFields(string $data): array {
    $out = [];
    $pos = 0;
    $len = strlen($data);
    while ($pos < $len) {
        $tag = hatchReadVarint($data, $pos);
        $num = ($tag >> 3) & 0x1fffffff;
        $wire = $tag & 7;
        if ($wire === 0) {
            $out[] = ['num' => $num, 'wire' => 0, 'u64' => hatchReadVarint($data, $pos), 'bytes' => ''];
        } elseif ($wire === 2) {
            $flen = hatchReadVarint($data, $pos);
            if ($flen < 0 || $pos + $flen > $len) {
                throw new MuseApiException('Protobuf 长度字段越界', 'transient');
            }
            $out[] = ['num' => $num, 'wire' => 2, 'u64' => 0, 'bytes' => substr($data, $pos, $flen)];
            $pos += $flen;
        } elseif ($wire === 1) {
            if ($pos + 8 > $len) throw new MuseApiException('Protobuf fixed64 截断', 'transient');
            $out[] = ['num' => $num, 'wire' => 1, 'u64' => 0, 'bytes' => substr($data, $pos, 8)];
            $pos += 8;
        } elseif ($wire === 5) {
            if ($pos + 4 > $len) throw new MuseApiException('Protobuf fixed32 截断', 'transient');
            $out[] = ['num' => $num, 'wire' => 5, 'u64' => 0, 'bytes' => substr($data, $pos, 4)];
            $pos += 4;
        } else {
            throw new MuseApiException('不支持的 Protobuf wire 类型: ' . $wire, 'transient');
        }
    }
    return $out;
}

function hatchEncodeApplicationRequest(string $verb, string $path, array $headers, string $body, bool $endBody = true): string {
    $out = hatchFieldBytes(1, $verb) . hatchFieldBytes(2, $path);
    foreach ($headers as [$k, $v]) {
        $out .= hatchFieldBytes(3, hatchFieldBytes(1, (string)$k) . hatchFieldBytes(2, (string)$v));
    }
    if ($body !== '') {
        $out .= hatchFieldBytes(4, $body);
    }
    return $out . hatchFieldBool(5, $endBody);
}

function hatchEncodeServiceRequest(int $service, string $serviceFrameBytes): string {
    return hatchFieldVarint(1, $service) . hatchFieldBytes(2, $serviceFrameBytes);
}

function hatchEncodeServiceFrameRequest(int $streamId, string $appReqBytes): string {
    return hatchFieldVarint(1, $streamId) . hatchFieldBytes(2, $appReqBytes);
}

function hatchEncodeServiceFrameBodyChunk(int $streamId, string $data, bool $endBody): string {
    $chunk = ($data !== '' ? hatchFieldBytes(1, $data) : '') . hatchFieldBool(2, $endBody);
    return hatchFieldVarint(1, $streamId) . hatchFieldBytes(4, $chunk);
}

function hatchEncodeServiceFrameReset(int $streamId, int $code, string $reason): string {
    $reset = hatchFieldVarint(1, $code) . hatchFieldBytes(2, $reason);
    return hatchFieldVarint(1, $streamId) . hatchFieldBytes(5, $reset);
}

function hatchDecodeServiceResponse(string $data): string {
    foreach (hatchParseFields($data) as $f) {
        if ($f['num'] === 1 && $f['wire'] === 2) return $f['bytes'];
    }
    throw new MuseApiException('ServiceResponse 缺少 payload', 'transient');
}

function hatchDecodeApplicationResponse(string $data): array {
    $status = 0;
    $headers = [];
    $body = '';
    $endBody = false;
    foreach (hatchParseFields($data) as $f) {
        if ($f['num'] === 1 && $f['wire'] === 0) {
            $status = $f['u64'];
        } elseif ($f['num'] === 2 && $f['wire'] === 2) {
            $k = '';
            $v = '';
            foreach (hatchParseFields($f['bytes']) as $hf) {
                if ($hf['num'] === 1 && $hf['wire'] === 2) $k = $hf['bytes'];
                elseif ($hf['num'] === 2 && $hf['wire'] === 2) $v = $hf['bytes'];
            }
            $headers[] = [$k, $v];
        } elseif ($f['num'] === 3 && $f['wire'] === 2) {
            $body .= $f['bytes'];
        } elseif ($f['num'] === 4 && $f['wire'] === 0) {
            $endBody = $f['u64'] !== 0;
        }
    }
    return ['status' => $status, 'headers' => $headers, 'body' => $body, 'end_body' => $endBody];
}

function hatchDecodeServiceFrame(string $data): array {
    $frame = ['stream_id' => 0, 'kind' => 'unknown', 'response' => null, 'body_data' => '', 'body_end' => false, 'reset' => 0, 'reason' => ''];
    foreach (hatchParseFields($data) as $f) {
        if ($f['num'] === 1 && $f['wire'] === 0) {
            $frame['stream_id'] = $f['u64'];
        } elseif ($f['num'] === 3 && $f['wire'] === 2) {
            $frame['kind'] = 'response';
            $frame['response'] = hatchDecodeApplicationResponse($f['bytes']);
        } elseif ($f['num'] === 4 && $f['wire'] === 2) {
            $frame['kind'] = 'body_chunk';
            foreach (hatchParseFields($f['bytes']) as $cf) {
                if ($cf['num'] === 1 && $cf['wire'] === 2) $frame['body_data'] = $cf['bytes'];
                elseif ($cf['num'] === 2 && $cf['wire'] === 0) $frame['body_end'] = $cf['u64'] !== 0;
            }
        } elseif ($f['num'] === 5 && $f['wire'] === 2) {
            $frame['kind'] = 'reset';
            foreach (hatchParseFields($f['bytes']) as $rf) {
                if ($rf['num'] === 1 && $rf['wire'] === 0) $frame['reset'] = $rf['u64'];
                elseif ($rf['num'] === 2 && $rf['wire'] === 2) $frame['reason'] = $rf['bytes'];
            }
        }
    }
    return $frame;
}

function hatchSplitNoisePayload(string $data): array {
    $len = strlen($data);
    $total = max(1, (int)ceil($len / HATCH_MAX_CHUNK_PAYLOAD));
    if ($total > HATCH_MAX_CHUNKS) {
        throw new MuseApiException('Noise 帧数据过大', 'transient');
    }
    $id = random_int(1, PHP_INT_MAX);
    $chunks = [];
    for ($i = 0; $i < $total; $i++) {
        $slice = $len === 0 ? '' : substr($data, $i * HATCH_MAX_CHUNK_PAYLOAD, HATCH_MAX_CHUNK_PAYLOAD);
        $chunks[] = hatchFieldVarint(1, $id)
            . hatchFieldVarint(2, $i)
            . hatchFieldVarint(3, $total)
            . hatchFieldBytes(4, $slice);
    }
    return $chunks;
}

class HatchReassembler {
    private array $pending = [];

    public function feed(string $raw): ?string {
        $id = 0;
        $index = 0;
        $total = 1;
        $payload = '';
        foreach (hatchParseFields($raw) as $f) {
            if ($f['num'] === 1 && $f['wire'] === 0) $id = $f['u64'];
            elseif ($f['num'] === 2 && $f['wire'] === 0) $index = $f['u64'];
            elseif ($f['num'] === 3 && $f['wire'] === 0) $total = $f['u64'];
            elseif ($f['num'] === 4 && $f['wire'] === 2) $payload = $f['bytes'];
        }
        if ($total < 1 || $total > HATCH_MAX_CHUNKS || $index < 0 || $index >= $total) {
            throw new MuseApiException('Noise 分片参数无效', 'transient');
        }
        if ($total === 1) return $payload;
        if (!isset($this->pending[$id])) {
            if (count($this->pending) >= 32) {
                array_shift($this->pending);
            }
            $this->pending[$id] = ['total' => $total, 'parts' => [], 'size' => 0];
        }
        $asm = &$this->pending[$id];
        if ($asm['total'] !== $total || isset($asm['parts'][$index])) {
            unset($this->pending[$id]);
            throw new MuseApiException('Noise 分片重复或不一致', 'transient');
        }
        $asm['parts'][$index] = $payload;
        $asm['size'] += strlen($payload);
        if ($asm['size'] > HATCH_MAX_ASSEMBLY) {
            unset($this->pending[$id]);
            throw new MuseApiException('Noise 分片重组超过 16 MiB', 'transient');
        }
        if (count($asm['parts']) < $total) return null;
        $out = '';
        for ($i = 0; $i < $total; $i++) $out .= $asm['parts'][$i];
        unset($this->pending[$id]);
        return $out;
    }
}

// ===========================================================================
// 4. Minimal RFC 6455 TLS WebSocket Client (with HTTP/SOCKS5 proxy support)
// ===========================================================================

function hatchFindCaFile(): string {
    $candidates = array_filter([
        (string)ini_get('openssl.cafile'),
        (string)ini_get('curl.cainfo'),
        '/etc/pki/tls/certs/ca-bundle.crt',
        '/etc/ssl/certs/ca-certificates.crt',
        '/etc/ssl/cert.pem',
    ]);
    foreach ($candidates as $path) {
        if (is_file($path) && is_readable($path)) return $path;
    }
    return '';
}

class HatchWebSocket {
    /** @var resource */
    private $sock;
    private string $buf = '';
    private bool $closed = false;

    public function __construct(string $wsUrl, string $proxy = '', int $timeout = 20) {
        $u = parse_url($wsUrl);
        $scheme = strtolower((string)($u['scheme'] ?? 'wss'));
        $host = (string)($u['host'] ?? '');
        $port = (int)($u['port'] ?? ($scheme === 'wss' ? 443 : 80));
        $path = ($u['path'] ?? '/') . (isset($u['query']) ? '?' . $u['query'] : '');
        if ($host === '') throw new MuseApiException('WebSocket 地址无效', 'transient');

        if ($proxy === '') {
            $proxy = museResolveProxy([], $wsUrl);
        }

        $sslOpts = [
            'peer_name' => $host,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'SNI_enabled' => true,
            'alpn_protocols' => 'http/1.1',
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ];
        $caFile = hatchFindCaFile();
        if ($caFile !== '') {
            $sslOpts['cafile'] = $caFile;
        }
        $ctx = stream_context_create(['ssl' => $sslOpts]);

        if ($proxy !== '') {
            $sock = $this->connectViaProxy($proxy, $host, $port, $scheme === 'wss', $ctx, $timeout);
        } else {
            $remote = ($scheme === 'wss' ? 'tls://' : 'tcp://') . $host . ':' . $port;
            $sock = false;
            $errno = 0;
            $errstr = '';
            $warnings = [];
            // Try default stack first; if TLS handshake is reset (e.g. IPv6 issue), retry forcing IPv4.
            $contexts = [$ctx, stream_context_create(['ssl' => $sslOpts, 'socket' => ['bindto' => '0:0']])];
            foreach ($contexts as $tryCtx) {
                $errno = 0;
                $errstr = '';
                $warnings = [];
                set_error_handler(static function (int $no, string $str) use (&$warnings): bool {
                    $warnings[] = $str;
                    return true;
                });
                try {
                    $sock = stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $tryCtx);
                } finally {
                    restore_error_handler();
                }
                if (is_resource($sock)) break;
            }
            if (!is_resource($sock)) {
                $detail = implode(' | ', array_filter(array_unique(array_merge([$errstr], $warnings))));
                $hint = (str_contains($detail, 'SSL: Success') || str_contains($detail, 'Failed to enable crypto'))
                    ? '（直连 hatch.metaaivm.com:443 握手被重置，请在号池账号或 backend/config.php 的 muse_proxy 中配置海外代理）'
                    : '';
                throw new MuseApiException("连接网关失败：{$detail} ({$errno}){$hint}", 'transient');
            }
        }

        stream_set_timeout($sock, $timeout);
        $key = base64_encode(random_bytes(16));
        $hostHeader = (($scheme === 'wss' && $port === 443) || ($scheme === 'ws' && $port === 80)) ? $host : "$host:$port";
        $req = "GET $path HTTP/1.1\r\n"
            . "Host: $hostHeader\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: $key\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "User-Agent: " . HATCH_USER_AGENT . "\r\n\r\n";
        $this->sock = $sock;
        $this->writeAll($req);

        $headerBuf = '';
        while (!str_contains($headerBuf, "\r\n\r\n")) {
            $chunk = fread($this->sock, 4096);
            if ($chunk === '' || $chunk === false) {
                $this->close();
                throw new MuseApiException('WebSocket 握手未收到完整响应', 'transient');
            }
            $headerBuf .= $chunk;
            if (strlen($headerBuf) > 32768) {
                $this->close();
                throw new MuseApiException('WebSocket 握手响应头过大', 'transient');
            }
        }
        [$rawHeaders, $extra] = explode("\r\n\r\n", $headerBuf, 2);
        $this->buf = $extra;
        $lines = explode("\r\n", $rawHeaders);
        if (!preg_match('#^HTTP/1\.\d\s+101\b#', $lines[0] ?? '')) {
            $this->close();
            $code = 0;
            if (preg_match('#^HTTP/1\.\d\s+(\d+)#', $lines[0] ?? '', $m)) $code = (int)$m[1];
            $kind = in_array($code, [401, 403], true) ? 'auth' : 'transient';
            throw new MuseApiException('WebSocket 升级失败：' . trim($lines[0] ?? 'unknown'), $kind);
        }
        $expectedAccept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        $gotAccept = '';
        foreach ($lines as $line) {
            if (stripos($line, 'sec-websocket-accept:') === 0) {
                $gotAccept = trim(substr($line, 21));
            }
        }
        if ($gotAccept !== $expectedAccept) {
            $this->close();
            throw new MuseApiException('WebSocket Accept 校验失败', 'transient');
        }
    }

    private function connectViaProxy(string $proxy, string $targetHost, int $targetPort, bool $useTls, $ctx, int $timeout) {
        $p = parse_url($proxy);
        $pScheme = strtolower((string)($p['scheme'] ?? 'http'));
        $pHost = (string)($p['host'] ?? '');
        $pPort = (int)($p['port'] ?? ($pScheme === 'https' ? 443 : ($pScheme === 'http' ? 80 : 1080)));
        $pUser = isset($p['user']) ? rawurldecode($p['user']) : '';
        $pPass = isset($p['pass']) ? rawurldecode($p['pass']) : '';
        $errno = 0;
        $errstr = '';
        $remote = ($pScheme === 'https' ? 'tls://' : 'tcp://') . $pHost . ':' . $pPort;
        $sock = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!is_resource($sock)) {
            throw new MuseApiException("连接代理失败：$errstr ($errno)", 'transient');
        }
        stream_set_timeout($sock, $timeout);

        if (str_starts_with($pScheme, 'socks5')) {
            $methods = $pUser !== '' ? "\x05\x02\x00\x02" : "\x05\x01\x00";
            fwrite($sock, $methods);
            $resp = fread($sock, 2);
            if (strlen($resp) !== 2 || ord($resp[0]) !== 5 || ord($resp[1]) === 0xff) {
                fclose($sock);
                throw new MuseApiException('SOCKS5 代理协商失败', 'transient');
            }
            if (ord($resp[1]) === 2) {
                fwrite($sock, "\x01" . chr(strlen($pUser)) . $pUser . chr(strlen($pPass)) . $pPass);
                $auth = fread($sock, 2);
                if (strlen($auth) !== 2 || ord($auth[1]) !== 0) {
                    fclose($sock);
                    throw new MuseApiException('SOCKS5 代理认证失败', 'transient');
                }
            }
            $req = "\x05\x01\x00\x03" . chr(strlen($targetHost)) . $targetHost . pack('n', $targetPort);
            fwrite($sock, $req);
            $rep = fread($sock, 4);
            if (strlen($rep) !== 4 || ord($rep[1]) !== 0) {
                fclose($sock);
                throw new MuseApiException('SOCKS5 代理建连失败', 'transient');
            }
            $atyp = ord($rep[3]);
            if ($atyp === 1) fread($sock, 6);
            elseif ($atyp === 3) { $l = ord(fread($sock, 1)); fread($sock, $l + 2); }
            elseif ($atyp === 4) fread($sock, 18);
        } else {
            $connect = "CONNECT $targetHost:$targetPort HTTP/1.1\r\nHost: $targetHost:$targetPort\r\n";
            if ($pUser !== '') {
                $connect .= 'Proxy-Authorization: Basic ' . base64_encode("$pUser:$pPass") . "\r\n";
            }
            $connect .= "\r\n";
            fwrite($sock, $connect);
            $hdr = '';
            while (!str_contains($hdr, "\r\n\r\n")) {
                $c = fread($sock, 2048);
                if ($c === '' || $c === false) { fclose($sock); throw new MuseApiException('HTTP 代理隧道失败', 'transient'); }
                $hdr .= $c;
            }
            $firstLine = explode("\r\n", $hdr, 2)[0] ?? '';
            if (!preg_match('#^HTTP/1\.\d\s+200\b#', $firstLine)) {
                fclose($sock);
                throw new MuseApiException('HTTP 代理拒绝连接：' . trim($firstLine), 'transient');
            }
        }

        if ($useTls) {
            @error_clear_last();
            $ok = @stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            if ($ok !== true) {
                $last = error_get_last();
                $detail = trim((string)($last['message'] ?? ''));
                fclose($sock);
                throw new MuseApiException('代理隧道 TLS 握手失败' . ($detail !== '' ? '：' . $detail : ''), 'transient');
            }
        }
        return $sock;
    }

    private function writeAll(string $data): void {
        $total = strlen($data);
        $written = 0;
        while ($written < $total) {
            $n = @fwrite($this->sock, substr($data, $written));
            if ($n === false || $n === 0) {
                $this->close();
                throw new MuseApiException('WebSocket 写入失败', 'transient');
            }
            $written += $n;
        }
    }

    private function readExact(int $n, int $timeout): string {
        stream_set_timeout($this->sock, $timeout);
        while (strlen($this->buf) < $n) {
            $chunk = @fread($this->sock, max(8192, $n - strlen($this->buf)));
            if ($chunk === '' || $chunk === false) {
                $meta = stream_get_meta_data($this->sock);
                $this->close();
                throw new MuseApiException(!empty($meta['timed_out']) ? 'WebSocket 读取超时' : 'WebSocket 连接已关闭', 'transient');
            }
            $this->buf .= $chunk;
        }
        $out = substr($this->buf, 0, $n);
        $this->buf = substr($this->buf, $n);
        return $out;
    }

    public function sendFrame(int $opcode, string $payload): void {
        if ($this->closed) throw new MuseApiException('WebSocket 已关闭', 'transient');
        $len = strlen($payload);
        $header = chr(0x80 | ($opcode & 0x0f));
        if ($len < 126) {
            $header .= chr(0x80 | $len);
        } elseif ($len < 65536) {
            $header .= chr(0x80 | 126) . pack('n', $len);
        } else {
            $header .= chr(0x80 | 127) . pack('J', $len);
        }
        $mask = random_bytes(4);
        $masked = $payload ^ str_repeat($mask, (int)ceil($len / 4));
        if ($len > 0) $masked = substr($masked, 0, $len);
        $this->writeAll($header . $mask . $masked);
    }

    public function sendBinary(string $payload): void {
        $this->sendFrame(0x2, $payload);
    }

    public function sendPong(string $payload = ''): void {
        $this->sendFrame(0xA, $payload);
    }

    public function readMessage(int $timeout = 60): array {
        $msgOpcode = 0;
        $msgData = '';
        while (true) {
            $h = $this->readExact(2, $timeout);
            $b1 = ord($h[0]);
            $b2 = ord($h[1]);
            $fin = ($b1 & 0x80) !== 0;
            $opcode = $b1 & 0x0f;
            $masked = ($b2 & 0x80) !== 0;
            $len = $b2 & 0x7f;
            if ($len === 126) {
                $len = unpack('n', $this->readExact(2, $timeout))[1];
            } elseif ($len === 127) {
                $len = unpack('J', $this->readExact(8, $timeout))[1];
            }
            if ($len > 67108864) {
                $this->close();
                throw new MuseApiException('WebSocket 帧过大', 'transient');
            }
            $maskKey = $masked ? $this->readExact(4, $timeout) : '';
            $payload = $len > 0 ? $this->readExact($len, $timeout) : '';
            if ($masked && $len > 0) {
                $payload ^= substr(str_repeat($maskKey, (int)ceil($len / 4)), 0, $len);
            }

            if ($opcode === 0x9) { // Ping
                $this->sendPong($payload);
                continue;
            }
            if ($opcode === 0xA) { // Pong
                continue;
            }
            if ($opcode === 0x8) { // Close
                $closeCode = strlen($payload) >= 2 ? unpack('n', substr($payload, 0, 2))[1] : 0;
                $closeReason = strlen($payload) > 2 ? trim(substr($payload, 2, 120)) : '';
                $this->close();
                $detail = $closeCode ? " (code={$closeCode}" . ($closeReason !== '' ? " {$closeReason}" : '') . ')' : '';
                throw new MuseApiException('网关主动关闭 WebSocket 连接' . $detail, 'transient');
            }
            if ($opcode !== 0x0) {
                $msgOpcode = $opcode;
            }
            $msgData .= $payload;
            if ($fin) {
                return ['opcode' => $msgOpcode, 'data' => $msgData];
            }
        }
    }

    public function isClosed(): bool {
        return $this->closed;
    }

    public function close(): void {
        if (!$this->closed) {
            $this->closed = true;
            if (is_resource($this->sock)) {
                @fclose($this->sock);
            }
        }
    }
}

// ===========================================================================
// 5. Hatch Gateway Client (Bootstrap + Noise RPC + Chat + Media Download)
// ===========================================================================

function hatchCookieHeaders(string $baseUrl): array {
    return [
        'Accept: */*',
        'Accept-Language: en-US,en;q=0.9,en-GB;q=0.8',
        'Sec-Fetch-Site: same-origin',
        'Sec-Fetch-Mode: cors',
        'Sec-Fetch-Dest: empty',
        'Priority: u=4',
        'Pragma: no-cache',
        'Cache-Control: no-cache',
        'User-Agent: ' . HATCH_USER_AGENT,
    ];
}

function hatchRequestJson(array &$account, string $method, string $path, ?array $body = null, int $timeout = 25): array {
    $base = rtrim((string)($account['base_url'] ?: 'https://muse.ai'), '/');
    $res = museCurlRequest($account, $base . $path, $method, $body, $timeout, hatchCookieHeaders($base));
    if (!empty($res['set_cookies']) && ($account['mode'] ?? '') === 'muse_cookie') {
        $account['cookie'] = poolMergeSetCookies((string)$account['cookie'], $res['set_cookies']);
    }
    if ($res['code'] === 401 || $res['code'] === 403) {
        throw new MuseApiException("上游认证失败 HTTP {$res['code']}", 'auth');
    }
    if ($res['code'] < 200 || $res['code'] >= 300) {
        throw new MuseApiException("$method $path HTTP {$res['code']}", museClassifyHttpError($res['code'], $res['body']));
    }
    $data = json_decode($res['body'], true);
    if (!is_array($data)) {
        throw new MuseApiException("$method $path 返回非 JSON", 'transient');
    }
    return $data;
}

function hatchIsRunningState(string $state): bool {
    return in_array(strtoupper(trim($state)), ['RUNNING', 'READY', 'ACTIVE'], true);
}

function hatchBootstrap(array &$account): array {
    $info = hatchRequestJson($account, 'GET', '/api/session?vm_state=live');
    $vmId = trim((string)($info['vm_id'] ?? $info['data']['vm_id'] ?? ''));
    $endpoint = trim((string)($info['endpoint_url'] ?? $info['data']['endpoint_url'] ?? ''));
    $state = trim((string)($info['vm_state'] ?? $info['data']['vm_state'] ?? ''));
    $status = trim((string)($info['status'] ?? $info['data']['status'] ?? ''));
    if ($vmId === '' || $endpoint === '') {
        throw new MuseApiException("Muse 未分配可用工作区 VM（status={$status}）", $status === 'unauthenticated' ? 'auth' : 'transient');
    }

    if (!hatchIsRunningState($state)) {
        $retryCount = 0;
        hatchRequestJson($account, 'POST', '/api/hatch/vm/wake', [
            'vm_id' => $vmId,
            'retry_count' => $retryCount,
            'connect_attempt_id' => bin2hex(random_bytes(16)),
        ]);
        $lastWakeAt = time();
        $deadline = time() + 75;
        $emptyStatePolls = 0;
        $lastPollErr = '';
        while (true) {
            usleep(1500000);
            try {
                $info = hatchRequestJson($account, 'GET', '/api/session?vm_state=live');
                $id2 = trim((string)($info['vm_id'] ?? $info['data']['vm_id'] ?? ''));
                $ep2 = trim((string)($info['endpoint_url'] ?? $info['data']['endpoint_url'] ?? ''));
                if ($id2 !== '') $vmId = $id2;
                if ($ep2 !== '') $endpoint = $ep2;
                $state = trim((string)($info['vm_state'] ?? $info['data']['vm_state'] ?? ''));
                $status = trim((string)($info['status'] ?? $info['data']['status'] ?? ''));
                $lastPollErr = '';
                if (hatchIsRunningState($state)) break;
                if ($state === '' || strcasecmp($state, 'UNKNOWN') === 0) {
                    $emptyStatePolls++;
                    if ($emptyStatePolls >= 2) break;
                } else {
                    $emptyStatePolls = 0;
                    if (in_array(strtoupper($state), ['STOPPED', 'SUSPENDED', 'SLEEPING', 'PAUSED', 'OFFLINE'], true) && (time() - $lastWakeAt) >= 15) {
                        $retryCount++;
                        $lastWakeAt = time();
                        try {
                            hatchRequestJson($account, 'POST', '/api/hatch/vm/wake', [
                                'vm_id' => $vmId,
                                'retry_count' => $retryCount,
                                'connect_attempt_id' => bin2hex(random_bytes(16)),
                            ]);
                        } catch (MuseApiException $we) {
                            if ($we->kind === 'auth') throw $we;
                            $lastPollErr = $we->getMessage();
                        }
                    }
                }
            } catch (MuseApiException $e) {
                if ($e->kind === 'auth') throw $e;
                $lastPollErr = $e->getMessage();
            }
            if (time() >= $deadline) {
                $extra = $lastPollErr !== '' ? ", err={$lastPollErr}" : '';
                throw new MuseApiException("Muse VM ({$vmId}) 唤醒超时（state={$state}, status={$status}{$extra}）", 'transient');
            }
        }
        usleep(1200000);
    }

    try {
        $tokenResp = hatchRequestJson($account, 'POST', '/api/hatch/token', [
            'vmAddress' => $endpoint,
            'vmName' => $vmId,
        ]);
    } catch (MuseApiException $e) {
        if ($e->kind !== 'auth') throw $e;
        // Refresh session once for stale hatch_vml
        hatchRequestJson($account, 'GET', '/api/session?vm_state=live');
        $tokenResp = hatchRequestJson($account, 'POST', '/api/hatch/token', [
            'vmAddress' => $endpoint,
            'vmName' => $vmId,
        ]);
    }

    $authToken = trim((string)($tokenResp['token'] ?? ''));
    if ($authToken === '') {
        throw new MuseApiException('hatch/token 响应缺少 token', 'auth');
    }

    $notary = '';
    try {
        $nr = hatchRequestJson($account, 'POST', '/api/hatch/noise-notary-token', ['vmName' => $vmId]);
        $notary = trim((string)($nr['notaryToken'] ?? ''));
    } catch (Throwable) {
        // Optional notary token
    }

    $params = [
        'vm_id' => $vmId,
        'auth_token' => $authToken,
        'app_id' => HATCH_DEFAULT_APP_ID,
        'request_id' => bin2hex(random_bytes(16)),
    ];
    if ($notary !== '') $params['notary_token'] = $notary;

    return [
        'vm_id' => $vmId,
        'endpoint' => $endpoint,
        'ws_url' => 'wss://' . HATCH_DEFAULT_LB_HOST . HATCH_DEFAULT_WS_PATH . '?' . http_build_query($params),
    ];
}

class HatchConn {
    private HatchWebSocket $ws;
    private HatchCipherState $tx;
    private HatchCipherState $rx;
    private HatchReassembler $reasm;
    private int $nextStreamId = 1;
    private string $nodeId;
    private bool $registered = false;

    public function __construct(string $wsUrl, string $proxy = '') {
        $this->ws = new HatchWebSocket($wsUrl, $proxy, 20);
        $this->reasm = new HatchReassembler();
        $this->nodeId = bin2hex(random_bytes(16));

        $noise = new HatchNoiseXXInitiator();
        $msg1 = $noise->writeMessage1("\x0a\x20" . random_bytes(32));
        $this->ws->sendBinary($msg1);

        $msg2 = $this->ws->readMessage(20);
        if ($msg2['opcode'] !== 0x2) {
            $this->close();
            throw new MuseApiException('Noise 握手响应非二进制消息', 'transient');
        }
        $noise->readMessage2($msg2['data']);

        $msg3 = $noise->writeMessage3('');
        $this->ws->sendBinary($msg3);
        [$this->tx, $this->rx] = $noise->split();
    }

    public function nodeId(): string {
        return $this->nodeId;
    }

    private function writeEncrypted(string $payload): void {
        foreach (hatchSplitNoisePayload($payload) as $chunk) {
            $this->ws->sendBinary($this->tx->encryptWithAD('', $chunk));
        }
    }

    public function rpc(string $method, string $path, ?array $params = null, int $timeout = 30, $sinkFp = null): array {
        $body = '';
        $headers = [
            ['x-request-id', bin2hex(random_bytes(16))],
            ['x-app-id', HATCH_DEFAULT_APP_ID],
            ['Accept-Language', 'en-US'],
        ];
        if ($method === 'GET' || $method === 'DELETE') {
            if ($params) {
                $qs = http_build_query($params);
                if ($qs !== '') $path .= (str_contains($path, '?') ? '&' : '?') . $qs;
            }
        } else {
            $body = json_encode($params ?? new stdClass(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            array_unshift($headers, ['Content-Type', 'application/json']);
        }

        $streamId = $this->nextStreamId++;
        if (strlen($body) > HATCH_MAX_CHUNK_PAYLOAD) {
            // Stream large request bodies (e.g. reference images) in 16 KiB ServiceFrame body chunks
            $headFrame = hatchEncodeServiceFrameRequest($streamId, hatchEncodeApplicationRequest($method, $path, $headers, '', false));
            $this->writeEncrypted(hatchEncodeServiceRequest(HATCH_SERVICE_DAEMON, $headFrame));
            $totalBody = strlen($body);
            for ($off = 0; $off < $totalBody; $off += HATCH_BODY_CHUNK_SIZE) {
                $slice = substr($body, $off, HATCH_BODY_CHUNK_SIZE);
                $isEnd = ($off + HATCH_BODY_CHUNK_SIZE) >= $totalBody;
                $chunkFrame = hatchEncodeServiceFrameBodyChunk($streamId, $slice, $isEnd);
                $this->writeEncrypted(hatchEncodeServiceRequest(HATCH_SERVICE_DAEMON, $chunkFrame));
            }
        } else {
            $reqFrame = hatchEncodeServiceFrameRequest($streamId, hatchEncodeApplicationRequest($method, $path, $headers, $body, true));
            $this->writeEncrypted(hatchEncodeServiceRequest(HATCH_SERVICE_DAEMON, $reqFrame));
        }

        $status = 0;
        $respHeaders = [];
        $respBody = '';
        $writtenBytes = 0;
        $deadline = time() + $timeout;

        while (true) {
            $left = $deadline - time();
            if ($left <= 0) {
                try {
                    $this->writeEncrypted(hatchEncodeServiceRequest(HATCH_SERVICE_DAEMON, hatchEncodeServiceFrameReset($streamId, 1, 'client timeout')));
                } catch (Throwable) {}
                throw new MuseApiException("网关 RPC 超时：$method $path", 'transient');
            }
            $msg = $this->ws->readMessage($left);
            if ($msg['opcode'] !== 0x2) continue;
            $plain = $this->rx->decryptWithAD('', $msg['data']);
            $assembled = $this->reasm->feed($plain);
            if ($assembled === null) continue;
            $frameBytes = hatchDecodeServiceResponse($assembled);
            $frame = hatchDecodeServiceFrame($frameBytes);
            if ($frame['stream_id'] !== $streamId) continue;

            if ($frame['kind'] === 'response' && is_array($frame['response'])) {
                $status = (int)$frame['response']['status'];
                $respHeaders = $frame['response']['headers'];
                $chunk = (string)$frame['response']['body'];
                if ($chunk !== '') {
                    if ($sinkFp !== null && $status >= 200 && $status < 300) {
                        $writtenBytes += (int)fwrite($sinkFp, $chunk);
                    } else {
                        $respBody .= $chunk;
                    }
                }
                if (!empty($frame['response']['end_body'])) break;
            } elseif ($frame['kind'] === 'body_chunk') {
                $chunk = (string)$frame['body_data'];
                if ($chunk !== '') {
                    if ($sinkFp !== null && $status >= 200 && $status < 300) {
                        $writtenBytes += (int)fwrite($sinkFp, $chunk);
                    } else {
                        $respBody .= $chunk;
                        if (strlen($respBody) > 67108864) {
                            throw new MuseApiException('RPC 响应体超过限制', 'transient');
                        }
                    }
                }
                if (!empty($frame['body_end'])) break;
            } elseif ($frame['kind'] === 'reset') {
                throw new MuseApiException("网关重置流：code={$frame['reset']} {$frame['reason']}", 'transient');
            }
        }

        return ['status' => $status, 'headers' => $respHeaders, 'body' => $respBody, 'written' => $writtenBytes];
    }

    public function register(): void {
        if ($this->registered) return;
        try {
            $this->rpc('POST', '/api/nodes/register', [
                'node_id' => $this->nodeId,
                'display_name' => 'Web',
                'platform' => 'web',
                'commands_v2' => ['ping' => ['description' => 'Connection liveness check']],
            ], 15);
        } catch (Throwable) {}
        $res = $this->rpc('POST', '/client/register-capabilities', [
            'client_id' => $this->nodeId,
            'platform' => 'web',
            'display_name' => 'Muse Web',
            'version' => '0.0.0',
            'capabilities' => [
                'data_sources' => new stdClass(),
                'device_commands' => new stdClass(),
                'hatch_app_commands' => new stdClass(),
                'rendering' => [
                    'supported_presentations' => ['text_with_button', 'generic_list'],
                    'supported_inline_presentations' => ['option'],
                    'supported_text_entities' => [],
                ],
            ],
        ], 15);
        if ($res['status'] >= 400) {
            throw new MuseApiException('注册客户端能力失败 HTTP ' . $res['status'], $res['status'] === 401 || $res['status'] === 403 ? 'auth' : 'transient');
        }
        $this->registered = true;
    }

    public function isClosed(): bool {
        return $this->ws->isClosed();
    }

    public function close(): void {
        $this->ws->close();
    }
}

// ===========================================================================
// 6. Prompt builders, history parsing, media extraction & job execution
// ===========================================================================

function hatchBuildPrompt(string $kind, string $prompt, string $ratio, int $duration, bool $hasRef): string {
    $prompt = trim($prompt);
    if ($kind === 'text') {
        return "【输出要求：请直接一次性输出最终完整正文，严禁调用任何工具，严禁查询历史记忆或用户偏好记录，不要输出“我先查一下/好的马上生成”等开场白或过程提示】\n\n" . $prompt;
    }
    $ratioMap = [
        '9:16' => '严格 9:16 竖屏满屏画幅（9:16 vertical portrait aspect ratio，高大于宽的竖版画面，绝对不要生成横屏）',
        '16:9' => '16:9 宽屏横屏画幅（16:9 widescreen landscape aspect ratio）',
        '1:1' => '1:1 正方形画幅（1:1 square aspect ratio）',
    ];
    $ratioDesc = $ratioMap[$ratio] ?? ($ratio . ' 画面比例');
    if ($kind === 'image') {
        $parts = [];
        $parts[] = $hasRef
            ? '基于我本次上传附带的参考图片进行生图/编辑：' . $prompt
            : '全新文生图创作（当前未提供任何参考图，请勿查找历史相册或向用户索要原图，直接根据文字描述从零绘制生成一张全新图片）：' . $prompt;
        $parts[] = '【画面构图与比例要求】：' . $ratioDesc;
        if ($hasRef) {
            $parts[] = '【纯净画面要求】：清除参考图中的文字、水印、签名、角标及 Logo，输出纯净无字画面';
        }
        return implode('，', $parts);
    }
    $shape = $ratio === '9:16'
        ? '严格 9:16 竖屏手机满屏视频（9:16 vertical portrait video，720x1280，严禁横屏或黑边）'
        : ($ratio === '16:9' ? '16:9 宽屏横屏视频（16:9 widescreen landscape video）' : '1:1 方形动态视频');
    $prefix = $hasRef
        ? '基于我本次上传的参考图片附件作为第一帧参考图（严禁使用历史图片或任何其他图像，必须严格以我当前刚刚上传的这张图片为起始帧）'
        : '全新文生视频创作（纯文本全新生成，严禁参考任何历史图片或上下文）';
    return "{$prefix}：生成 {$duration} 秒{$shape}：{$prompt}";
}

function hatchEventName(array $ev): string {
    $n = (string)($ev['event_name'] ?? '');
    return $n !== '' ? $n : (string)($ev['event'] ?? '');
}

function hatchEventText(array $ev): string {
    foreach (['display_text', 'text'] as $k) {
        if (!empty($ev[$k]) && is_string($ev[$k])) return $ev[$k];
    }
    if (isset($ev['payload']) && is_array($ev['payload'])) {
        foreach (['display_text', 'text', 'content', 'delta'] as $k) {
            if (!empty($ev['payload'][$k]) && is_string($ev['payload'][$k])) return $ev['payload'][$k];
        }
    }
    return '';
}

function hatchHistoryEvents(array $payload): array {
    $node = isset($payload['result']) && is_array($payload['result']) ? $payload['result'] : $payload;
    foreach (['chat_events', 'events', 'history'] as $k) {
        if (isset($node[$k]) && is_array($node[$k])) {
            return array_values(array_filter($node[$k], 'is_array'));
        }
    }
    return [];
}

function hatchFindUserIndex(array $events, string $messageId, string $prompt): int {
    if ($messageId !== '') {
        foreach ($events as $idx => $ev) {
            if (hatchEventName($ev) === 'message.user' && (string)($ev['message_id'] ?? '') === $messageId) {
                return $idx;
            }
        }
    }
    $needle = mb_substr(trim($prompt), 0, 80);
    for ($i = count($events) - 1; $i >= 0; $i--) {
        if (hatchEventName($events[$i]) !== 'message.user') continue;
        $txt = trim(hatchEventText($events[$i]));
        if ($txt !== '' && ($txt === trim($prompt) || ($needle !== '' && str_contains($txt, $needle)))) {
            return $i;
        }
    }
    return -1;
}

function hatchIsPendingPreamble(string $text): bool {
    $t = trim($text);
    if ($t === '') return false;
    $len = function_exists('mb_strlen') ? mb_strlen($t, 'UTF-8') : strlen($t);
    if ($len > 140) return false;
    $low = strtolower($t);
    static $markers = [
        '先查下', '我先查', '先帮你查', '先查看', '查下你的偏好', '偏好记录', '查一下', '查询一下',
        '先为你查', '马上为你', '稍等', '正在整理', '正在生成', '稍后为你', '再按你给的格式',
        'let me check', "i'll check", 'checking your', 'one moment', 'just a moment',
    ];
    foreach ($markers as $m) {
        if (str_contains($low, $m)) return true;
    }
    return false;
}

function hatchLatestAssistantText(array $events): string {
    $byId = [];
    $order = [];
    $anon = '';
    $deltaBuf = '';
    foreach ($events as $ev) {
        $name = hatchEventName($ev);
        if ($name === 'delta.text_append' || $name === 'message.delta') {
            $d = hatchEventText($ev);
            if ($d !== '') $deltaBuf .= $d;
            continue;
        }
        if ($name !== 'message.assistant') continue;
        if (!empty($ev['reply_to_message_id'])) continue;
        if (isset($ev['payload']) && is_array($ev['payload']) && !empty($ev['payload']['reply_to_message_id'])) continue;
        $txt = trim(hatchEventText($ev));
        if ($txt === '') continue;
        $mid = trim((string)($ev['message_id'] ?? $ev['id'] ?? ($ev['payload']['message_id'] ?? '')));
        if ($mid !== '') {
            if (!array_key_exists($mid, $byId)) $order[] = $mid;
            $byId[$mid] = $txt;
        } else {
            $anon = $txt;
        }
    }
    if ($order) {
        $msgs = array_map(static fn($id) => $byId[$id], $order);
        if (count($msgs) > 1) {
            $filtered = array_values(array_filter($msgs, static fn($m) => !hatchIsPendingPreamble($m)));
            if ($filtered) $msgs = $filtered;
        }
        $assembled = trim(implode("\n\n", $msgs));
    } else {
        $assembled = $anon;
    }
    $deltaTrim = trim($deltaBuf);
    if ($deltaTrim !== '' && strlen($deltaTrim) > strlen($assembled)) {
        return $deltaTrim;
    }
    return $assembled;
}

function hatchAssistantTurnState(array $events, array $payload = []): array {
    $streaming = false;
    $done = false;
    $node = isset($payload['result']) && is_array($payload['result']) ? $payload['result'] : $payload;
    foreach ([$payload, $node] as $scope) {
        if (!is_array($scope)) continue;
        if (!empty($scope['is_streaming']) || !empty($scope['streaming']) || !empty($scope['in_progress']) || !empty($scope['turn_in_progress'])) {
            $streaming = true;
        }
        $st = strtolower(trim((string)($scope['status'] ?? $scope['turn_status'] ?? '')));
        if (in_array($st, ['streaming', 'in_progress', 'running', 'pending', 'generating', 'thinking'], true)) {
            $streaming = true;
        }
    }
    foreach ($events as $ev) {
        $name = strtolower(hatchEventName($ev));
        $p = isset($ev['payload']) && is_array($ev['payload']) ? $ev['payload'] : [];
        if (in_array($name, ['delta.message_done', 'message.done', 'turn.complete', 'turn.completed', 'chat.complete', 'run.completed', 'response.completed', 'stream.done'], true)) {
            $done = true;
            $streaming = false;
            continue;
        }
        if (in_array($name, ['delta.text_append', 'message.delta', 'thinking', 'thought', 'tool.call', 'tool.start', 'tool.running'], true)
            || (preg_match('/(tool|search|memory|think|thought|plan|progress|delta)/', $name) && !preg_match('/(done|complete|completed|finished|end)$/', $name))) {
            $streaming = true;
            $done = false;
            continue;
        }
        if ($name === 'message.assistant') {
            $evStreaming = !empty($ev['is_streaming']) || !empty($ev['streaming']) || !empty($ev['in_progress'])
                || !empty($p['is_streaming']) || !empty($p['streaming']) || !empty($p['in_progress']);
            $evStatus = strtolower(trim((string)($ev['status'] ?? $p['status'] ?? '')));
            if ($evStreaming || in_array($evStatus, ['streaming', 'in_progress', 'running', 'pending', 'generating', 'partial'], true)) {
                $streaming = true;
                $done = false;
            } elseif (!empty($ev['is_final']) || !empty($ev['final']) || !empty($ev['completed']) || !empty($p['is_final']) || !empty($p['final']) || !empty($p['completed']) || in_array($evStatus, ['completed', 'done', 'final', 'finished'], true)) {
                $done = true;
                $streaming = false;
            }
        }
    }
    return ['streaming' => $streaming, 'done' => $done];
}

function hatchIsRefusal(string $text): bool {
    $low = strtolower($text);
    static $markers = [
        'image tool is currently unavailable',
        'video tool is currently unavailable',
        'tool is currently unavailable',
        'no image was created',
        'no video was created',
        'could not generate',
        "couldn't generate",
        'cannot generate',
        "can't generate",
        'unable to generate',
        'failed to generate',
        'generation failed',
        'content policy',
        'safety guidelines',
        'against our policies',
        'not available in your',
        'not available for your account',
        'out of credits',
        'limit reached',
        '没生成成',
        '没生成成功',
        '未生成成功',
        '生成失败',
        '无法生成',
    ];
    foreach ($markers as $m) {
        if (str_contains($low, $m)) return true;
    }
    return false;
}

function hatchNormalizeSandboxPath(string $v): string {
    $s = trim($v);
    if (str_starts_with($s, 'sandbox://')) $s = substr($s, 10);
    $s = str_replace('\\', '/', $s);
    while (str_contains($s, '//')) $s = str_replace('//', '/', $s);
    return ltrim($s, '/');
}

function hatchSafeSandboxPath(string $v): string {
    $clean = hatchNormalizeSandboxPath($v);
    if ($clean === '' || str_contains($clean, '..')) {
        throw new MuseApiException('非法的沙箱媒体路径', 'transient');
    }
    return $clean;
}

function hatchExtractMedia(array $events): array {
    $found = [];
    $add = static function (array $ref) use (&$found): void {
        if ($ref['kind'] === '' || ($ref['path'] === '' && $ref['url'] === '')) return;
        $key = $ref['kind'] . '|' . $ref['path'] . '|' . $ref['url'];
        if (!isset($found[$key])) $found[$key] = $ref;
    };
    $fromNode = static function (array $node, string $kindHint): ?array {
        $path = (string)($node['path'] ?? $node['image_path'] ?? $node['video_path'] ?? '');
        $url = '';
        if (isset($node['variants']) && is_array($node['variants'])) {
            if (isset($node['variants']['original']) && is_string($node['variants']['original'])) {
                $url = $node['variants']['original'];
            } else {
                foreach ($node['variants'] as $v) {
                    if (is_array($v) && !empty($v['original']) && is_string($v['original'])) {
                        $url = $v['original'];
                        break;
                    }
                }
            }
        }
        if ($url === '' && isset($node['url']) && is_string($node['url'])) $url = $node['url'];
        $mime = (string)($node['mime'] ?? $node['mime_type'] ?? $node['mimeType'] ?? '');
        $kind = (string)($node['kind'] ?? '');
        if ($kind !== 'image' && $kind !== 'video') $kind = $kindHint;
        if ($kind !== 'image' && $kind !== 'video') {
            if (str_starts_with($mime, 'video/')) $kind = 'video';
            elseif (str_starts_with($mime, 'image/')) $kind = 'image';
        }
        if ($kind !== 'image' && $kind !== 'video') {
            $probe = strtolower(explode('?', $path !== '' ? $path : $url, 2)[0]);
            foreach (['.mp4' => 'video', '.webm' => 'video', '.mov' => 'video', '.m4v' => 'video', '.png' => 'image', '.jpg' => 'image', '.jpeg' => 'image', '.webp' => 'image', '.gif' => 'image'] as $ext => $k) {
                if (str_ends_with($probe, $ext)) { $kind = $k; break; }
            }
        }
        if (($kind !== 'image' && $kind !== 'video') || ($path === '' && $url === '')) return null;
        return [
            'kind' => $kind,
            'path' => $path !== '' ? hatchNormalizeSandboxPath($path) : '',
            'url' => $url,
            'mime' => $mime,
        ];
    };
    $walk = static function (mixed $node, string $kindHint) use (&$walk, $add, $fromNode): void {
        if (is_array($node)) {
            if (!array_is_list($node)) {
                $ref = $fromNode($node, $kindHint);
                if ($ref !== null) $add($ref);
                $k = (string)($node['kind'] ?? '');
                $nextHint = ($k === 'image' || $k === 'video') ? $k : $kindHint;
                foreach ($node as $key => $val) {
                    if (in_array((string)$key, ['path', 'image_path', 'video_path', 'url', 'variants', 'mime', 'mime_type', 'mimeType', 'label', 'byte_len'], true)) continue;
                    $walk($val, $nextHint);
                }
            } else {
                foreach ($node as $item) $walk($item, $kindHint);
            }
        } elseif (is_string($node) && str_contains($node, 'sandbox://')) {
            if (preg_match_all('~sandbox://[^\s)"\']+~', $node, $m)) {
                foreach ($m[0] as $match) {
                    $ref = $fromNode(['path' => $match], $kindHint);
                    if ($ref !== null) $add($ref);
                }
            }
        }
    };
    foreach ($events as $ev) {
        $hint = '';
        if (isset($ev['payload']) && is_array($ev['payload'])) {
            $k = (string)($ev['payload']['kind'] ?? '');
            if ($k === 'image' || $k === 'video') $hint = $k;
            $walk($ev['payload'], $hint);
        }
        if (isset($ev['resources']) && $ev['resources'] !== null) {
            $walk($ev['resources'], $hint);
        }
    }
    return array_values($found);
}

function hatchHeaderValue(array $headers, string $name): string {
    foreach ($headers as [$k, $v]) {
        if (strcasecmp((string)$k, $name) === 0) return (string)$v;
    }
    return '';
}

function hatchDetectMagicExt(string $filePath, string $expectKind): ?string {
    $fp = @fopen($filePath, 'rb');
    if ($fp === false) return null;
    $head = (string)fread($fp, 32);
    fclose($fp);
    $len = strlen($head);
    if ($len >= 8 && str_starts_with($head, "\x89PNG\r\n\x1a\n")) return $expectKind === 'image' ? 'png' : null;
    if ($len >= 3 && substr($head, 0, 3) === "\xff\xd8\xff") return $expectKind === 'image' ? 'jpg' : null;
    if ($len >= 12 && str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') return $expectKind === 'image' ? 'webp' : null;
    if ($len >= 12 && substr($head, 4, 4) === 'ftyp') {
        $brand = substr($head, 8, 4);
        if ($brand === 'avif' || $brand === 'avis') return null;
        return $expectKind === 'video' ? 'mp4' : null;
    }
    if ($len >= 4 && substr($head, 0, 4) === "\x1a\x45\xdf\xa3") return $expectKind === 'video' ? 'webm' : null;
    return null;
}

function hatchDownloadMediaRef(array &$account, HatchConn $conn, array $ref, int $jobId, string $expectKind): string {
    $tmp = mediaDir() . '/tmp_' . $jobId . '_' . bin2hex(random_bytes(4));
    if ($ref['path'] !== '') {
        $clean = hatchSafeSandboxPath($ref['path']);
        foreach (['/media/raw/' . $clean, '/fs/raw/' . $clean] as $rpcPath) {
            $fp = fopen($tmp, 'wb');
            if ($fp === false) throw new MuseApiException('无法写入本地媒体目录', 'transient');
            try {
                $res = $conn->rpc('GET', $rpcPath, null, 240, $fp);
            } catch (Throwable $e) {
                fclose($fp);
                @unlink($tmp);
                throw $e;
            }
            fclose($fp);
            if ($res['status'] >= 200 && $res['status'] < 300 && $res['written'] > 0) {
                $ext = hatchDetectMagicExt($tmp, $expectKind);
                if ($ext !== null) {
                    $finalName = 'job_' . $jobId . '.' . $ext;
                    if (!rename($tmp, localMediaFile($finalName))) {
                        @unlink($tmp);
                        throw new MuseApiException('保存本地媒体失败', 'transient');
                    }
                    return $finalName;
                }
            }
            @unlink($tmp);
            if ($res['status'] === 401 || $res['status'] === 403) {
                throw new MuseApiException('下载媒体认证失败 HTTP ' . $res['status'], 'auth');
            }
        }
    }
    if ($ref['url'] !== '' && (str_starts_with($ref['url'], 'http://') || str_starts_with($ref['url'], 'https://'))) {
        $base = rtrim((string)($account['base_url'] ?: 'https://muse.ai'), '/');
        $allowPrivate = urlOrigin($ref['url']) === urlOrigin($base);
        $validated = validateRemoteMediaUrl($ref['url'], $allowPrivate);
        return museDownloadMedia($account, $validated, $jobId, $expectKind);
    }
    throw new MuseApiException('未能下载上游生成的媒体文件', 'transient');
}

function hatchRunJob(array $account, array $job, ?string $sourceLocalPath = null): array {
    $kind = (string)$job['kind'];
    $wantMedia = $kind !== 'text';
    $timeoutSec = $kind === 'video' ? 540 : 240;
    $proxy = museResolveProxy($account, 'https://' . HATCH_DEFAULT_LB_HOST);

    $boot = hatchBootstrap($account);
    $conn = null;
    for ($dialTry = 1; $dialTry <= 3; $dialTry++) {
        try {
            $conn = new HatchConn($boot['ws_url'], $proxy);
            break;
        } catch (MuseApiException $e) {
            if ($e->kind === 'auth' || $dialTry === 3) throw $e;
            usleep(3000000);
            $boot = hatchBootstrap($account);
        }
    }
    try {
        $conn->register();
        $items = [];
        $hasRef = false;
        if ($sourceLocalPath && is_file($sourceLocalPath)) {
            $bytes = file_get_contents($sourceLocalPath);
            if ($bytes === false || $bytes === '') {
                throw new MuseApiException('上游参考图读取失败', 'fatal');
            }
            $mime = detectMimeFromBytes($bytes, 'image/png');
            $ext = extFromMime($mime, 'png');
            $items[] = [
                'type' => 'image',
                'mime_type' => $mime,
                'data_base64' => base64_encode($bytes),
                'filename' => 'reference.' . $ext,
            ];
            $hasRef = true;
        }
        $fullPrompt = hatchBuildPrompt($kind, (string)$job['prompt'], (string)($job['ratio'] ?? '16:9'), (int)($job['duration'] ?? 10), $hasRef);
        $items[] = ['type' => 'text', 'text' => $fullPrompt];
        $sessionId = bin2hex(random_bytes(16));

        $ack = $conn->rpc('POST', '/chat/stream', [
            'items' => $items,
            'message' => $fullPrompt,
            'node_id' => $conn->nodeId(),
            'capabilities' => ['chat_cancel', 'delta_stream', 'custom_reactions', 'custom_reactions_facebook_thumbs_up_v1'],
            'session_id' => $sessionId,
            'timezone' => 'UTC',
            'metadata' => ['thread_is_dictation_used' => false],
        ], 25);
        if ($ack['status'] >= 400) {
            throw new MuseApiException('提交对话失败 HTTP ' . $ack['status'], museClassifyHttpError($ack['status'], $ack['body']));
        }
        $ackJson = json_decode($ack['body'], true);
        $messageId = is_array($ackJson) ? (string)($ackJson['message_id'] ?? $ackJson['id'] ?? '') : '';

        $deadline = microtime(true) + $timeoutSec;
        $bestText = '';
        $bestMedia = [];
        $lastText = '';
        $textStableAt = 0.0;
        $mediaSig = '';
        $mediaStableAt = 0.0;

        $reconnectFails = 0;
        while (true) {
            if (microtime(true) >= $deadline) {
                throw new MuseApiException('上游生成超时' . ($bestText !== '' ? '（最后回复：' . mb_substr($bestText, 0, 120) . '）' : ''), 'transient');
            }
            if ($conn->isClosed()) {
                try {
                    $boot = hatchBootstrap($account);
                    $conn = new HatchConn($boot['ws_url'], $proxy);
                    $conn->register();
                    $reconnectFails = 0;
                } catch (MuseApiException $e) {
                    if ($e->kind === 'auth') throw $e;
                    $reconnectFails++;
                    if ($reconnectFails >= 5) {
                        throw new MuseApiException('轮询期间重连网关连续失败：' . $e->getMessage(), 'transient');
                    }
                    usleep(2000000);
                    continue;
                }
            }
            try {
                $hist = $conn->rpc('GET', '/chat/history', ['limit' => 120, 'session_id' => $sessionId], 20);
            } catch (MuseApiException $e) {
                if ($e->kind === 'auth') throw $e;
                $conn->close();
                usleep(800000);
                continue;
            }
            if ($hist['status'] >= 400) {
                if ($hist['status'] === 401 || $hist['status'] === 403) {
                    throw new MuseApiException('拉取历史认证失败 HTTP ' . $hist['status'], 'auth');
                }
                usleep(800000);
                continue;
            }
            $payload = json_decode($hist['body'], true);
            if (!is_array($payload)) {
                usleep(500000);
                continue;
            }
            $events = hatchHistoryEvents($payload);
            $userIdx = hatchFindUserIndex($events, $messageId, $fullPrompt);
            if ($userIdx < 0) {
                usleep(500000);
                continue;
            }
            $after = array_slice($events, $userIdx + 1);
            $currentText = hatchLatestAssistantText($after);
            $turnState = hatchAssistantTurnState($after, $payload);
            $media = $wantMedia ? hatchExtractMedia($after) : [];
            if ($currentText !== '') $bestText = $currentText;
            if ($media) $bestMedia = $media;

            if ($wantMedia && !$media && $currentText !== '' && hatchIsRefusal($currentText)) {
                $low = strtolower($currentText);
                $errKind = (str_contains($low, 'out of credits') || str_contains($low, 'limit reached')) ? 'rate_limit' : 'fatal';
                throw new MuseApiException('模型未生成媒体：' . mb_substr($currentText, 0, 200), $errKind);
            }

            $now = microtime(true);
            if ($currentText !== '') {
                if ($currentText === $lastText) {
                    if ($textStableAt === 0.0) $textStableAt = $now;
                } else {
                    $lastText = $currentText;
                    $textStableAt = $now;
                }
            }

            if ($wantMedia) {
                $matched = array_values(array_filter($media, static fn($m) => $m['kind'] === $kind));
                if ($matched) {
                    $sigParts = array_map(static fn($m) => $m['kind'] . '|' . $m['path'] . '|' . $m['url'], $matched);
                    sort($sigParts);
                    $sig = implode("\n", $sigParts);
                    if ($sig !== $mediaSig) {
                        $mediaSig = $sig;
                        $mediaStableAt = $now;
                    }
                    $mediaStable = $mediaStableAt > 0.0 && ($now - $mediaStableAt) >= 4.0;
                    $textStable = $textStableAt > 0.0 && ($now - $textStableAt) >= 2.0;
                    if ($mediaStable || $textStable) {
                        $lastErr = null;
                        foreach ($matched as $ref) {
                            try {
                                $local = hatchDownloadMediaRef($account, $conn, $ref, (int)$job['id'], $kind);
                                return ['state' => 'done', 'media_url' => '/v1/media/' . $local, 'local_media' => $local];
                            } catch (MuseApiException $e) {
                                $lastErr = $e;
                                if ($e->kind === 'auth') throw $e;
                            }
                        }
                        if ($lastErr !== null) throw $lastErr;
                    }
                } else {
                    $mediaSig = '';
                    $mediaStableAt = 0.0;
                    $bestMatched = array_values(array_filter($bestMedia, static fn($m) => $m['kind'] === $kind));
                    if ($bestMatched) {
                        foreach ($bestMatched as $ref) {
                            try {
                                $local = hatchDownloadMediaRef($account, $conn, $ref, (int)$job['id'], $kind);
                                return ['state' => 'done', 'media_url' => '/v1/media/' . $local, 'local_media' => $local];
                            } catch (MuseApiException $e) {
                                if ($e->kind === 'auth') throw $e;
                            }
                        }
                    }
                    if ($textStableAt > 0.0 && ($now - $textStableAt) >= 120.0) {
                        throw new MuseApiException('模型未生成媒体，仅返回文本：' . mb_substr($bestText, 0, 200), 'fatal');
                    }
                }
            } elseif ($textStableAt > 0.0 && !$turnState['streaming']) {
                $isPreamble = hatchIsPendingPreamble($bestText);
                $charLen = function_exists('mb_strlen') ? mb_strlen($bestText, 'UTF-8') : strlen($bestText);
                $waitSec = $isPreamble ? 60.0 : ($turnState['done'] ? 1.5 : ($charLen < 80 ? 18.0 : 10.0));
                if (($now - $textStableAt) >= $waitSec) {
                    if (strlen($bestText) > 64000) $bestText = mb_substr($bestText, 0, 60000);
                    return ['state' => 'done', 'media_url' => $bestText, 'local_media' => ''];
                }
            }

            usleep(500000);
        }
    } finally {
        $conn->close();
    }
}
