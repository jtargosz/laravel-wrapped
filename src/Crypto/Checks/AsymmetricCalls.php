<?php

namespace Jtargosz\Wrapped\Crypto\Checks;

use Jtargosz\Wrapped\Code\Ast;
use Jtargosz\Wrapped\Code\Checks\CodeCheck;
use Jtargosz\Wrapped\Code\CodeIndex;
use Jtargosz\Wrapped\Code\ScansPhp;
use PhpParser\Node;

/**
 * Calls that sign, seal or exchange keys with RSA or elliptic curves:
 * the code to put in a post-quantum migration inventory. This is not a
 * risk today; it is what NIST IR 8547 deprecates after 2030.
 */
final class AsymmetricCalls implements CodeCheck
{
    use ScansPhp;

    private const FUNCTIONS = [
        'openssl_sign' => 'signs with RSA or ECDSA',
        'openssl_verify' => 'checks an RSA or ECDSA signature',
        'openssl_pkey_new' => 'makes an RSA or EC key',
        'openssl_seal' => 'encrypts a key with RSA',
        'openssl_open' => 'decrypts a key with RSA',
        'openssl_public_encrypt' => 'encrypts with RSA',
        'openssl_private_decrypt' => 'decrypts with RSA',
        'openssl_private_encrypt' => 'signs with RSA',
        'openssl_public_decrypt' => 'checks an RSA signature',
        'openssl_dh_compute_key' => 'exchanges a key with Diffie-Hellman',
        'openssl_pkey_derive' => 'exchanges a key with DH or ECDH',
    ];

    /** sodium_crypto_sign_* is Ed25519, box_* and kx_* are X25519. */
    private const SODIUM_PREFIXES = [
        'sodium_crypto_sign' => 'signs with Ed25519',
        'sodium_crypto_box' => 'exchanges a key with X25519',
        'sodium_crypto_kx' => 'exchanges a key with X25519',
        'sodium_crypto_scalarmult' => 'exchanges a key with X25519',
    ];

    public function id(): string
    {
        return 'crypto-asymmetric';
    }

    public function label(): string
    {
        return 'RSA or elliptic-curve call';
    }

    public function severity(): string
    {
        return 'low';
    }

    public function why(): string
    {
        return 'RSA and elliptic-curve keys can be broken by a quantum computer; NIST IR 8547 deprecates them after 2030 and disallows them after 2035.';
    }

    public function needle(): string
    {
        return '/openssl_|sodium_/i';
    }

    public function fixSteps(): array
    {
        return [
            'Add it to the post-quantum migration inventory, and plan ML-KEM (FIPS 203) or ML-DSA (FIPS 204) once your libraries support them, before 2030.',
        ];
    }

    public function scan(CodeIndex $code): array
    {
        return $this->scanPhp($code, static function (Node $node): ?string {
            $function = Ast::functionName($node);

            if ($function === null) {
                return null;
            }

            if (isset(self::FUNCTIONS[$function])) {
                return sprintf('%s() %s.', $function, self::FUNCTIONS[$function]);
            }

            foreach (self::SODIUM_PREFIXES as $prefix => $what) {
                // sodium_crypto_secretbox is symmetric (XSalsa20) and stays.
                if (str_starts_with($function, $prefix) && ! str_starts_with($function, 'sodium_crypto_secretbox')) {
                    return sprintf('%s() %s.', $function, $what);
                }
            }

            return null;
        });
    }
}
