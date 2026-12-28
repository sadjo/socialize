<?php

declare(strict_types=1);

namespace App\Import\Instagram\Domain;

use App\Core\Domain\Account\Account;
use App\Import\Instagram\Infrastructure\Doctrine\ImportItemRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Un élément de l'archive (publication ou story), avec son JSON d'origine pour pouvoir le retraiter.
 */
#[ORM\Entity(repositoryClass: ImportItemRepository::class)]
#[ORM\Table(name: 'instagram_import_items')]
#[ORM\UniqueConstraint(name: 'uniq_instagram_items_import_fingerprint', columns: ['import_id', 'fingerprint'])]
#[ORM\Index(name: 'idx_instagram_items_account_fingerprint', columns: ['account_id', 'fingerprint'])]
#[ORM\Index(name: 'idx_instagram_items_import_status', columns: ['import_id', 'status', 'taken_at'])]
class ImportItem
{
    /** Choix « tous les abonnés », sans groupe (voir groupChoice). */
    public const string GROUP_ALL = 'all';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 20, enumType: ItemStatus::class)]
    private ItemStatus $status = ItemStatus::Pending;

    /** Choix fait pour cet élément ; null : celui de tout l'import. */
    #[ORM\Column(length: 20, nullable: true, enumType: Placement::class)]
    private ?Placement $choice = null;

    /**
     * Groupe d'abonnés d'une publication importée « Abonnés seulement » : null pour le groupe par défaut de l'import,
     * GROUP_ALL pour tous les abonnés, sinon l'identifiant public d'un groupe du compte.
     */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $groupChoice = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $message = null;

    /**
     * Publication déjà présente sur le compte qui semble être la même (repost entre Instagram et Facebook,
     * envoi depuis Socialize) : l'élément est proposé « Ne pas importer », sauf choix contraire.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $probableDuplicate = false;

    /** La publication existante en question (null si elle a été publiée ailleurs, sur un compte Mastodon). */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?Uuid $duplicateOf = null;

    /**
     * Regroupement des publications d'un même jour en un carrousel : chaque membre désigne la plus ancienne (la
     * « tête »), qui porte la légende choisie et devient la seule publication créée.
     */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?Uuid $groupLead = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $groupCaption = null;

    /** Publication ou story créée. */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?Uuid $targetId = null;

    /**
     * @param list<string>          $mediaUris chemins des médias dans l'archive, dans l'ordre du carrousel
     * @param array<string, string> $exif      métadonnées de l'archive (appareil, position…)
     * @param array<mixed>          $raw       JSON d'origine de l'élément
     */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private InstagramImport $import,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Account $account,
        #[ORM\Column(length: 20, enumType: ItemKind::class)]
        private ItemKind $kind,
        #[ORM\Column(length: 64)]
        private string $fingerprint,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $takenAt,
        #[ORM\Column(type: Types::TEXT)]
        private string $caption,
        #[ORM\Column(type: Types::JSON)]
        private array $mediaUris,
        #[ORM\Column(type: Types::JSON)]
        private array $exif,
        #[ORM\Column(type: Types::JSON)]
        private array $raw,
    ) {
        $this->id = Uuid::v7();
        // Une publication archivée sur Instagram est proposée dans les archives.
        if (ItemKind::ArchivedPost === $kind) {
            $this->choice = Placement::Archive;
        }
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getPublicId(): string
    {
        return $this->id->toBase58();
    }

    public function getImport(): InstagramImport
    {
        return $this->import;
    }

    public function getKind(): ItemKind
    {
        return $this->kind;
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    public function getTakenAt(): \DateTimeImmutable
    {
        return $this->takenAt;
    }

    public function getCaption(): string
    {
        return $this->caption;
    }

    /**
     * @return list<string>
     */
    public function getMediaUris(): array
    {
        return $this->mediaUris;
    }

    public function hasVideo(): bool
    {
        return array_any($this->mediaUris, static fn (string $uri): bool => (bool) preg_match('/\.(mp4|mov|webm)$/i', $uri));
    }

    /**
     * @return array<string, string>
     */
    public function getExif(): array
    {
        return $this->exif;
    }

    /**
     * @return array<mixed>
     */
    public function getRaw(): array
    {
        return $this->raw;
    }

    public function getStatus(): ItemStatus
    {
        return $this->status;
    }

    public function getChoice(): ?Placement
    {
        return $this->choice;
    }

    public function choose(?Placement $choice): void
    {
        if (ItemStatus::Pending !== $this->status) {
            return;
        }
        $this->choice = $choice;
    }

    public function getGroupChoice(): ?string
    {
        return $this->groupChoice;
    }

    public function chooseGroup(?string $groupChoice): void
    {
        if (ItemStatus::Pending !== $this->status) {
            return;
        }
        $this->groupChoice = null !== $groupChoice && '' !== $groupChoice ? mb_substr($groupChoice, 0, 40) : null;
    }

    /**
     * Choix effectif : celui de l'élément, sinon celui de l'import.
     */
    public function placement(): Placement
    {
        return $this->choice ?? $this->import->getPlacement();
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    public function getTargetId(): ?Uuid
    {
        return $this->targetId;
    }

    /**
     * Semble déjà présente : proposée « Ne pas importer » (le choix reste modifiable avant l'import).
     *
     * @param Uuid|null $post publication existante, null si elle a été publiée ailleurs (compte Mastodon)
     */
    public function markProbableDuplicate(?Uuid $post, string $message): void
    {
        if (ItemStatus::Pending !== $this->status) {
            return;
        }
        $this->probableDuplicate = true;
        $this->duplicateOf = $post;
        $this->choice = Placement::Skip;
        $this->message = mb_substr($message, 0, 500);
    }

    public function isProbableDuplicate(): bool
    {
        return $this->probableDuplicate;
    }

    public function getDuplicateOf(): ?Uuid
    {
        return $this->duplicateOf;
    }

    /**
     * Tête d'un regroupement : ses médias puis ceux des membres forment une seule publication, avec cette légende.
     */
    public function leadGroup(string $caption): void
    {
        $this->groupLead = null;
        $this->groupCaption = trim($caption);
    }

    /**
     * Membre d'un regroupement : importé avec la tête, dans la même publication.
     */
    public function joinGroup(self $lead): void
    {
        $this->groupLead = $lead->getId();
        $this->groupCaption = null;
    }

    public function leaveGroup(): void
    {
        $this->groupLead = null;
        $this->groupCaption = null;
    }

    public function isGroupLead(): bool
    {
        return null !== $this->groupCaption;
    }

    public function isGroupMember(): bool
    {
        return $this->groupLead instanceof Uuid;
    }

    public function getGroupLead(): ?Uuid
    {
        return $this->groupLead;
    }

    public function getGroupCaption(): ?string
    {
        return $this->groupCaption;
    }

    public function imported(Uuid $targetId, ?string $message = null): void
    {
        $this->status = ItemStatus::Imported;
        $this->targetId = $targetId;
        $this->message = $message;
    }

    /**
     * Publiée ailleurs que sur l'instance (compte Mastodon piloté d'ici) : rien à relier ici.
     */
    public function importedElsewhere(string $message): void
    {
        $this->status = ItemStatus::Imported;
        $this->targetId = null;
        $this->message = mb_substr($message, 0, 500);
    }

    public function skip(ItemStatus $status, string $message): void
    {
        $this->status = $status;
        $this->message = mb_substr($message, 0, 500);
    }
}
