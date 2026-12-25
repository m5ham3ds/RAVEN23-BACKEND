<?php

namespace App\Services\Admin;

final class AdminTotp
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function generateSecret(): string
    {
        return $this->encodeBase32(random_bytes(20));
    }

    public function currentCode(string $secret, ?int $timestamp = null): string
    {
        return $this->codeAtCounter($secret, intdiv($timestamp ?? time(), 30));
    }

    public function verify(string $secret, string $code, ?int $timestamp = null): bool
    {
        if (preg_match('/^[0-9]{6}$/', $code) !== 1) {
            return false;
        }

        $counter = intdiv($timestamp ?? time(), 30);
        foreach ([-1, 0, 1] as $offset) {
            if ($counter + $offset >= 0
                && hash_equals($this->codeAtCounter($secret, $counter + $offset), $code)) {
                return true;
            }
        }

        return false;
    }

    private function codeAtCounter(string $secret, int $counter): string
    {
        $key = $this->decodeBase32($secret);
        $digest = hash_hmac('sha1', pack('N2', ($counter >> 32) & 0xffffffff, $counter & 0xffffffff), $key, true);
        $offset = ord($digest[19]) & 0x0f;
        $binary = unpack('N', substr($digest, $offset, 4))[1] & 0x7fffffff;

        return str_pad((string) ($binary % 1000000), 6, '0', STR_PAD_LEFT);
    }

    private function encodeBase32(string $bytes): string
    {
        $output = '';
        $buffer = 0;
        $bits = 0;
        for ($index = 0, $length = strlen($bytes); $index < $length; $index++) {
            $buffer = (($buffer << 8) | ord($bytes[$index])) & 0xffff;
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $output .= self::BASE32_ALPHABET[($buffer >> $bits) & 31];
            }
        }
        if ($bits > 0) {
            $output .= self::BASE32_ALPHABET[($buffer << (5 - $bits)) & 31];
        }
        return $output;
    }

    private function decodeBase32(string $value): string
    {
        $value = strtoupper(preg_replace('/[^A-Z2-7]/', '', $value) ?? '');
        $output = '';
        $buffer = 0;
        $bits = 0;
        for ($index = 0, $length = strlen($value); $index < $length; $index++) {
            $position = strpos(self::BASE32_ALPHABET, $value[$index]);
            if ($position === false) {
                throw new \InvalidArgumentException('Invalid TOTP secret.');
            }
            $buffer = (($buffer << 5) | $position) & 0xffff;
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $output .= chr(($buffer >> $bits) & 0xff);
            }
        }
        if ($output === '') {
            throw new \InvalidArgumentException('Invalid TOTP secret.');
        }
        return $output;
    }
}
