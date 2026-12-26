<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\IdempotencyKey;
use App\Entity\Payment;
use App\Enum\Currency;
use App\ValueObject\IdempotencyKeyValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\UuidV7;

class IdempotencyKeyTest extends TestCase
{
    public function testSameValues(): void
    {
        $payment = new Payment(1250, Currency::UAH);
        $key = new IdempotencyKeyValue('order-123');
        $requestHash = hash('sha256', 'x');

        $idempotencyKey = new IdempotencyKey($key, $requestHash, $payment);
        $this->assertSame($key->getValue(), $idempotencyKey->getIdempotencyKey());
        $this->assertSame($requestHash, $idempotencyKey->getRequestHash());
        $this->assertSame($payment, $idempotencyKey->getPayment());
    }

    public function testValidUuid(): void
    {
        $payment = new Payment(1250, Currency::UAH);
        $key = new IdempotencyKeyValue('order-123');
        $requestHash = hash('sha256', 'x');

        $idempotencyKey = new IdempotencyKey($key, $requestHash, $payment);
        $this->assertInstanceOf(UuidV7::class, $idempotencyKey->getId());
    }

    public function testCreatedAtIsSet(): void
    {
        $payment = new Payment(1250, Currency::UAH);
        $key = new IdempotencyKeyValue('order-123');
        $requestHash = hash('sha256', 'x');

        $beforeCreation = new \DateTimeImmutable();
        $idempotencyKey = new IdempotencyKey($key, $requestHash, $payment);
        $afterCreation = new \DateTimeImmutable();

        $this->assertGreaterThanOrEqual($beforeCreation, $idempotencyKey->getCreatedAt());
        $this->assertLessThanOrEqual($afterCreation, $idempotencyKey->getCreatedAt());
    }

    public function testCreatedAtIsInUtc(): void
    {
        $payment = new Payment(1250, Currency::UAH);
        $key = new IdempotencyKeyValue('order-123');
        $requestHash = hash('sha256', 'x');

        $idempotencyKey = new IdempotencyKey($key, $requestHash, $payment);

        $this->assertSame('UTC', $idempotencyKey->getCreatedAt()->getTimezone()->getName());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validHashProvider(): array
    {
        return [
            'sha256' => [hash('sha256', 'x')],
            'zeros' => [str_repeat('0', 64)],
        ];
    }

    #[DataProvider('validHashProvider')]
    public function testValidRequestHash(string $requestHash): void
    {
        $payment = new Payment(1250, Currency::UAH);
        $key = new IdempotencyKeyValue('order-123');

        $idempotencyKey = new IdempotencyKey($key, $requestHash, $payment);
        $this->assertSame(64, strlen($idempotencyKey->getRequestHash()));
        $this->assertSame($requestHash, $idempotencyKey->getRequestHash());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidHashProvider(): array
    {
        return [
            'empty string' => [''],
            '63 symbols' => [str_repeat('0', 63)],
            '65 symbols' => [str_repeat('0', 65)],
            'uppercase' => [str_repeat('A', 64)],
            'not a hex symbol' => [str_repeat('g', 64)],
            'with gap' => [str_repeat('0', 63).' '],
            'trailing newline' => [str_repeat('0', 64)."\n"],
        ];
    }

    #[DataProvider('invalidHashProvider')]
    public function testInvalidRequestHash(string $requestHash): void
    {
        $payment = new Payment(1250, Currency::UAH);
        $key = new IdempotencyKeyValue('order-123');

        $this->expectException(\InvalidArgumentException::class);
        new IdempotencyKey($key, $requestHash, $payment);
    }
}
