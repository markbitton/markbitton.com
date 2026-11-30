<?php
// Web Push (RFC 8030/8291/8292) with nothing but PHP's openssl and curl:
// VAPID keys, aes128gcm payload encryption and an ES256-signed JWT.

function gt_b64u($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function gt_b64u_dec($s) { return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }

// A raw uncompressed P-256 point (65 bytes) as a PEM public key.
function gt_p256_pem($raw) {
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}
function gt_p256_raw($key) {
    $d = openssl_pkey_get_details($key);
    return "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
}
function gt_p256_new() {
    $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if (!$k) throw new GtError('This server\'s OpenSSL can\'t make P-256 keys, so push notifications can\'t work.', 500);
    return $k;
}

// The app's VAPID key pair, made once and kept in the data folder.
function gt_vapid() {
    static $v = null;
    if ($v) return $v;
    $f = gt_dir() . '/vapid.json';
    $d = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    if (!is_array($d) || empty($d['private_pem'])) {
        $k = gt_p256_new();
        openssl_pkey_export($k, $pem);
        $d = ['private_pem' => $pem, 'public' => gt_b64u(gt_p256_raw($k)), 'created' => date('c')];
        $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, json_encode($d), LOCK_EX);
        @chmod($tmp, 0600);
        rename($tmp, $f);
    }
    return $v = $d;
}

// ECDSA signatures come out of openssl as DER; JWTs want raw r||s.
function gt_der_to_raw($der) {
    $pos = 2;
    if (ord($der[1]) & 0x80) $pos += ord($der[1]) & 0x7f;
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $pos++; // 0x02
        $len = ord($der[$pos++]);
        $int = substr($der, $pos, $len);
        $pos += $len;
        $out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
    }
    return $out;
}

function gt_vapid_header($endpoint) {
    $v = gt_vapid();
    $p = parse_url($endpoint);
    $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    $h = gt_b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $c = gt_b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => GT_PUSH_CONTACT]));
    openssl_sign("$h.$c", $sig, $v['private_pem'], OPENSSL_ALGO_SHA256);
    return 'vapid t=' . "$h.$c." . gt_b64u(gt_der_to_raw($sig)) . ', k=' . $v['public'];
}

// RFC 8291 encryption: returns the aes128gcm body.
function gt_push_encrypt($payload, $p256dhB64, $authB64, $salt = null, $serverKey = null) {
    $uaPub = gt_b64u_dec($p256dhB64);
    $auth = gt_b64u_dec($authB64);
    if (strlen($uaPub) !== 65 || strlen($auth) !== 16) throw new GtError('Bad push subscription keys.');
    $as = $serverKey ?: gt_p256_new();
    $asPub = gt_p256_raw($as);
    $shared = openssl_pkey_derive(openssl_pkey_get_public(gt_p256_pem($uaPub)), $as, 32);
    if ($shared === false) throw new GtError('Push key exchange failed.');
    $shared = str_pad($shared, 32, "\0", STR_PAD_LEFT);
    $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPub . $asPub, $auth);
    $salt = $salt ?? random_bytes(16);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    return $salt . pack('N', 4096) . chr(65) . $asPub . $ct . $tag;
}

// Send one push. Returns [http status, error text].
function gt_push_send($sub, $payload, $ttl = 6 * 3600) {
    if (defined('GT_PUSH_LOG')) {
        file_put_contents(GT_PUSH_LOG, json_encode(['endpoint' => $sub['endpoint'], 'payload' => json_decode($payload, true)]) . "\n", FILE_APPEND);
        return [201, ''];
    }
    $body = gt_push_encrypt($payload, $sub['p256dh'], $sub['auth']);
    $ch = curl_init($sub['endpoint']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => [
            'Authorization: ' . gt_vapid_header($sub['endpoint']),
            'Content-Type: application/octet-stream',
            'Content-Encoding: aes128gcm',
            'TTL: ' . (int)$ttl,
            'Urgency: high',
            'Topic: checkin',
        ],
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = $resp === false ? curl_error($ch) : ($code >= 300 ? substr((string)$resp, 0, 300) : '');
    curl_close($ch);
    return [$code, $err];
}

// Push to every device a person has turned notifications on for.
function gt_push_user($uid, $payload) {
    // Big picture in the notification: the person's own app icon (Nathan or Lara).
    if (!isset($payload['icon'])) $payload['icon'] = gt_val('SELECT gender FROM users WHERE id = ?', [$uid]) === 'female' ? 'icons/f/icon-192.png' : 'icons/icon-192.png';
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ok = 0;
    foreach (gt_all('SELECT * FROM push_subs WHERE user_id = ?', [$uid]) as $s) {
        try {
            [$code, $err] = gt_push_send($s, $json);
        } catch (Throwable $e) {
            $code = 0; $err = $e->getMessage();
        }
        if ($code >= 200 && $code < 300) {
            $ok++;
            gt_exec('UPDATE push_subs SET last_ok = ?, fails = 0, last_error = NULL WHERE id = ?', [date('c'), $s['id']]);
        } elseif ($code === 404 || $code === 410) {
            gt_exec('DELETE FROM push_subs WHERE id = ?', [$s['id']]); // the phone unsubscribed
        } else {
            gt_exec('UPDATE push_subs SET fails = fails + 1, last_error = ? WHERE id = ?', ["HTTP $code $err", $s['id']]);
            if ((int)$s['fails'] >= 20) gt_exec('DELETE FROM push_subs WHERE id = ?', [$s['id']]);
        }
    }
    return $ok;
}
