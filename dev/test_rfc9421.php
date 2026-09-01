<?php
declare(strict_types=1);

require __DIR__ . '/../Lib/SignatureException.php';
require __DIR__ . '/../Lib/Rfc9421.php';

use Ucp\Agent\Lib\Rfc9421;
use Ucp\Agent\Lib\SignatureException;

$fails = 0;
function check(bool $ok, string $name): void
{
    global $fails;
    echo ($ok ? "PASS" : "FAIL") . "  $name\n";
    if (!$ok) $fails++;
}
function expect_reason(callable $fn, string $reason, string $name): void
{
    try {
        $fn();
        check(false, "$name (no exception thrown)");
    } catch (SignatureException $e) {
        check($e->reason === $reason, "$name (got: {$e->reason})");
    }
}

// --- key setup -------------------------------------------------------------
$ecKey = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
$ecJwk = Rfc9421::ecPemToJwk($ecKey, 'platform-2026');
$ecPriv = ['kty' => 'EC', 'crv' => 'P-256', 'openssl_key' => $ecKey];

$edPair = sodium_crypto_sign_keypair();
$edJwk = ['kid' => 'ed-key-1', 'kty' => 'OKP', 'crv' => 'Ed25519',
    'x' => Rfc9421::b64urlEncode(sodium_crypto_sign_publickey($edPair))];
$edPriv = ['kty' => 'OKP', 'ed25519_secret' => sodium_crypto_sign_secretkey($edPair)];

$keySet = [$ecJwk, $edJwk];

// --- the spec's example request shape ---------------------------------------
$body = '{"line_items":[{"item":{"id":"item_123"},"quantity":2}]}';
$req = [
    'method' => 'POST', 'authority' => 'merchant.example.com', 'path' => '/checkout-sessions',
    'body' => $body,
    'headers' => [
        'content-type' => 'application/json',
        'ucp-agent' => 'profile="https://platform.example/.well-known/ucp"',
        'idempotency-key' => '550e8400-e29b-41d4-a716-446655440000',
    ],
];
$signed = fn(array $r, array $priv, string $kid) => (function (array $r) use ($priv, $kid) {
    foreach (Rfc9421::signRestRequest($r, $priv, $kid) as $h => $v) $r['headers'][strtolower($h)] = $v;
    return $r;
})($r);

// 1. ES256 round trip
$r = $signed($req, $ecPriv, 'platform-2026');
Rfc9421::verifyRestRequest($r, $keySet);
check(true, 'ES256 sign -> verify (POST, body, ucp-agent, idempotency-key)');
check(str_contains($r['headers']['signature-input'],
    '("@method" "@authority" "@path" "ucp-agent" "idempotency-key" "content-digest" "content-type")'),
    'covered components match spec example');
check(!str_contains($r['headers']['signature-input'], 'alg='), 'no alg param (spec)');
preg_match('/sig1=:([^:]+):/', $r['headers']['signature'], $m);
check(strlen(base64_decode($m[1])) === 64, 'ES256 signature is 64-byte raw r||s, not DER');

// 2. Ed25519 round trip
$r = $signed($req, $edPriv, 'ed-key-1');
Rfc9421::verifyRestRequest($r, $keySet);
check(true, 'Ed25519 sign -> verify');

// 3. GET without body: minimal components
$get = ['method' => 'GET', 'authority' => 'merchant.example.com',
    'path' => '/checkout-sessions/chk_123', 'headers' => []];
$g = $signed($get, $ecPriv, 'platform-2026');
Rfc9421::verifyRestRequest($g, $keySet);
check(str_contains($g['headers']['signature-input'], '("@method" "@authority" "@path")'),
    'GET signs minimal component set');

// 4. Query coverage enforced
$q = $signed($get + ['query' => 'limit=10'], $ecPriv, 'platform-2026');
Rfc9421::verifyRestRequest($q, $keySet);
check(true, '@query covered and verifies when query present');
$qTamper = $q; $qTamper['query'] = 'limit=9999';
expect_reason(fn() => Rfc9421::verifyRestRequest($qTamper, $keySet), 'signature_invalid', 'tampered query rejected');

