<?php

declare(strict_types=1);

namespace App\Core\Domain\Slideshow;

use App\Core\Domain\Account\Account;
use App\Core\Infrastructure\Doctrine\SlideshowRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Diaporama enregistré par un compte : un titre et ses réglages (période, filtres, publications cochées, musique…),
 * gardés tels que l'écran de réglage les a produits. Il se relance tel quel, et peut être partagé.
 */
#[ORM\Entity(repositoryClass: SlideshowRepository::class)]
#[ORM\Table(name: 'slideshows')]
#[ORM\Index(name: 'idx_slideshows_owner', columns: ['owner_id'])]
class Slideshow
{
    public const int MAX_TITLE_LENGTH = 100;
    public const int MAX_PER_ACCOUNT = 100;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 100)]
    private string $title;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /**
     * @param array<string, mixed> $settings
     */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Account $owner,
        string $title,
        #[ORM\Column(type: Types::JSON)]
        private array $settings,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
        $this->updatedAt = $this->createdAt;
        $this->title = $this->cleanTitle($title);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getPublicId(): string
    {
        return $this->id->toBase58();
    }

    public function getOwner(): Account
    {
        return $this->owner;
    }

    public function isOwnedBy(?Account $account): bool
    {
        return $account instanceof Account && $account->getId()->equals($this->owner->getId());
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettings(): array
    {
        return $this->settings;
    }

    /**
     * @param array<string, mixed> $settings
     */
    public function change(string $title, array $settings, \DateTimeImmutable $now): void
    {
        $this->title = $this->cleanTitle($title);
        $this->settings = $settings;
        $this->updatedAt = $now;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private function cleanTitle(string $title): string
    {
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');
        if ('' === $title) {
            throw new \DomainException('Donnez un titre au diaporama.');
        }

        return mb_substr($title, 0, self::MAX_TITLE_LENGTH);
    }
}
