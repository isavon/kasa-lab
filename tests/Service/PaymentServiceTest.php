<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\IdempotencyKey;
use App\Entity\Payment;
use App\Enum\Currency;
use App\Enum\PaymentStatus;
use App\Exception\IdempotencyKeyConflictException;
use App\Exception\PaymentNotFoundException;
use App\Service\PaymentService;
use App\Service\RequestFingerprint;
use App\ValueObject\IdempotencyKeyValue;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

class PaymentServiceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    /**
     * @var EntityRepository<Payment>
     */
    private EntityRepository $repository;

    private PaymentService $paymentService;

    /**
     * @var EntityRepository<IdempotencyKey>
     */
    private EntityRepository $idempotencyKeyRepository;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->repository = $this->entityManager->getRepository(Payment::class);
        $this->paymentService = static::getContainer()->get(PaymentService::class);
        $this->idempotencyKeyRepository = $this->entityManager->getRepository(IdempotencyKey::class);
    }

    private function assertPaymentMatches(Payment $expected, Payment $actual): void
    {
        $this->assertNotSame($expected, $actual);
        $this->assertSame((string) $actual->getId(), (string) $expected->getId());
        $this->assertSame($actual->getAmount(), $expected->getAmount());
        $this->assertSame($actual->getCurrency(), $expected->getCurrency());
        $this->assertSame(PaymentStatus::PENDING, $expected->getStatus());
        $this->assertSame($actual->getCreatedAt()->format(\DateTimeInterface::ATOM), $expected->getCreatedAt()->format(\DateTimeInterface::ATOM));
        $this->assertSame($actual->getUpdatedAt()->format(\DateTimeInterface::ATOM), $expected->getUpdatedAt()->format(\DateTimeInterface::ATOM));
        $this->assertSame('UTC', $actual->getCreatedAt()->getTimezone()->getName());
        $this->assertSame('UTC', $expected->getCreatedAt()->getTimezone()->getName());
        $this->assertSame('UTC', $actual->getUpdatedAt()->getTimezone()->getName());
        $this->assertSame('UTC', $expected->getUpdatedAt()->getTimezone()->getName());
    }

    private function getIdempotencyKeyValue(?string $key = null): IdempotencyKeyValue
    {
        return new IdempotencyKeyValue($key ?? Uuid::v7()->toString());
    }

    private function findPayment(Uuid $id): Payment
    {
        $payment = $this->repository->find($id);
        $this->assertInstanceOf(Payment::class, $payment);

        return $payment;
    }

    private function findIdempotencyKey(Payment $payment): IdempotencyKey
    {
        $idempotencyKey = $this->idempotencyKeyRepository->findOneBy(['payment' => $payment]);
        $this->assertInstanceOf(IdempotencyKey::class, $idempotencyKey);

        return $idempotencyKey;
    }

    /**
     * @return array<string, array{int, Currency}>
     */
    public static function amounts(): array
    {
        $data = [];

        foreach (Currency::cases() as $currency) {
            $data[$currency->value.' min'] = [1, $currency];
            $data[$currency->value.' typical'] = [1250, $currency];
            $data[$currency->value.' max'] = [$currency->maxAmount(), $currency];
        }

        return $data;
    }

    #[DataProvider('amounts')]
    public function testCreatePayment(int $amount, Currency $currency): void
    {
        $payment = $this->paymentService->create($this->getIdempotencyKeyValue(), $amount, $currency);
        $this->assertSame($amount, $payment->getAmount());
        $this->assertSame($currency, $payment->getCurrency());
        $this->assertSame(PaymentStatus::PENDING, $payment->getStatus());

        $this->entityManager->clear();

        $paymentDb = $this->findPayment($payment->getId());
        $this->assertPaymentMatches($paymentDb, $payment);

        $this->assertCount(1, $this->repository->findAll());
    }

    public function testDifferentCreatePayments(): void
    {
        $paymentFirst = $this->paymentService->create($this->getIdempotencyKeyValue(), 1250, Currency::EUR);
        $paymentSecond = $this->paymentService->create($this->getIdempotencyKeyValue(), 12, Currency::USD);
        $this->assertNotSame((string) $paymentFirst->getId(), (string) $paymentSecond->getId());

        $this->entityManager->clear();
        $this->assertCount(2, $this->repository->findAll());
    }

    /**
     * @return array<string, array{int, Currency, string}>
     */
    public static function invalidArgumentsProvider(): array
    {
        return [
            'zero amount' => [0, Currency::UAH, 'The payment amount must be greater than zero.'],
            'negative amount' => [-1250, Currency::EUR, 'The payment amount must be greater than zero.'],
            'uah above max' => [Currency::UAH->maxAmount() + 1, Currency::UAH, 'The amount exceeds the maximum allowed limit for currency.'],
            'usd above max' => [Currency::USD->maxAmount() + 1, Currency::USD, 'The amount exceeds the maximum allowed limit for currency.'],
            'eur above max' => [Currency::EUR->maxAmount() + 1, Currency::EUR, 'The amount exceeds the maximum allowed limit for currency.'],
        ];
    }

    #[DataProvider('invalidArgumentsProvider')]
    public function testCreatePaymentsWithInvalidArguments(int $amount, Currency $currency, string $expectedMessage): void
    {
        try {
            $this->paymentService->create($this->getIdempotencyKeyValue(), $amount, $currency);
            $this->fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame($expectedMessage, $e->getMessage());
        }

        $this->entityManager->clear();
        $this->assertCount(0, $this->repository->findAll());
        $this->assertCount(0, $this->idempotencyKeyRepository->findAll());
    }

    #[DataProvider('amounts')]
    public function testGetPayment(int $amount, Currency $currency): void
    {
        $payment = new Payment($amount, $currency);
        $this->entityManager->persist($payment);
        $this->entityManager->flush();

        $this->entityManager->clear();

        $paymentDb = $this->paymentService->get($payment->getId());
        $this->assertPaymentMatches($paymentDb, $payment);

        $this->assertCount(1, $this->repository->findAll());
    }

    public function testGetPaymentWhenMultipleExist(): void
    {
        $paymentFirst = new Payment(1250, Currency::UAH);
        $this->entityManager->persist($paymentFirst);
        $this->entityManager->flush();

        $paymentSecond = new Payment(3600, Currency::USD);
        $this->entityManager->persist($paymentSecond);
        $this->entityManager->flush();

        $this->entityManager->clear();

        $paymentDb = $this->paymentService->get($paymentSecond->getId());
        $this->assertPaymentMatches($paymentDb, $paymentSecond);

        $this->assertCount(2, $this->repository->findAll());
    }

    public function testUnknownIdWithEmptyDb(): void
    {
        $id = Uuid::v7();

        $this->expectException(PaymentNotFoundException::class);
        $this->expectExceptionMessageIs(sprintf('Payment "%s" not found.', (string) $id));

        $this->paymentService->get($id);
    }

    public function testUnknownIdWithNotEmptyDb(): void
    {
        $payment = new Payment(1250, Currency::UAH);
        $this->entityManager->persist($payment);
        $this->entityManager->flush();

        $id = Uuid::v7();

        $this->expectException(PaymentNotFoundException::class);
        $this->expectExceptionMessageIs(sprintf('Payment "%s" not found.', (string) $id));

        $this->paymentService->get($id);
    }

    public function testReadingChangesNothing(): void
    {
        $payment = new Payment(1250, Currency::UAH);
        $this->entityManager->persist($payment);
        $this->entityManager->flush();
        $this->entityManager->clear();
        $countRecords = count($this->repository->findAll());

        $this->paymentService->get($payment->getId());
        $this->entityManager->clear();

        $paymentByRepository = $this->findPayment($payment->getId());
        $this->assertSame($paymentByRepository->getUpdatedAt()->format(\DateTimeInterface::ATOM), $payment->getUpdatedAt()->format(\DateTimeInterface::ATOM));
        $this->assertCount($countRecords, $this->repository->findAll());
    }

    public function testCreatePaymentAndIdempotencyKey(): void
    {
        $key = 'order-123';
        $payment = $this->paymentService->create($this->getIdempotencyKeyValue($key), 1250, Currency::UAH);
        $this->entityManager->clear();

        $paymentDb = $this->findPayment($payment->getId());
        $this->assertPaymentMatches($paymentDb, $payment);
        $this->assertCount(1, $this->repository->findAll());

        $idempotencyKeyDb = $this->findIdempotencyKey($payment);
        $this->assertSame($key, $idempotencyKeyDb->getIdempotencyKey());
        $this->assertSame('92b99ead3abee43b7fce204e3528badfabda043af778c213456db59d91bdf50f', $idempotencyKeyDb->getRequestHash());
        $this->assertSame((string) $payment->getId(), (string) $idempotencyKeyDb->getPayment()->getId());
        $this->assertSame('UTC', $idempotencyKeyDb->getCreatedAt()->getTimezone()->getName());
        $this->assertCount(1, $this->idempotencyKeyRepository->findAll());
    }

    public function testDifferentIdempotencyKeys(): void
    {
        $paymentFirst = $this->paymentService->create($this->getIdempotencyKeyValue('order-123'), 1250, Currency::UAH);
        $paymentSecond = $this->paymentService->create($this->getIdempotencyKeyValue('order-321'), 1250, Currency::UAH);

        $this->entityManager->clear();

        $paymentFirstDb = $this->findPayment($paymentFirst->getId());
        $paymentSecondDb = $this->findPayment($paymentSecond->getId());
        $this->assertNotSame((string) $paymentFirstDb->getId(), (string) $paymentSecondDb->getId());

        $this->assertCount(2, $this->repository->findAll());
        $this->assertCount(2, $this->idempotencyKeyRepository->findAll());
    }

    public function testDifferentPayloads(): void
    {
        $paymentFirst = $this->paymentService->create($this->getIdempotencyKeyValue('order-123'), 1250, Currency::UAH);
        $paymentSecond = $this->paymentService->create($this->getIdempotencyKeyValue('order-321'), 1251, Currency::UAH);

        $this->entityManager->clear();

        $idempotencyKeyFirstDb = $this->findIdempotencyKey($paymentFirst);
        $idempotencyKeySecondDb = $this->findIdempotencyKey($paymentSecond);
        $this->assertNotSame($idempotencyKeyFirstDb->getRequestHash(), $idempotencyKeySecondDb->getRequestHash());

        $this->assertCount(2, $this->idempotencyKeyRepository->findAll());
    }

    public function testIdempotencyKeyIsNotConsumedAfterValidationError(): void
    {
        $key = 'K';

        try {
            $this->paymentService->create($this->getIdempotencyKeyValue($key), 0, Currency::UAH);
            $this->fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
        }

        $this->paymentService->create($this->getIdempotencyKeyValue($key), 1250, Currency::UAH);

        $this->assertCount(1, $this->repository->findAll());
        $this->assertCount(1, $this->idempotencyKeyRepository->findAll());
    }

    public function testRetryReturnsOriginalPayment(): void
    {
        $key = 'K';
        $amount = 1250;
        $currency = Currency::UAH;

        $paymentFirst = $this->paymentService->create($this->getIdempotencyKeyValue($key), $amount, $currency);
        $this->entityManager->clear();

        $paymentSecond = $this->paymentService->create($this->getIdempotencyKeyValue($key), $amount, $currency);
        $this->entityManager->clear();

        $this->assertPaymentMatches($paymentFirst, $paymentSecond);
        $this->assertCount(1, $this->repository->findAll());
        $this->assertCount(1, $this->idempotencyKeyRepository->findAll());
    }

    public function testRetryResolvesPaymentByKey(): void
    {
        $key = 'K';
        $amount = 1250;
        $currency = Currency::UAH;

        $paymentFirst = $this->paymentService->create($this->getIdempotencyKeyValue($key), $amount, $currency);
        $this->entityManager->clear();

        $this->paymentService->create($this->getIdempotencyKeyValue('K2'), 3600, Currency::USD);
        $this->entityManager->clear();

        $paymentSecond = $this->paymentService->create($this->getIdempotencyKeyValue($key), $amount, $currency);
        $this->entityManager->clear();

        $this->assertPaymentMatches($paymentFirst, $paymentSecond);
        $this->assertCount(2, $this->repository->findAll());
        $this->assertCount(2, $this->idempotencyKeyRepository->findAll());
    }

    public function testRetryDoesNotMutateKeyRecord(): void
    {
        $key = 'K';
        $amount = 1250;
        $currency = Currency::UAH;

        $paymentFirst = $this->paymentService->create($this->getIdempotencyKeyValue($key), $amount, $currency);
        $this->entityManager->clear();

        $idempotencyKeyFirstDb = $this->findIdempotencyKey($paymentFirst);
        $this->entityManager->clear();

        $paymentSecond = $this->paymentService->create($this->getIdempotencyKeyValue($key), $amount, $currency);
        $this->entityManager->clear();

        $idempotencyKeySecondDb = $this->findIdempotencyKey($paymentSecond);
        $this->entityManager->clear();

        $this->assertSame((string) $idempotencyKeyFirstDb->getId(), (string) $idempotencyKeySecondDb->getId());
        $this->assertSame($idempotencyKeyFirstDb->getRequestHash(), $idempotencyKeySecondDb->getRequestHash());
        $this->assertSame($idempotencyKeyFirstDb->getCreatedAt()->format(\DateTimeInterface::ATOM), $idempotencyKeySecondDb->getCreatedAt()->format(\DateTimeInterface::ATOM));
        $this->assertSame((string) $idempotencyKeyFirstDb->getPayment()->getId(), (string) $idempotencyKeySecondDb->getPayment()->getId());

        $this->assertCount(1, $this->repository->findAll());
        $this->assertCount(1, $this->idempotencyKeyRepository->findAll());
    }

    #[TestWith([1251, Currency::UAH], 'amount')]
    #[TestWith([1250, Currency::USD], 'currency')]
    public function testConflictOnPayloadMismatch(int $amount, Currency $currency): void
    {
        $key = 'K';

        $paymentFirst = $this->paymentService->create($this->getIdempotencyKeyValue($key), 1250, Currency::UAH);

        try {
            $this->paymentService->create($this->getIdempotencyKeyValue($key), $amount, $currency);
            $this->fail('Expected IdempotencyKeyConflictException.');
        } catch (IdempotencyKeyConflictException $e) {
            $this->assertStringContainsString('Idempotency-Key', $e->getMessage());
        }
        $this->entityManager->clear();

        $paymentFirstDb = $this->findPayment($paymentFirst->getId());
        $this->assertPaymentMatches($paymentFirst, $paymentFirstDb);

        $this->assertCount(1, $this->repository->findAll());
        $this->assertCount(1, $this->idempotencyKeyRepository->findAll());
    }

    public function testConflictDoesNotMutateKeyRecord(): void
    {
        $key = 'order-123';

        $payment = $this->paymentService->create($this->getIdempotencyKeyValue($key), 1250, Currency::UAH);
        $this->entityManager->clear();

        try {
            $this->paymentService->create($this->getIdempotencyKeyValue($key), 1251, Currency::EUR);
            $this->fail('Expected IdempotencyKeyConflictException.');
        } catch (IdempotencyKeyConflictException $e) {
            $this->assertStringContainsString('Idempotency-Key', $e->getMessage());
        }
        $this->entityManager->clear();

        $idempotencyKeyDb = $this->findIdempotencyKey($payment);
        $this->assertSame('92b99ead3abee43b7fce204e3528badfabda043af778c213456db59d91bdf50f', $idempotencyKeyDb->getRequestHash());
        $this->assertSame((string) $payment->getId(), (string) $idempotencyKeyDb->getPayment()->getId());
    }

    public function testRetrySucceedsAfterConflict(): void
    {
        $key = 'K';
        $amount = 1250;
        $currency = Currency::UAH;

        $paymentFirst = $this->paymentService->create($this->getIdempotencyKeyValue($key), $amount, $currency);
        $this->entityManager->clear();

        try {
            $this->paymentService->create($this->getIdempotencyKeyValue($key), 1251, $currency);
            $this->fail('Expected IdempotencyKeyConflictException.');
        } catch (IdempotencyKeyConflictException $e) {
            $this->assertStringContainsString('Idempotency-Key', $e->getMessage());
        }
        $this->entityManager->clear();

        $paymentSecond = $this->paymentService->create($this->getIdempotencyKeyValue($key), $amount, $currency);
        $this->entityManager->clear();

        $this->assertPaymentMatches($paymentFirst, $paymentSecond);

        $this->assertCount(1, $this->repository->findAll());
        $this->assertCount(1, $this->idempotencyKeyRepository->findAll());
    }

    public function testValidationRunsBeforeConflictCheck(): void
    {
        $key = 'K';
        $currency = Currency::UAH;

        $this->paymentService->create($this->getIdempotencyKeyValue($key), 1250, $currency);

        try {
            $this->paymentService->create($this->getIdempotencyKeyValue($key), 0, $currency);
            $this->fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
        }
        $this->entityManager->clear();

        $this->assertCount(1, $this->repository->findAll());
        $this->assertCount(1, $this->idempotencyKeyRepository->findAll());
    }

    private function registerConcurrentRowListener(IdempotencyKeyValue $key, int $amount, Currency $currency): string
    {
        $paymentId = Uuid::v7()->toString();

        $listener = new class($paymentId, $key, $amount, $currency, $this->entityManager) {
            private bool $fired = false;

            public function __construct(
                private readonly string $paymentId,
                private readonly IdempotencyKeyValue $key,
                private readonly int $amount,
                private readonly Currency $currency,
                private readonly EntityManagerInterface $em,
            ) {
            }

            public function preFlush(PreFlushEventArgs $args): void
            {
                if ($this->fired) {
                    return;
                }

                $this->fired = true;
                $this->em->getEventManager()->removeEventListener(Events::preFlush, $this);

                $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $this->em->getConnection()->insert('payment', [
                    'id' => $this->paymentId,
                    'amount' => $this->amount,
                    'currency' => $this->currency->value,
                    'status' => PaymentStatus::PENDING->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $hash = new RequestFingerprint()->hash($this->amount, $this->currency);
                $this->em->getConnection()->insert('idempotency_key', [
                    'id' => Uuid::v7()->toString(),
                    'idempotency_key' => $this->key->getValue(),
                    'request_hash' => $hash,
                    'created_at' => $now,
                    'payment_id' => $this->paymentId,
                ]);
            }
        };

        $this->entityManager->getEventManager()->addEventListener(Events::preFlush, $listener);

        return $paymentId;
    }

    public function testRaceSamePayloadReturnsCompetitorPayment(): void
    {
        $key = 'K';
        $amount = 1250;
        $currency = Currency::UAH;

        $concurrentId = $this->registerConcurrentRowListener($this->getIdempotencyKeyValue($key), $amount, $currency);
        $payment = $this->paymentService->create($this->getIdempotencyKeyValue($key), $amount, $currency);

        $this->assertSame($concurrentId, (string) $payment->getId());

        $this->entityManager->clear();
        $this->assertCount(1, $this->entityManager->getRepository(Payment::class)->findAll());
        $this->assertCount(1, $this->entityManager->getRepository(IdempotencyKey::class)->findAll());
    }

    public function testRaceDifferentPayloadThrowsConflict(): void
    {
        $key = 'K';
        $amount = 1250;
        $currency = Currency::UAH;

        $concurrentId = $this->registerConcurrentRowListener($this->getIdempotencyKeyValue($key), $amount, $currency);

        try {
            $this->paymentService->create($this->getIdempotencyKeyValue($key), 1251, $currency);
            $this->fail('Expected IdempotencyKeyConflictException.');
        } catch (IdempotencyKeyConflictException $e) {
            $this->assertStringContainsString('Idempotency-Key', $e->getMessage());
        }
        $this->entityManager->clear();

        $paymentRepository = $this->entityManager->getRepository(Payment::class);

        $payment = $paymentRepository->find($concurrentId);
        $this->assertInstanceOf(Payment::class, $payment);
        $this->assertSame($amount, $payment->getAmount());

        $this->assertCount(1, $paymentRepository->findAll());
        $this->assertCount(1, $this->entityManager->getRepository(IdempotencyKey::class)->findAll());
    }

    public function testServiceWorksAfterRaceCondition(): void
    {
        $key = 'K';
        $amount = 1250;
        $currency = Currency::UAH;

        $concurrentId = $this->registerConcurrentRowListener($this->getIdempotencyKeyValue($key), $amount, $currency);
        $payment = $this->paymentService->create($this->getIdempotencyKeyValue($key), $amount, $currency);
        $this->paymentService->create($this->getIdempotencyKeyValue('K2'), 3600, Currency::USD);

        $this->assertSame($concurrentId, (string) $payment->getId());

        $this->entityManager->clear();
        $this->assertCount(2, $this->entityManager->getRepository(Payment::class)->findAll());
        $this->assertCount(2, $this->entityManager->getRepository(IdempotencyKey::class)->findAll());
    }
}
