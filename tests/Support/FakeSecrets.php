<?php

namespace Jtargosz\Wrapped\Tests\Support;

/**
 * Fake secrets, put together when a test runs. None is written whole in
 * the source, so GitHub push protection and secret scanners do not stop
 * a push of this repository. Each one is random-looking (so it passes the
 * entropy checks) and the same on every run.
 */
final class FakeSecrets
{
    private const ALNUM = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    public static function chars(string $alphabet, int $length, string $seed): string
    {
        $out = '';
        $counter = 0;

        while (strlen($out) < $length) {
            foreach (str_split(hash('sha256', $seed.'#'.$counter++, true)) as $byte) {
                $out .= $alphabet[ord($byte) % strlen($alphabet)];
            }
        }

        return substr($out, 0, $length);
    }

    public static function alnum(int $length, string $seed): string
    {
        return self::chars(self::ALNUM, $length, $seed);
    }

    public static function hex(int $length, string $seed): string
    {
        return self::chars('0123456789abcdef', $length, $seed);
    }

    public static function digits(int $length, string $seed): string
    {
        return self::chars('123456789', 1, $seed).self::chars('0123456789', $length - 1, $seed.'d');
    }

    /**
     * @return array<string, string> rule => a value it must find
     */
    public static function all(): array
    {
        $word = static fn (int $length, string $seed): string => self::chars(self::ALNUM.'_', $length, $seed);
        $dash = static fn (int $length, string $seed): string => self::chars(self::ALNUM.'_-', $length, $seed);

        return [
            'aws-access-token' => 'AK'.'IA'.self::chars('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', 16, 'aws'),
            'github-pat' => 'gh'.'p_'.self::alnum(36, 'ghp'),
            'github-fine-grained-pat' => 'github'.'_pat_'.$word(82, 'fine'),
            'github-oauth' => 'gh'.'o_'.self::alnum(36, 'gho'),
            'github-app-token' => 'gh'.'s_'.self::alnum(36, 'ghs'),
            'github-refresh-token' => 'gh'.'r_'.self::alnum(36, 'ghr'),
            'gitlab-pat' => 'gl'.'pat-'.$dash(20, 'glpat'),
            'gitlab-ptt' => 'gl'.'ptt-'.self::hex(40, 'glptt'),
            'gitlab-rrt' => 'GR13'.'48941'.$dash(20, 'rrt'),
            'stripe-live-key' => 'sk'.'_live_'.self::alnum(24, 'stripe'),
            'slack-bot-token' => 'xo'.'xb-'.self::digits(12, 'b1').'-'.self::digits(12, 'b2').'-'.self::alnum(24, 'b3'),
            'slack-user-token' => 'xo'.'xp-'.self::digits(11, 'u1').'-'.self::digits(11, 'u2').'-'.self::digits(11, 'u3').'-'.self::hex(32, 'u4'),
            'slack-app-token' => 'xa'.'pp-1-A'.self::chars('ABCDEFGHJKLMNPQRSTUVWXYZ0123456789', 10, 'a1').'-'.self::digits(13, 'a2').'-'.self::hex(64, 'a3'),
            'slack-webhook-url' => 'https://hooks.'.'slack.com/services/T'.self::chars('ABCDEFGHJKLMNPQRSTUVWXYZ123456789', 8, 'w1').'/B'.self::chars('ABCDEFGHJKLMNPQRSTUVWXYZ123456789', 10, 'w2').'/'.self::alnum(24, 'w3'),
            'openai-api-key' => 'sk-'.'proj-'.$dash(74, 'oa1').'T3Blb'.'kFJ'.$dash(74, 'oa2'),
            'anthropic-api-key' => 'sk-'.'ant-api03-'.$dash(93, 'ant').'AA',
            'gcp-api-key' => 'AI'.'za'.$dash(35, 'gcp'),
            'sendgrid-api-token' => 'SG'.'.'.$dash(22, 'sg1').'.'.$dash(43, 'sg2'),
            'twilio-api-key' => 'S'.'K'.self::hex(32, 'twilio'),
            'npm-access-token' => 'np'.'m_'.self::chars('abcdefghijklmnopqrstuvwxyz0123456789', 36, 'npm'),
        ];
    }

    public static function appKey(string $seed = 'app'): string
    {
        return 'base64:'.base64_encode(hash('sha256', $seed, true));
    }

    public static function privateKey(string $seed = 'key'): string
    {
        $body = '';

        for ($i = 0; $i < 4; $i++) {
            $body .= self::chars(self::ALNUM.'+/', 64, $seed.$i)."\n";
        }

        return '-----BEGIN RSA '.'PRIVATE KEY-----'."\n".$body.'-----END RSA '.'PRIVATE KEY-----'."\n";
    }
}
