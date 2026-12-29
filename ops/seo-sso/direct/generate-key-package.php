<?php
// Offline provisioning only. No key material emitted to stdout.
if (PHP_SAPI !== 'cli' || $argc !== 2 || ! function_exists('sodium_crypto_sign_keypair')) {
    exit(2);
}
$dir = $argv[1];
if (file_exists($dir) || ! mkdir($dir, 0700)) {
    exit(3);
}
umask(0077);
foreach (['ticket', 'control'] as $name) {
    $pair = sodium_crypto_sign_keypair();
    $secret = sodium_crypto_sign_secretkey($pair);
    $public = sodium_crypto_sign_publickey($pair);
    // RFC 8410 Ed25519 SubjectPublicKeyInfo DER prefix.
    $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin('302a300506032b6570032100').$public), 64, "\n")."-----END PUBLIC KEY-----\n";
    if (file_put_contents($dir.'/'.$name.'.secret.hex', bin2hex($secret), LOCK_EX) !== 128
        || file_put_contents($dir.'/'.$name.'.public.pem', $pem, LOCK_EX) !== strlen($pem)) {
        exit(4);
    }
    sodium_memzero($secret);
}
if (file_put_contents($dir.'/control.bearer.hex', bin2hex(random_bytes(32)), LOCK_EX) !== 64) {
    exit(4);
}
echo "Generated separate keys; keep *.secret.hex on ERP, transfer only public PEMs + control bearer securely to 007.\n";
