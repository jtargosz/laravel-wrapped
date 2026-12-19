<?php

namespace Jtargosz\Wrapped\Crypto\Checks;

use Jtargosz\Wrapped\Code\Ast;
use Jtargosz\Wrapped\Code\Checks\CodeCheck;
use Jtargosz\Wrapped\Code\CodeIndex;
use Jtargosz\Wrapped\Code\ScansPhp;
use PhpParser\Node;
use PhpParser\Node\Scalar\String_;

/**
 * openssl_encrypt() and openssl_decrypt() with a cipher written in the
 * code. Only literal names are judged: a variable may hold anything.
 *
 * One class for two ids: "crypto-weak-cipher" (ECB, DES, 3DES, RC4,
 * Blowfish, RC2, CAST5, and mcrypt) and "crypto-aes128" (AES-128, safe
 * today, below CNSA 2.0).
 */
final class CipherCalls implements CodeCheck
{
    use ScansPhp;

    public const WEAK = 'crypto-weak-cipher';

    public const AES128 = 'crypto-aes128';

    private const WEAK_CIPHER = '/^(?:des(?:-|$)|des3|des-ede|rc4|rc2|bf(?:-|$)|blowfish|cast5|idea|seed)|-ecb$/i';

    private const FUNCTIONS = ['openssl_encrypt', 'openssl_decrypt'];

    public function __construct(private string $kind = self::WEAK) {}

    public function id(): string
    {
        return $this->kind;
    }

    public function label(): string
    {
        return $this->kind === self::WEAK ? 'weak cipher' : 'AES-128 cipher';
    }

    public function severity(): string
    {
        return $this->kind === self::WEAK ? 'high' : 'low';
    }

    public function why(): string
    {
        return $this->kind === self::WEAK
            ? 'This cipher or mode is broken or has no integrity check, so stored data can be read or changed.'
            : 'AES-128 keeps only 64 bits of security against a quantum computer (Grover); CNSA 2.0 asks for AES-256.';
    }

    public function needle(): string
    {
        return '/openssl_/i';
    }

    public function fixSteps(): array
    {
        return $this->kind === self::WEAK
            ? ['Encrypt with Crypt::encryptString() (AES-256-CBC with a MAC) instead, and re-encrypt the data stored with the old cipher.']
            : ['Use AES-256 (for example aes-256-gcm), as CNSA 2.0 asks; data encrypted with AES-128 has to be decrypted and encrypted again.'];
    }

    public function scan(CodeIndex $code): array
    {
        return $this->scanPhp($code, function (Node $node): ?string {
            $function = Ast::functionName($node);

            if ($function !== null && str_starts_with($function, 'mcrypt_')) {
                return $this->kind === self::WEAK ? sprintf('%s() uses the removed mcrypt extension.', $function) : null;
            }

            if ($function === null || ! in_array($function, self::FUNCTIONS, true)) {
                return null;
            }

            $cipher = Ast::argument($node, 1);

            if (! $cipher instanceof String_) {
                return null;
            }

            $name = strtolower(trim($cipher->value));

            if ($this->kind === self::WEAK && preg_match(self::WEAK_CIPHER, $name) === 1) {
                return sprintf('%s() uses %s.', $function, $name);
            }

            if ($this->kind === self::AES128 && preg_match('/^aes-?128/', $name) === 1 && ! str_ends_with($name, '-ecb')) {
                return sprintf('%s() uses %s.', $function, $name);
            }

            return null;
        });
    }
}
