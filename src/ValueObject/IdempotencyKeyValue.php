<?php

declare(strict_types=1);

namespace App\ValueObject;

final readonly class IdempotencyKeyValue
{
    public function __construct(
        private string $value,
    ) {
        if (1 !== preg_match('/^[\x21-\x7E]{1,255}\z/', $value)) {
            throw new \InvalidArgumentException('Invalid value.');
        }
    }

    public function getValue(): string
    {
        return $this->value;
    }
}