// 5. Tamper cases
$t = $signed($req, $ecPriv, 'platform-2026');
$t['body'] = '{"line_items":[{"item":{"id":"item_123"},"quantity":9}]}';
expect_reason(fn() => Rfc9421::verifyRestRequest($t, $keySet), 'digest_mismatch', 'tampered body rejected');

$t = $signed($req, $ecPriv, 'platform-2026');
$t['path'] = '/orders/ord_1';
expect_reason(fn() => Rfc9421::verifyRestRequest($t, $keySet), 'signature_invalid', 'replay to different path rejected');

$t = $signed($req, $ecPriv, 'platform-2026');
$t['method'] = 'PUT';
expect_reason(fn() => Rfc9421::verifyRestRequest($t, $keySet), 'signature_invalid', 'method confusion rejected');

$t = $signed($req, $ecPriv, 'platform-2026');
$t['authority'] = 'evil.example.com';
expect_reason(fn() => Rfc9421::verifyRestRequest($t, $keySet), 'signature_invalid', 'cross-host relay rejected');

$t = $signed($req, $ecPriv, 'platform-2026');
$t['headers']['idempotency-key'] = 'attacker-key';
expect_reason(fn() => Rfc9421::verifyRestRequest($t, $keySet), 'signature_invalid', 'idempotency-key swap rejected');

// 6. Coverage gate: signature that omits a carried header is treated as unsigned
$minimal = $req;
unset($minimal['headers']['idempotency-key']);           // sign without it...
$t = $signed($minimal, $ecPriv, 'platform-2026');
$t['headers']['idempotency-key'] = 'smuggled';           // ...then attach it unsigned
expect_reason(fn() => Rfc9421::verifyRestRequest($t, $keySet), 'coverage_insufficient',
    'unsigned Idempotency-Key header fails coverage');

// 7. Key-set rules
$t = $signed($req, $ecPriv, 'platform-2026');
expect_reason(fn() => Rfc9421::verifyRestRequest($t, [$edJwk]), 'key_not_found', 'unknown kid -> key_not_found');
// Unsupported key types in the set are skipped, not fatal (open vocabulary)
$weird = ['kid' => 'rsa-1', 'kty' => 'RSA', 'n' => 'xxx', 'e' => 'AQAB'];
Rfc9421::verifyRestRequest($t, [$weird, $ecJwk]);
check(true, 'unsupported key in set skipped, set not rejected');
expect_reason(fn() => Rfc9421::verifyRestRequest($t, [['kid' => 'platform-2026', 'kty' => 'RSA', 'n' => 'x', 'e' => 'AQAB']]),
    'algorithm_unsupported', 'matching kid with unsupported kty -> algorithm_unsupported');
// enc-use key with same kid must be skipped
$encClone = $ecJwk; $encClone['use'] = 'enc';
expect_reason(fn() => Rfc9421::verifyRestRequest($t, [$encClone]), 'algorithm_unsupported',
    'use:"enc" key not used for verification');
// JWK without optional alg/use verifies (spec: MUST NOT reject)
check(!isset($ecJwk['alg']) && !isset($ecJwk['use']), 'test JWK omits optional alg/use');

// 8. DER signature on the wire must be rejected (wrong encoding, wrong length)
$t = $signed($req, $ecPriv, 'platform-2026');
[$label, $components, $params, ] = Rfc9421::parseSignatureInput($t['headers']['signature-input']);
$base = Rfc9421::signatureBase($components, $t, $t['headers'], $params);
openssl_sign($base, $der, $ecKey, OPENSSL_ALGO_SHA256);
$t['headers']['signature'] = 'sig1=:' . base64_encode($der) . ':';
expect_reason(fn() => Rfc9421::verifyRestRequest($t, $keySet), 'signature_invalid',
    'DER-encoded ECDSA signature rejected (must be raw r||s)');

// 9. Response signing round trip + tamper
$respBody = '{"id":"chk_123","status":"ready_for_complete"}';
$rh = Rfc9421::signRestResponse(201, $respBody, 'application/json', $ecPriv, 'merchant-2026');
$lower = array_change_key_case($rh, CASE_LOWER);
$lower['content-type'] = 'application/json';
$merchantKeys = [Rfc9421::ecPemToJwk($ecKey, 'merchant-2026')];
Rfc9421::verifyRestResponse(201, $respBody, $lower, $merchantKeys);
check(true, 'response @status sign -> verify');
expect_reason(fn() => Rfc9421::verifyRestResponse(200, $respBody, $lower, $merchantKeys),
    'signature_invalid', 'tampered status rejected');

