<?php

namespace Tests\Unit\Support;

use App\Support\Base32;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class Base32Test extends TestCase
{
    /**
     * RFC 4648 test vectors, without the optional padding.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function rfc4648Vectors(): array
    {
        return [
            'empty' => ['', ''],
            'one byte' => ['f', 'MY'],
            'two bytes' => ['fo', 'MZXQ'],
            'three bytes' => ['foo', 'MZXW6'],
            'four bytes' => ['foob', 'MZXW6YQ'],
            'five bytes' => ['fooba', 'MZXW6YTB'],
            'six bytes' => ['foobar', 'MZXW6YTBOI'],
        ];
    }

    #[DataProvider('rfc4648Vectors')]
    public function test_encodes_rfc_4648_vectors(string $plain, string $encoded): void
    {
        $this->assertSame($encoded, Base32::encode($plain));
    }

    #[DataProvider('rfc4648Vectors')]
    public function test_decodes_rfc_4648_vectors(string $plain, string $encoded): void
    {
        $this->assertSame($plain, Base32::decode($encoded));
    }

    public function test_decode_accepts_lowercase_and_padding(): void
    {
        $this->assertSame('foo', Base32::decode('mzxw6==='));
        $this->assertSame('foobar', Base32::decode('mzxw6YTBoi======'));
    }

    public function test_decode_rejects_characters_outside_the_alphabet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid Base32 character: 1');

        Base32::decode('MZXW1');
    }

    public function test_binary_data_survives_a_round_trip(): void
    {
        $binary = "\x00\xff\x10\x80\x7f\x01\xfe";

        $this->assertSame($binary, Base32::decode(Base32::encode($binary)));
    }

    public function test_random_returns_a_160_bit_secret_by_default(): void
    {
        $secret = Base32::random();

        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        $this->assertSame(20, strlen(Base32::decode($secret)));
    }

    public function test_random_honours_the_requested_number_of_bytes(): void
    {
        $secret = Base32::random(10);

        $this->assertMatchesRegularExpression('/^[A-Z2-7]{16}$/', $secret);
        $this->assertSame(10, strlen(Base32::decode($secret)));
    }

    public function test_random_secrets_are_not_repeated(): void
    {
        $this->assertNotSame(Base32::random(), Base32::random());
    }
}
