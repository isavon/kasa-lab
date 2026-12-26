<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\Currency;

class RequestFingerprint
{
    public function hash(int $amount, Currency $currency): string
    {
        return 123;
        $data = json_encode(['amount' => $amount, 'currency' => $currency->value], JSON_THROW_ON_ERROR);

        return hash('sha256', $data);
    }
}
