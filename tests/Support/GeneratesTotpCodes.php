<?php

namespace Tests\Support;

/**
 * Reference RFC 6238 (TOTP, HMAC-SHA1, 6 digits, 30 second step) implementation for tests.
 */
trait GeneratesTotpCodes
{
    /**
     * Raw key and its base32 form, taken from the RFC 4226 / RFC 6238 test vectors.
     */
    protected const TOTP_RAW_KEY = '12345678901234567890';

    protected const TOTP_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    protected function totpCode(string $rawKey = self::TOTP_RAW_KEY, int $stepOffset = 0, ?int $timestamp = null): string
    {
        $counter = intdiv($timestamp ?? time(), 30) + $stepOffset;
        $hash = hash_hmac('sha1', pack('J', $counter), $rawKey, true);
        $offset = ord($hash[19]) & 0x0F;
        $value = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /**
     * A 6-digit code that is not valid for the current step or any step near it.
     */
    protected function invalidTotpCode(string $rawKey = self::TOTP_RAW_KEY): string
    {
        $valid = [];
        for ($offset = -3; $offset <= 3; $offset++) {
            $valid[] = $this->totpCode($rawKey, $offset);
        }

        $candidate = 0;
        while (in_array(str_pad((string) $candidate, 6, '0', STR_PAD_LEFT), $valid, true)) {
            $candidate++;
        }

        return str_pad((string) $candidate, 6, '0', STR_PAD_LEFT);
    }
}
