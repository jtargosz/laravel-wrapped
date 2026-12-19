<?php

/*
 * What Wrapped knows about cryptography and quantum computers.
 *
 * Sources, checked on 15.12.2026:
 * - FIPS 203 (ML-KEM), FIPS 204 (ML-DSA), FIPS 205 (SLH-DSA), August 2024.
 * - NIST IR 8547, "Transition to Post-Quantum Cryptography Standards",
 *   final, October 2026 (the 2024 draft is withdrawn). Tables 2 and 4:
 *   RSA, ECDSA, EdDSA, DH, ECDH and MQV are deprecated after 2030 and
 *   disallowed after 2035 at every approved strength. Table 6: AES-128 is
 *   security category 1, AES-256 category 5.
 * - CNSA 2.0 (NSA): AES-256, ML-KEM-1024 and ML-DSA-87; new national
 *   security systems comply from 1 January 2027.
 * - OpenSSL 3.5.0 (8 April 2025), NEWS.md: the default TLS key shares offer
 *   X25519MLKEM768 and X25519.
 */
return [
    'verified_at' => '2026-12-15',

    'deprecated_after' => 2030,
    'disallowed_after' => 2035,
    'openssl_hybrid_tls' => '3.5.0',

    'references' => [
        'fips203' => 'https://csrc.nist.gov/pubs/fips/203/final',
        'fips204' => 'https://csrc.nist.gov/pubs/fips/204/final',
        'fips205' => 'https://csrc.nist.gov/pubs/fips/205/final',
        'nistir8547' => 'https://csrc.nist.gov/pubs/ir/8547/final',
        'cnsa2' => 'https://www.nsa.gov/Resources/CNSA-Suite/',
        'openssl35' => 'https://github.com/openssl/openssl/blob/openssl-3.5.0/NEWS.md',
    ],

    /*
     * Composer packages that sign or exchange keys with RSA or elliptic
     * curves. The algorithm a project picks may differ; the package is a
     * place to look at.
     */
    'packages' => [
        'laravel/passport' => ['name' => 'Passport', 'uses' => 'RSA', 'short' => 'RSA'],
        'league/oauth2-server' => ['name' => 'OAuth2 server', 'uses' => 'RSA', 'short' => 'RSA'],
        'lcobucci/jwt' => ['name' => 'lcobucci/jwt', 'uses' => 'RSA or ECDSA, when not HMAC', 'short' => 'RSA/ECDSA'],
        'firebase/php-jwt' => ['name' => 'firebase/php-jwt', 'uses' => 'RSA or ECDSA, when not HMAC', 'short' => 'RSA/ECDSA'],
        'tymon/jwt-auth' => ['name' => 'jwt-auth', 'uses' => 'RSA or ECDSA, when not HMAC', 'short' => 'RSA/ECDSA'],
        'php-open-source-saver/jwt-auth' => ['name' => 'jwt-auth', 'uses' => 'RSA or ECDSA, when not HMAC', 'short' => 'RSA/ECDSA'],
        'phpseclib/phpseclib' => ['name' => 'phpseclib', 'uses' => 'RSA, DH and EC', 'short' => 'RSA'],
        'web-auth/webauthn-lib' => ['name' => 'WebAuthn', 'uses' => 'ECDSA and EdDSA (passkeys)', 'short' => 'ECDSA'],
        'laragear/webauthn' => ['name' => 'WebAuthn', 'uses' => 'ECDSA and EdDSA (passkeys)', 'short' => 'ECDSA'],
        'asbiin/laravel-webauthn' => ['name' => 'WebAuthn', 'uses' => 'ECDSA and EdDSA (passkeys)', 'short' => 'ECDSA'],
        'spatie/laravel-passkeys' => ['name' => 'Passkeys', 'uses' => 'ECDSA and EdDSA (passkeys)', 'short' => 'ECDSA'],
    ],

    /* JWT algorithms that are HMAC (symmetric) and need no migration. */
    'jwt_symmetric' => ['HS256', 'HS384', 'HS512'],
];
