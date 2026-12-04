<?php

declare(strict_types=1);

namespace App\Entity;

use App\ValueObject\IdempotencyKeyValue;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
class IdempotencyKey
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 255, unique: true)]
    private string $idempotencyKey;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $requestHash;

    #[ORM\ManyToOne(targetEntity: Payment::class)]
    #[ORM\JoinColumn(name: 'payment_id', referencedColumnName: 'id', nullable: false)]
    private Payment $payment;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(IdempotencyKeyValue $key, string $requestHash, Payment $payment)
    {
        if (1 !== preg_match('/^[0-9a-f]{64}\z/', $requestHash)) {
            throw new \InvalidArgumentException('Invalid payment fingerprint.');
        }

        $this->id = Uuid::v7();
        $this->idempotencyKey = $key->getValue();
        $this->requestHash = $requestHash;
        $this->payment = $payment;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getIdempotencyKey(): string
    {
        return $this->idempotencyKey;
    }

    public function getRequestHash(): string
    {
        return $this->requestHash;
    }

    public function getPayment(): Payment
    {
        return $this->payment;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
