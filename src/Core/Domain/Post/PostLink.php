<?php

declare(strict_types=1);

namespace App\Core\Domain\Post;

use App\Core\Infrastructure\Doctrine\PostLinkRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Lien secret vers une publication, pour la montrer à des personnes sans compte : sa clé, longue et aléatoire, ouvre
 * une page en lecture seule (photos, vidéos, légende, téléchargement des originaux) jusqu'à son expiration, quelle
 * que soit la visibilité de la publication. Révoqué, il est supprimé.
 */
#[ORM\Entity(repositoryClass: PostLinkRepository::class)]
#[ORM\Table(name: 'post_links')]
#[ORM\UniqueConstraint(name: 'uniq_post_links_key', columns: ['access_key'])]
#[ORM\Index(name: 'idx_post_links_post_expires', columns: ['post_id', 'expires_at'])]
#[ORM\Index(name: 'idx_post_links_expires', columns: ['expires_at'])]
class PostLink
{
    /** Durées proposées, en jours. */
    public const array DURATIONS = [1, 7, 30, 90];
    public const int DEFAULT_DURATION = 7;
    /** Liens actifs au plus par publication. */
    public const int MAX_PER_POST = 20;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(name: 'access_key', length: 32)]
    private string $key;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column]
    private int $views = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastViewedAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Post $post,
        int $days,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
        if (!\in_array($days, self::DURATIONS, true)) {
            throw new \DomainException('Choisissez une durée proposée pour le lien.');
        }
        $this->id = Uuid::v7();
        $this->key = bin2hex(random_bytes(16));
        $this->expiresAt = $createdAt->modify(\sprintf('+%d days', $days));
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getPublicId(): string
    {
        return $this->id->toBase58();
    }

    public function getPost(): Post
    {
        return $this->post;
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

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return $this->expiresAt <= $now;
    }

    public function getViews(): int
    {
        return $this->views;
    }

    public function getLastViewedAt(): ?\DateTimeImmutable
    {
        return $this->lastViewedAt;
    }

    public function recordView(\DateTimeImmutable $now): void
    {
        ++$this->views;
        $this->lastViewedAt = $now;
    }
}
