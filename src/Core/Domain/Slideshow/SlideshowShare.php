<?php

declare(strict_types=1);

namespace App\Core\Domain\Slideshow;

use App\Core\Domain\Account\Account;
use App\Core\Infrastructure\Doctrine\SlideshowShareRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Diaporama partagé avec un compte, d'ici ou du fédivers. Partager vaut autorisation : la personne voit toutes les
 * photos et vidéos du diaporama, quelle que soit leur visibilité. Sa clé, longue et aléatoire, ouvre le diaporama
 * sans se connecter : elle est envoyée en message privé à un compte du fédivers.
 */
#[ORM\Entity(repositoryClass: SlideshowShareRepository::class)]
#[ORM\Table(name: 'slideshow_shares')]
#[ORM\UniqueConstraint(name: 'uniq_slideshow_shares_recipient', columns: ['slideshow_id', 'recipient_id'])]
#[ORM\UniqueConstraint(name: 'uniq_slideshow_shares_key', columns: ['access_key'])]
#[ORM\Index(name: 'idx_slideshow_shares_recipient', columns: ['recipient_id'])]
class SlideshowShare
{
    public const int MAX_PER_SLIDESHOW = 100;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(name: 'access_key', length: 32)]
    private string $key;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Slideshow $slideshow,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Account $recipient,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
        if ($slideshow->isOwnedBy($recipient)) {
            throw new \DomainException('Ce diaporama est déjà le vôtre.');
        }
        $this->id = Uuid::v7();
        $this->key = bin2hex(random_bytes(16));
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getPublicId(): string
    {
        return $this->id->toBase58();
    }

    public function getSlideshow(): Slideshow
    {
        return $this->slideshow;
    }

    public function getRecipient(): Account
    {
        return $this->recipient;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function opensWith(string $key): bool
    {
        return hash_equals($this->key, $key);
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
