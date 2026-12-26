<?php

declare(strict_types=1);

namespace App\Tests\ValueObject;

use App\ValueObject\IdempotencyKeyValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

class IdempotencyKeyValueTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function validValuesProvider(): array
    {
        return [
            'one symbol' => ['a'],
            'max value' => [str_repeat('a', 255)],
            'uuid' => [Uuid::v7()->toString()],
            'special symbols' => ['order_123:retry-1.a'],
            'upper symbols' => ['ABC'],
        ];
    }

    #[DataProvider('validValuesProvider')]
    public function testValidValues(string $value): void
    {
        $idempotencyKeyValue = new IdempotencyKeyValue($value);
        $this->assertSame($value, $idempotencyKeyValue->getValue());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidValuesProvider(): array
    {
        return [
            'empty string' => [''],
            '256 symbols' => [str_repeat('a', 256)],
            'with gap' => ['ab cd'],
            'gap on start' => [' abc'],
            'gap on finish' => ['abc '],
            'cyrillic' => ['ключ'],
            'tab symbol' => ["ab\tcd"],
            'break line symbol' => ["ab\ncd"],
            'trailing newline' => [str_repeat('0', 64)."\n"],
        ];
    }

    #[DataProvider('invalidValuesProvider')]
    public function testInvalidValues(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new IdempotencyKeyValue($value);
    }
}
