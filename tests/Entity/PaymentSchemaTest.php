<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Enum\Currency;
use App\Enum\PaymentStatus;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

class PaymentSchemaTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        parent::setUp();

        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
    }

    private function insertPayment(int $amount): int|string
    {
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        return $this->entityManager->getConnection()->insert('payment', [
            'id' => Uuid::v7()->toString(),
            'amount' => $amount,
            'currency' => Currency::UAH->value,
            'status' => PaymentStatus::PENDING->value,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function amountsProvider(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
        ];
    }

    #[DataProvider('amountsProvider')]
    public function testNonPositiveAmountIsRejected(int $amount): void
    {
        try {
            $this->insertPayment($amount);
            $this->fail('Expected DriverException.');
        } catch (DriverException $e) {
            $this->assertSame('23514', $e->getSQLState());
            $this->assertStringContainsString('chk_payment_amount_positive', $e->getMessage());
        }
    }

    public function testPositiveAmountIsAccepted(): void
    {
        $this->assertSame(1, $this->insertPayment(1));
    }
}
