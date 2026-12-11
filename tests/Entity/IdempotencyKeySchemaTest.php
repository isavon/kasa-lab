<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\IdempotencyKey;
use App\Entity\Payment;
use App\Enum\Currency;
use App\ValueObject\IdempotencyKeyValue;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

class IdempotencyKeySchemaTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->entityManager = $kernel->getContainer()
            ->get('doctrine')
            ->getManager();
    }

    public function testDuplicateKeyIsRejected(): void
    {
        $payment = new Payment(1250, Currency::UAH);
        $this->entityManager->persist($payment);
        $this->entityManager->flush();

        $key = new IdempotencyKeyValue('same-key');
        $hash = hash('sha256', 'x');

        $idempotencyKeyFirst = new IdempotencyKey($key, $hash, $payment);
        $this->entityManager->persist($idempotencyKeyFirst);
        $this->entityManager->flush();

        $idempotencyKeySecond = new IdempotencyKey($key, $hash, $payment);
        $this->entityManager->persist($idempotencyKeySecond);
        $this->expectException(UniqueConstraintViolationException::class);
        $this->entityManager->flush();
    }

    public function testPaymentMustExist(): void
    {
        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->entityManager->getConnection()->insert('idempotency_key', [
            'id' => Uuid::v7()->toString(),
            'idempotency_key' => 'same-key',
            'request_hash' => hash('sha256', 'x'),
            'payment_id' => Uuid::v7()->toString(),
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
    }
}
