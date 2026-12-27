<?php

namespace TypechoPlugin\TwoFactor;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * TOTP（RFC 6238）纯逻辑实现，不依赖数据库或外部库。
 *
 * @package TwoFactor
 */
class Totp
{
    public const PERIOD = 30;
    public const DIGITS = 6;
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const RECOVERY_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function base32Encode(string $bytes): string
    {
        if ('' === $bytes) {
            return '';
        }

        $result = '';
        $buffer = 0;
        $bitsLeft = 0;

        for ($i = 0, $length = strlen($bytes); $i < $length; $i++) {
            $buffer = ($buffer << 8) | ord($bytes[$i]);
            $bitsLeft += 8;

            while ($bitsLeft >= 5) {
                $bitsLeft -= 5;
                $result .= self::BASE32_ALPHABET[($buffer >> $bitsLeft) & 0x1f];
            }
        }

        if ($bitsLeft > 0) {
            $result .= self::BASE32_ALPHABET[($buffer << (5 - $bitsLeft)) & 0x1f];
        }

        return $result;
    }

    public static function base32Decode(string $secret): ?string
    {
        $secret = strtoupper(preg_replace('/[\s=-]/', '', $secret) ?? '');
        if ('' === $secret) {
            return null;
        }

        $result = '';
        $buffer = 0;
        $bitsLeft = 0;

        for ($i = 0, $length = strlen($secret); $i < $length; $i++) {
            $index = strpos(self::BASE32_ALPHABET, $secret[$i]);
            if (false === $index) {
                return null;
            }

            $buffer = ($buffer << 5) | $index;
            $bitsLeft += 5;

            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $result .= chr(($buffer >> $bitsLeft) & 0xff);
            }
        }

        return $result;
    }

    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function hotp(string $secretBytes, int $counter, int $digits = self::DIGITS): string
    {
        $counterBytes = pack('N2', ($counter >> 32) & 0xffffffff, $counter & 0xffffffff);
        $hash = hash_hmac('sha1', $counterBytes, $secretBytes, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0f;
        $binary = ((ord($hash[$offset]) & 0x7f) << 24)
            | ((ord($hash[$offset + 1]) & 0xff) << 16)
            | ((ord($hash[$offset + 2]) & 0xff) << 8)
            | (ord($hash[$offset + 3]) & 0xff);
        $modulo = 10 ** $digits;
        return str_pad((string) ($binary % $modulo), $digits, '0', STR_PAD_LEFT);
    }

    public static function totp(string $secretBytes, int $time, int $period = self::PERIOD, int $digits = self::DIGITS): string
    {
        return self::hotp($secretBytes, intdiv($time, max(1, $period)), $digits);
    }

    /**
     * 校验验证码；$lastStep 为最近一次成功校验的时间步，用于拒绝重放。
     */
    public static function verify(
        string $secret,
        string $code,
        int $now,
        int $skew = 1,
        int $period = self::PERIOD,
        int $lastStep = 0,
        ?int &$matchedStep = null
    ): bool {
        $secretBytes = self::base32Decode($secret);
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (null === $secretBytes || !preg_match('/^\d{' . self::DIGITS . '}$/', $code)) {
            return false;
        }

        $step = intdiv($now, max(1, $period));

        for ($offset = -abs($skew); $offset <= abs($skew); $offset++) {
            $candidateStep = $step + $offset;
            if ($candidateStep <= $lastStep || $candidateStep < 0) {
                continue;
            }

            $expected = self::hotp($secretBytes, $candidateStep);
            if (hash_equals($expected, $code)) {
                $matchedStep = $candidateStep;
                return true;
            }
        }

        return false;
    }

    /**
     * @return string[]
     */
    public static function generateRecoveryCodes(int $count = 8, int $length = 10): array
    {
        $codes = [];
        $max = strlen(self::RECOVERY_ALPHABET) - 1;

        for ($i = 0; $i < $count; $i++) {
            $code = '';
            for ($j = 0; $j < $length; $j++) {
                $code .= self::RECOVERY_ALPHABET[random_int(0, $max)];
            }
            $codes[] = $code;
        }

        return $codes;
    }

    public static function normalizeRecoveryCode(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }

    public static function hashRecoveryCode(string $code): string
    {
        return hash('sha256', self::normalizeRecoveryCode($code));
    }

    /**
     * @param string[] $hashes
     */
    public static function verifyRecoveryCode(array $hashes, string $code, ?string &$matchedHash = null): bool
    {
        $normalized = self::normalizeRecoveryCode($code);
        if ('' === $normalized) {
            return false;
        }

        $hash = hash('sha256', $normalized);
        foreach ($hashes as $candidate) {
            if (is_string($candidate) && hash_equals($candidate, $hash)) {
                $matchedHash = $candidate;
                return true;
            }
        }

        return false;
    }

    public static function buildUri(string $secret, string $account, string $issuer = 'Typecho'): string
    {
        $label = rawurlencode($issuer) . ':' . rawurlencode($account);
        return 'otpauth://totp/' . $label
            . '?secret=' . rawurlencode($secret)
            . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }
}
