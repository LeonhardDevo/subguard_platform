<?php

namespace Tests\Unit\Support;

use App\Support\Base32;
use App\Support\Totp;
use PHPUnit\Framework\TestCase;
use Tests\Support\GeneratesTotpCodes;

class TotpTest extends TestCase
{
    use GeneratesTotpCodes;

    /**
     * Verify a code generated for a step relative to "now", repeating the check
     * if the 30 second step rolled over between generating and verifying it.
     */
    private function verifyCodeForStep(int $stepOffset, int $window = 1, string $secret = self::TOTP_SECRET): bool
    {
        do {
            $now = time();
            $result = Totp::verify($secret, $this->totpCode(self::TOTP_RAW_KEY, $stepOffset, $now), $window);
        } while (intdiv(time(), 30) !== intdiv($now, 30));

        return $result;
    }

    public function test_reference_secret_matches_the_rfc_test_vectors(): void
    {
        $this->assertSame(self::TOTP_SECRET, Base32::encode(self::TOTP_RAW_KEY));
        $this->assertSame('287082', $this->totpCode(self::TOTP_RAW_KEY, 0, 59));
        $this->assertSame('081804', $this->totpCode(self::TOTP_RAW_KEY, 0, 1111111109));
    }

    public function test_accepts_the_code_for_the_current_step(): void
    {
        $this->assertTrue($this->verifyCodeForStep(0));
    }

    public function test_accepts_codes_from_the_adjacent_steps(): void
    {
        $this->assertTrue($this->verifyCodeForStep(-1));
        $this->assertTrue($this->verifyCodeForStep(1));
    }

    public function test_rejects_codes_outside_the_default_window(): void
    {
        $this->assertFalse($this->verifyCodeForStep(-2));
        $this->assertFalse($this->verifyCodeForStep(2));
    }

    public function test_window_can_be_widened_or_disabled(): void
    {
        $this->assertTrue($this->verifyCodeForStep(2, 2));
        $this->assertTrue($this->verifyCodeForStep(0, 0));
        $this->assertFalse($this->verifyCodeForStep(1, 0));
    }

    public function test_rejects_a_wrong_code(): void
    {
        $this->assertFalse(Totp::verify(self::TOTP_SECRET, $this->invalidTotpCode()));
    }

    public function test_rejects_codes_that_are_not_six_digits(): void
    {
        $this->assertFalse(Totp::verify(self::TOTP_SECRET, ''));
        $this->assertFalse(Totp::verify(self::TOTP_SECRET, substr($this->totpCode(), 0, 5)));
    }

    public function test_secret_is_case_insensitive_and_may_be_padded(): void
    {
        $this->assertTrue($this->verifyCodeForStep(0, 1, strtolower(self::TOTP_SECRET)));
        $this->assertTrue($this->verifyCodeForStep(0, 1, self::TOTP_SECRET.'===='));
    }

    public function test_secret_may_be_grouped_with_separators(): void
    {
        $grouped = implode(' ', str_split(self::TOTP_SECRET, 4));

        $this->assertTrue($this->verifyCodeForStep(0, 1, $grouped));
        $this->assertTrue($this->verifyCodeForStep(0, 1, str_replace(' ', '-', $grouped)));
    }
}