// 10. Cross-check DER<->P1363 against openssl CLI (independent implementation)
$tmp = sys_get_temp_dir() . '/ucp-spike-' . getmypid();
@mkdir($tmp);
openssl_pkey_export($ecKey, $pem);
file_put_contents("$tmp/key.pem", $pem);
file_put_contents("$tmp/msg.bin", $base);
// openssl signs -> DER; our converter -> P1363 -> back to DER; openssl verifies
$derCli = shell_exec("openssl dgst -sha256 -sign $tmp/key.pem $tmp/msg.bin | base64");
$p1363 = Rfc9421::ecdsaDerToP1363(base64_decode(trim($derCli)), 32);
check(strlen($p1363) === 64, 'openssl-CLI DER converts to 64-byte r||s');
file_put_contents("$tmp/sig.der", Rfc9421::ecdsaP1363ToDer($p1363, 32));
$pubPem = openssl_pkey_get_details($ecKey)['key'];
file_put_contents("$tmp/pub.pem", $pubPem);
$out = shell_exec("openssl dgst -sha256 -verify $tmp/pub.pem -signature $tmp/sig.der $tmp/msg.bin 2>&1");
check(trim((string)$out) === 'Verified OK', 'round-tripped signature verified by openssl CLI');
// and our PHP verifier accepts the CLI-produced signature
check(Rfc9421::verifyBase($base, $p1363, $ecJwk), 'PHP verifier accepts openssl-CLI signature');
array_map('unlink', glob("$tmp/*")); @rmdir($tmp);

// 11. Content-Digest matches RFC 9530 shape
check(preg_match('/^sha-256=:[A-Za-z0-9+\/]+=*:$/', Rfc9421::contentDigest('{}')) === 1,
    'Content-Digest is RFC 9530 sha-256 dictionary form');

// 12. Signature base format spot-check (RFC 9421 §2.5 line format)
$b = Rfc9421::signatureBase(['@method', '@path'], ['method' => 'post', 'path' => '/x'], [], ';keyid="k"');
check($b === "\"@method\": POST\n\"@path\": /x\n\"@signature-params\": (\"@method\" \"@path\");keyid=\"k\"",
    'signature base line format and @signature-params trailer');

// 13. Interop: verify a signature produced by the RFC 9421 authors (§4.3 example,
// test-key-ecc-p256 from B.1.3). Validates base construction + P1363 decoding
// against an independent implementation's output. (Base built directly since the
// RFC example omits @query, which UCP's coverage rules would require.)
$rfcJwk = ['kty' => 'EC', 'crv' => 'P-256', 'kid' => 'test-key-ecc-p256',
    'x' => 'qIVYZVLCrPZHGHjP17CTW0_-D9Lfw0EkjqF7xB4FivA',
    'y' => 'Mc4nN9LTDOBhfoUeg8Ye9WedFRhnZXZJA12Qp0zZ6F0'];
$rfcBase = Rfc9421::signatureBase(
    ['@method', '@authority', '@path', 'content-digest', 'content-type', 'content-length'],
    ['method' => 'POST', 'authority' => 'example.com', 'path' => '/foo'],
    [
        'content-digest' => 'sha-512=:WZDPaVn/7XgHaAy8pmojAkGWoRx2UFChF41A2svX+TaPm+AbwAgBWnrIiYllu7BNNyealdVLvRwEmTHWXvJwew==:',
        'content-type' => 'application/json',
        'content-length' => '18',
    ],
    ';created=1618884475;keyid="test-key-ecc-p256"'
);
$rfcSig = base64_decode('X5spyd6CFnAG5QnDyHfqoSNICd+BUP4LYMz2Q0JXlb//4Ijpzp+kve2w4NIyqeAuM7jTDX+sNalzA8ESSaHD3A==');
check(Rfc9421::verifyBase($rfcBase, $rfcSig, $rfcJwk), 'RFC 9421 authors\' ECDSA test vector verifies');

echo $fails === 0 ? "\nALL PASS\n" : "\n$fails FAILURES\n";
exit($fails === 0 ? 0 : 1);
