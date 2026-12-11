<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Enum\Currency;
use App\Service\RequestFingerprint;
use PHPUnit\Framework\TestCase;

class RequestFingerprintTest extends TestCase
{
    private RequestFingerprint $requestFingerprint;

    protected function setUp(): void
    {
        $this->requestFingerprint = new RequestFingerprint();
    }

    public function testDeterminism(): void
    {
        $amount = 1250;
        $currency = Currency::UAH;

        $this->assertSame($this->requestFingerprint->hash($amount, $currency), $this->requestFingerprint->hash($amount, $currency));
    }

    public function testDifferentAmount(): void
    {
        $currency = Currency::USD;

        $this->assertNotSame($this->requestFingerprint->hash(1250, $currency), $this->requestFingerprint->hash(1251, $currency));
    }

    public function testDifferentCurrency(): void
    {
        $amount = 1250;

        $this->assertNotSame($this->requestFingerprint->hash($amount, Currency::UAH), $this->requestFingerprint->hash($amount, Currency::EUR));
    }

    public function testFormat(): void
    {
        $hash = $this->requestFingerprint->hash(1250, Currency::UAH);

        $this->assertSame(64, strlen($hash));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}\z/', $hash);
    }

    public function testEtalonValue(): void
    {
        $this->assertSame('92b99ead3abee43b7fce204e3528badfabda043af778c213456db59d91bdf50f', $this->requestFingerprint->hash(1250, Currency::UAH));
    }
}
