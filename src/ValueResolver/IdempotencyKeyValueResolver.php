<?php

declare(strict_types=1);

namespace App\ValueResolver;

use App\ValueObject\IdempotencyKeyValue;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class IdempotencyKeyValueResolver implements ValueResolverInterface
{
    /**
     * @return iterable<IdempotencyKeyValue>
     */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if (IdempotencyKeyValue::class !== $argument->getType()) {
            return [];
        }

        $value = $request->headers->get('idempotency-key');
        if (null === $value) {
            throw new BadRequestHttpException('The Idempotency-Key is required.');
        }

        try {
            $key = new IdempotencyKeyValue($value);
        } catch (\InvalidArgumentException $e) {
            throw new BadRequestHttpException(message: 'The Idempotency-Key is invalid.', previous: $e);
        }

        return [$key];
    }
}
