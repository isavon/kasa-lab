<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\IdempotencyKey;
use App\Entity\Payment;
use App\Enum\Currency;
use App\Exception\IdempotencyKeyConflictException;
use App\Exception\PaymentNotFoundException;
use App\ValueObject\IdempotencyKeyValue;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

class PaymentService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestFingerprint $requestFingerprint,
        private readonly ManagerRegistry $managerRegistry,
    ) {
    }

    public function create(IdempotencyKeyValue $idempotencyKeyValue, int $amount, Currency $currency): Payment
    {
        $payment = new Payment($amount, $currency);

        $hash = $this->requestFingerprint->hash($amount, $currency);

        $existingKey = $this->entityManager->getRepository(IdempotencyKey::class)->findOneBy(['idempotencyKey' => $idempotencyKeyValue->getValue()]);
        if (null !== $existingKey) {
            return $this->resolveExistingKey($existingKey, $hash);
        }

        $idempotencyKey = new IdempotencyKey($idempotencyKeyValue, $hash, $payment);

        $this->entityManager->persist($payment);
        $this->entityManager->persist($idempotencyKey);

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $e) {
            $this->managerRegistry->resetManager();

            $existingKey = $this->entityManager->getRepository(IdempotencyKey::class)->findOneBy(['idempotencyKey' => $idempotencyKeyValue->getValue()]);
            if (null === $existingKey) {
                throw $e;
            }

            return $this->resolveExistingKey($existingKey, $hash);
        }

        return $payment;
    }

    public function get(Uuid $id): Payment
    {
        $payment = $this->entityManager->getRepository(Payment::class)->find($id);

        if (!$payment) {
            throw PaymentNotFoundException::forId($id);
        }

        return $payment;
    }

    private function resolveExistingKey(IdempotencyKey $idempotencyKey, string $hash): Payment
    {
        if ($idempotencyKey->getRequestHash() === $hash) {
            return $idempotencyKey->getPayment();
        }

        throw new IdempotencyKeyConflictException('The Idempotency-Key has already been used with a different request payload.');
    }
}
