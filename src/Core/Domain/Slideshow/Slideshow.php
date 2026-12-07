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
    /** Réglage noté avec une sélection limitée à la période (voir keepPosts()). */
    public const string POSTS_IN_PERIOD = 'postsInPeriod';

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
        $this->title = self::cleanTitle($title);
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
        $this->title = self::cleanTitle($title);
        $this->settings = $settings;
        $this->updatedAt = $now;
    }

    /**
     * Publications retenues remises en ordre (sans celles hors de la période réglée) : ni le titre ni la date de
     * modification ne changent.
     *
     * @param list<string> $posts identifiants publics, dans l'ordre de la sélection
     */
    public function keepPosts(array $posts): void
    {
        $this->settings = ['posts' => implode(',', $posts), self::POSTS_IN_PERIOD => true] + $this->settings;
    }

    /**
     * Sa sélection ne contient que des publications de sa période (diaporamas enregistrés depuis la v0.9.87 ; avant,
     * les publications cochées hors de la période y restaient).
     */
    public function hasPostsInPeriod(): bool
    {
        return true === ($this->settings[self::POSTS_IN_PERIOD] ?? null);
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Titre tel qu'il est enregistré : espaces réduits, longueur bornée.
     *
     * @throws \DomainException titre vide
     */
    public static function cleanTitle(string $title): string
    {
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');
        if ('' === $title) {
            throw new \DomainException('Donnez un titre au diaporama.');
        }

        return mb_substr($title, 0, self::MAX_TITLE_LENGTH);
    }
}
