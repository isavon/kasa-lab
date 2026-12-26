<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\IdempotencyKey;
use App\Entity\Payment;
use App\Enum\Currency;
use App\Enum\PaymentStatus;
use App\Service\PaymentService;
use App\ValueObject\IdempotencyKeyValue;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

class PaymentControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private PaymentService $paymentService;

    /**
     * @var EntityRepository<Payment>
     */
    private EntityRepository $paymentRepository;

    /**
     * @var EntityRepository<IdempotencyKey>
     */
    private EntityRepository $idempotencyKeyRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->paymentService = static::getContainer()->get(PaymentService::class);
        $this->paymentRepository = $this->entityManager->getRepository(Payment::class);
        $this->idempotencyKeyRepository = $this->entityManager->getRepository(IdempotencyKey::class);
    }

    /**
     * @param array<string|mixed>|string $body
     *
     * @throws \JsonException
     */
    private function postJson(array|string $body, ?string $idempotencyKey = null, bool $withoutKey = false): Response
    {
        if (is_array($body)) {
            $body = json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        }

        $server = ['CONTENT_TYPE' => 'application/json'];

        if (!$withoutKey) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $idempotencyKey ?? (string) Uuid::v7();
        }

        $this->client->request(
            method: 'POST',
            uri: '/payments',
            server: $server,
            content: $body,
        );

        return $this->client->getResponse();
    }

    private function assertPaymentsCount(int $expectedCount): void
    {
        $this->entityManager->clear();
        $this->assertCount($expectedCount, $this->paymentRepository->findAll());
    }

    private function assertIdempotencyKeysCount(int $expectedCount): void
    {
        $this->entityManager->clear();
        $this->assertCount($expectedCount, $this->idempotencyKeyRepository->findAll());
    }

    private function assertIdempotencyKeyError(Response $response): void
    {
        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $content = $this->responseContent($response);
        $this->assertJson($content);

        $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Idempotency-Key', $data['detail']);
        $this->assertPaymentsCount(0);
    }

    private function getIdempotencyKeyValue(): IdempotencyKeyValue
    {
        return new IdempotencyKeyValue(Uuid::v7()->toString());
    }

    private function responseContent(Response $response): string
    {
        $content = $response->getContent();
        $this->assertIsString($content);

        return $content;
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
    public function testCreatesPayment(int $amount, Currency $currency): void
    {
        $payload = [
            'amount' => $amount,
            'currency' => $currency->value,
        ];
        $response = $this->postJson($payload);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $content = $this->responseContent($response);
        $this->assertJson($content);

        $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('id', $data);
        $this->assertTrue(Uuid::isValid($data['id']));
        $this->assertSame($amount, $data['amount']);
        $this->assertSame($currency->value, $data['currency']);
        $this->assertSame(PaymentStatus::PENDING->value, $data['status']);
        $this->assertResponseHeaderSame('Location', "/payments/{$data['id']}");
        $this->assertArrayHasKey('createdAt', $data);
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeImmutable::ATOM, $data['createdAt']));

        $this->assertPaymentsCount(1);

        $payment = $this->paymentRepository->find($data['id']);
        $this->assertInstanceOf(Payment::class, $payment);
        $this->assertSame($data['id'], (string) $payment->getId());
        $this->assertSame($amount, $payment->getAmount());
        $this->assertSame($data['amount'], $payment->getAmount());
        $this->assertSame($currency, $payment->getCurrency());
        $this->assertSame($data['currency'], $payment->getCurrency()->value);
        $this->assertSame(PaymentStatus::PENDING, $payment->getStatus());
        $this->assertSame($data['status'], $payment->getStatus()->value);
        $this->assertSame($data['createdAt'], $payment->getCreatedAt()->format(\DateTimeInterface::ATOM));
    }

    /**
     * @return array<string, array{array<string|mixed>|string, string}>
     */
    public static function invalidAmounts(): array
    {
        return [
            'missing both fields currency' => [
                [], 'currency',
            ],
            'missing amount' => [
                ['currency' => 'UAH'], 'amount',
            ],
            'missing currency' => [
                ['amount' => 1250], 'currency',
            ],
            'zero amount' => [
                ['amount' => 0, 'currency' => 'UAH'], 'amount',
            ],
            'negative amount' => [
                ['amount' => -1250, 'currency' => 'UAH'], 'amount',
            ],
            'amount as string' => [
                ['amount' => '1250', 'currency' => 'UAH'], 'amount',
            ],
            'amount as fraction' => [
                ['amount' => 12.5, 'currency' => 'UAH'], 'amount',
            ],
            'amount as json fraction' => [
                ['amount' => 12.0, 'currency' => 'UAH'], 'amount',
            ],
            'amount as null' => [
                ['amount' => null, 'currency' => 'UAH'], 'amount',
            ],
            'amount as boolean' => [
                ['amount' => true, 'currency' => 'UAH'], 'amount',
            ],
            'amount as array' => [
                ['amount' => [], 'currency' => 'UAH'], 'amount',
            ],
            'big amount' => [
                ['amount' => 99999999999999999999, 'currency' => 'UAH'], 'amount',
            ],
            'amount max limit of uah' => [
                ['amount' => Currency::UAH->maxAmount() + 1, 'currency' => 'UAH'], 'amount',
            ],
            'amount max limit of usd' => [
                ['amount' => Currency::USD->maxAmount() + 1, 'currency' => 'USD'], 'amount',
            ],
            'amount max limit of eur' => [
                ['amount' => Currency::EUR->maxAmount() + 1, 'currency' => 'EUR'], 'amount',
            ],
            'currency invalid' => [
                ['amount' => 1250, 'currency' => 'INVALID'], 'currency',
            ],
            'currency lowercase' => [
                ['amount' => 1250, 'currency' => 'uah'], 'currency',
            ],
            'currency is empty' => [
                ['amount' => 1250, 'currency' => ''], 'currency',
            ],
            'currency as null' => [
                ['amount' => 1250, 'currency' => null], 'currency',
            ],
            'currency as number' => [
                ['amount' => 1250, 'currency' => 123], 'currency',
            ],
            'currency as array' => [
                ['amount' => 1250, 'currency' => []], 'currency',
            ],
            'empty json' => ['{}', 'currency'],
            'json is not object' => ['[]', 'currency'],
            'json as string' => ['"abc"', 'currency'],
            'json as number' => ['123', 'currency'],
        ];
    }

    /**
     * @param array<string|mixed>|string $payload
     *
     * @throws \JsonException
     */
    #[DataProvider('invalidAmounts')]
    public function testValidationErrors(array|string $payload, string $expectedFieldName): void
    {
        $response = $this->postJson($payload);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $content = $this->responseContent($response);
        $this->assertJson($content);

        $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('detail', $data);
        $this->assertStringContainsString($expectedFieldName, $data['detail']);

        $this->assertPaymentsCount(0);
        $this->assertIdempotencyKeysCount(0);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badRequestProvider(): array
    {
        return [
            'broken json' => ['{"amount": 1250,'],
            'empty body' => [''],
        ];
    }

    #[DataProvider('badRequestProvider')]
    public function testBadRequest(string $payload): void
    {
        $response = $this->postJson($payload);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $content = $this->responseContent($response);
        $this->assertJson($content);

        $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('detail', $data);

        $this->assertPaymentsCount(0);
        $this->assertIdempotencyKeysCount(0);
    }

    public function testExtraField(): void
    {
        $response = $this->postJson(['amount' => 1250, 'currency' => Currency::UAH->value, 'foo' => 1]);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $content = $this->responseContent($response);
        $this->assertJson($content);

        $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('id', $data);
        $this->assertTrue(Uuid::isValid($data['id']));

        $this->assertPaymentsCount(1);
    }

    public function testInvariants(): void
    {
        $this->postJson(['amount' => 0, 'currency' => 'UAH']);
        $this->postJson(['amount' => -1250, 'currency' => 'UAH']);
        $this->postJson(['amount' => '1250', 'currency' => 'UAH']);
        $this->postJson(['amount' => 12.5, 'currency' => 'UAH']);

        $this->assertPaymentsCount(0);
        $this->assertIdempotencyKeysCount(0);
    }

    private function getPayment(string $id): Response
    {
        $this->client->request(
            method: 'GET',
            uri: "/payments/{$id}",
        );

        return $this->client->getResponse();
    }

    #[DataProvider('amounts')]
    public function testGetPaymentSuccessfully(int $amount, Currency $currency): void
    {
        $payment = $this->paymentService->create($this->getIdempotencyKeyValue(), $amount, $currency);
        $this->entityManager->clear();

        $getPayment = $this->getPayment((string) $payment->getId());

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);

        $content = $this->responseContent($getPayment);
        $this->assertJson($content);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame((string) $payment->getId(), $data['id']);
        $this->assertSame($amount, $data['amount']);
        $this->assertSame($currency->value, $data['currency']);
        $this->assertSame(PaymentStatus::PENDING->value, $data['status']);
        $this->assertArrayHasKey('createdAt', $data);
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeImmutable::ATOM, $data['createdAt']));
        $this->assertSame($data['createdAt'], $payment->getCreatedAt()->format(\DateTimeInterface::ATOM));
        $this->assertEqualsCanonicalizing(['id', 'amount', 'currency', 'status', 'createdAt'], array_keys($data));
    }

    public function testContract(): void
    {
        $amount = 1250;
        $currency = Currency::UAH;

        $response = $this->postJson([
            'amount' => $amount,
            'currency' => $currency->value,
        ]);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHasHeader('Location');

        $contentPost = $this->responseContent($response);
        $this->assertJson($contentPost);

        $dataPost = json_decode($contentPost, true, 512, JSON_THROW_ON_ERROR);

        $location = $response->headers->get('Location');
        $this->assertNotNull($location);
        $this->client->request('GET', $location);
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);

        $contentGet = $this->responseContent($this->client->getResponse());
        $this->assertJson($contentGet);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $dataGet = json_decode($contentGet, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame($dataPost, $dataGet);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidUuidsProvider(): array
    {
        return [
            'not exists uuid' => [(string) Uuid::v7()],
            'not a uuid' => ['abc'],
            'digits only' => ['123'],
            'uuid with extra char' => [(string) Uuid::v7().'d'],
            'uuid without hyphens' => [str_replace('-', '', (string) Uuid::v7())],
            'uuid long' => ['sadfasdfasdfasdfasdfasdfasdfasdfsfasdfasdfasdfasdfasdfasdfasdfsdfafsdfasd'],
        ];
    }

    #[DataProvider('invalidUuidsProvider')]
    public function testGetPaymentValidationErrors(string $id): void
    {
        $response = $this->getPayment($id);
        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $content = $this->responseContent($response);
        $this->assertJson($content);

        $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('detail', $data);
    }

    public function testPostPaymentByIdNotAllowed(): void
    {
        $id = (string) Uuid::v7();
        $this->client->request('POST', "/payments/{$id}");
        $this->assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
    }

    public function testGetPaymentWithUpperId(): void
    {
        $payment = $this->paymentService->create($this->getIdempotencyKeyValue(), 1250, Currency::USD);
        $this->entityManager->clear();

        $response = $this->getPayment(strtoupper((string) $payment->getId()));
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $content = $this->responseContent($response);
        $this->assertJson($content);

        $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame((string) $payment->getId(), $data['id']);
    }

    public function testMissingIdempotencyKeyHeader(): void
    {
        $response = $this->postJson([
            'amount' => 1250,
            'currency' => Currency::UAH->value,
        ], null, true);

        $this->assertIdempotencyKeyError($response);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidIdempotencyKeyProvider(): array
    {
        return [
            'empty string' => [''],
            '256 symbols' => [str_repeat('a', 256)],
            'with gap' => ['ab cd'],
            'gap on start' => [' abc'],
            'gap on finish' => ['abc '],
            'cyrillic' => ['ключ'],
        ];
    }

    #[DataProvider('invalidIdempotencyKeyProvider')]
    public function testInvalidIdempotencyKey(string $key): void
    {
        $response = $this->postJson([
            'amount' => 1250,
            'currency' => Currency::UAH->value,
        ], $key);

        $this->assertIdempotencyKeyError($response);
    }

    public function testInvalidIdempotencyKeyAndPayload(): void
    {
        $response = $this->postJson([
            'amount' => 0,
            'currency' => Currency::UAH->value,
        ], 'ab cd');

        $this->assertIdempotencyKeyError($response);
    }

    public function testMissingIdempotencyKeyAndWrongJson(): void
    {
        $response = $this->postJson('{"amount": 1250,', null, true);

        $this->assertIdempotencyKeyError($response);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validIdempotencyKeyProvider(): array
    {
        return [
            'one symbol' => ['a'],
            'max value' => [str_repeat('a', 255)],
        ];
    }

    #[DataProvider('validIdempotencyKeyProvider')]
    public function testValidIdempotencyKey(string $key): void
    {
        $this->postJson([
            'amount' => 1250,
            'currency' => Currency::UAH->value,
        ], $key);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $this->assertPaymentsCount(1);
        $this->assertIdempotencyKeysCount(1);
    }

    public function testCreatesIdempotencyKey(): void
    {
        $key = 'order-123';
        $response = $this->postJson(['amount' => 1250, 'currency' => Currency::UAH->value], $key);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $data = json_decode($this->responseContent($response), true, 512, JSON_THROW_ON_ERROR);
        $this->assertPaymentsCount(1);

        $idempotencyKeyDb = $this->idempotencyKeyRepository->findOneBy(['payment' => $data['id']]);
        $this->assertInstanceOf(IdempotencyKey::class, $idempotencyKeyDb);
        $this->assertSame($key, $idempotencyKeyDb->getIdempotencyKey());
        $this->assertSame($data['id'], (string) $idempotencyKeyDb->getPayment()->getId());

        $this->assertIdempotencyKeysCount(1);
    }

    public function testDifferentIdempotencyKeysAndSamePayload(): void
    {
        $responseFirst = $this->postJson(['amount' => 1250, 'currency' => Currency::UAH->value], 'order-123');
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');
        $dataFirst = json_decode($this->responseContent($responseFirst), true, 512, JSON_THROW_ON_ERROR);

        $responseSecond = $this->postJson(['amount' => 1250, 'currency' => Currency::UAH->value], 'order-321');
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');
        $dataSecond = json_decode($this->responseContent($responseSecond), true, 512, JSON_THROW_ON_ERROR);

        $this->assertNotSame($dataFirst['id'], $dataSecond['id']);

        $this->assertPaymentsCount(2);
        $this->assertIdempotencyKeysCount(2);
    }

    public function testDifferentCaseIdempotencyKeys(): void
    {
        $this->postJson(['amount' => 1250, 'currency' => Currency::UAH->value], 'ABC');
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $this->postJson(['amount' => 1250, 'currency' => Currency::UAH->value], 'abc');
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $this->assertPaymentsCount(2);
        $this->assertIdempotencyKeysCount(2);
    }

    public function testIdempotencyKeyIsNotConsumedAfterValidationError(): void
    {
        $key = 'K';

        $this->postJson(['amount' => 0, 'currency' => Currency::UAH->value], $key);

        $this->postJson(['amount' => 1250, 'currency' => Currency::UAH->value], $key);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $this->assertPaymentsCount(1);
        $this->assertIdempotencyKeysCount(1);
    }

    public function testIdempotencyKeyIsNotConsumedAfterInvalidJson(): void
    {
        $key = 'K';

        $this->postJson('{"amount": 1250,', $key);

        $this->postJson(['amount' => 1250, 'currency' => Currency::UAH->value], $key);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $this->assertPaymentsCount(1);
        $this->assertIdempotencyKeysCount(1);
    }

    #[DataProvider('amounts')]
    public function testRetryReturnsOriginalPayment(int $amount, Currency $currency): void
    {
        $key = 'abc';

        $responseFirst = $this->postJson(['amount' => $amount, 'currency' => $currency->value], $key);
        $dataFirst = json_decode($this->responseContent($responseFirst), true, 512, JSON_THROW_ON_ERROR);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $responseSecond = $this->postJson(['amount' => $amount, 'currency' => $currency->value], $key);
        $dataSecond = json_decode($this->responseContent($responseSecond), true, 512, JSON_THROW_ON_ERROR);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $this->assertSame($dataFirst, $dataSecond);
        $this->assertSame($responseFirst->headers->get('Location'), $responseSecond->headers->get('Location'));

        $this->assertPaymentsCount(1);
        $this->assertIdempotencyKeysCount(1);
    }

    public function testRetryIgnoresFieldOrder(): void
    {
        $key = 'abc';

        $responseFirst = $this->postJson('{"amount":1250,"currency":"UAH"}', $key);
        $dataFirst = json_decode($this->responseContent($responseFirst), true, 512, JSON_THROW_ON_ERROR);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $responseSecond = $this->postJson('{"currency":"UAH","amount":1250}', $key);
        $dataSecond = json_decode($this->responseContent($responseSecond), true, 512, JSON_THROW_ON_ERROR);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $this->assertSame($dataFirst['id'], $dataSecond['id']);

        $this->assertPaymentsCount(1);
        $this->assertIdempotencyKeysCount(1);
    }

    public function testRetryIgnoresExtraFields(): void
    {
        $amount = 1250;
        $currency = Currency::UAH->value;
        $key = 'abc';

        $responseFirst = $this->postJson(['amount' => $amount, 'currency' => $currency, 'foo' => 1], $key);
        $dataFirst = json_decode($this->responseContent($responseFirst), true, 512, JSON_THROW_ON_ERROR);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $responseSecond = $this->postJson(['amount' => $amount, 'currency' => $currency, 'foo' => 2], $key);
        $dataSecond = json_decode($this->responseContent($responseSecond), true, 512, JSON_THROW_ON_ERROR);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $this->assertSame($dataFirst['id'], $dataSecond['id']);

        $this->assertPaymentsCount(1);
        $this->assertIdempotencyKeysCount(1);
    }

    #[TestWith([1251, Currency::UAH], 'amount')]
    #[TestWith([1250, Currency::USD], 'currency')]
    public function testHttpConflictOnPayloadMismatch(int $amount, Currency $currency): void
    {
        $key = 'K';

        $responseFirst = $this->postJson(['amount' => 1250, 'currency' => Currency::UAH->value], $key);
        $dataPost = json_decode($this->responseContent($responseFirst), true, 512, JSON_THROW_ON_ERROR);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $response = $this->postJson(['amount' => $amount, 'currency' => $currency->value], $key);
        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $data = json_decode($this->responseContent($response), true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Idempotency-Key', $data['detail']);

        $this->assertPaymentsCount(1);
        $this->assertIdempotencyKeysCount(1);

        $location = $responseFirst->headers->get('Location');
        $this->assertNotNull($location);
        $this->client->request('GET', $location);
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);

        $contentGet = $this->responseContent($this->client->getResponse());
        $dataGet = json_decode($contentGet, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame($dataGet['amount'], $dataPost['amount']);
        $this->assertSame($dataGet['currency'], $dataPost['currency']);
    }

    public function testHttpConflictDoesNotLeakPaymentId(): void
    {
        $key = 'K';

        $responseFirst = $this->postJson(['amount' => 1250, 'currency' => Currency::UAH->value], $key);
        $dataFirst = json_decode($this->responseContent($responseFirst), true, 512, JSON_THROW_ON_ERROR);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $response = $this->postJson(['amount' => 1251, 'currency' => Currency::EUR->value], $key);
        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $data = json_decode($this->responseContent($response), true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($dataFirst['id'], $data['detail']);
    }

    public function testHttpRetrySucceedsAfterConflict(): void
    {
        $key = 'K';
        $payload = ['amount' => 1250, 'currency' => Currency::UAH->value];

        $responseFirst = $this->postJson($payload, $key);
        $dataFirst = json_decode($this->responseContent($responseFirst), true, 512, JSON_THROW_ON_ERROR);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $this->postJson(['amount' => 1251, 'currency' => Currency::EUR->value], $key);
        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $responseSecond = $this->postJson($payload, $key);
        $dataSecond = json_decode($this->responseContent($responseSecond), true, 512, JSON_THROW_ON_ERROR);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $this->assertSame($dataFirst, $dataSecond);

        $this->assertPaymentsCount(1);
        $this->assertIdempotencyKeysCount(1);
    }

    public function testHttpValidationFailsForReusedKeyWithInvalidPayload(): void
    {
        $key = 'K';

        $responseFirst = $this->postJson(['amount' => 1250, 'currency' => Currency::UAH->value], $key);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $response = $this->postJson(['amount' => 0, 'currency' => Currency::UAH->value], $key);
        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $data = json_decode($this->responseContent($response), true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('amount', $data['detail']);

        $this->assertPaymentsCount(1);
        $this->assertIdempotencyKeysCount(1);
    }
}
