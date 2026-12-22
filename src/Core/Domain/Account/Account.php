<?php

declare(strict_types=1);

namespace App\Core\Domain\Account;

use App\Core\Infrastructure\Doctrine\AccountRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Identité publique : compte local (domain = null) ou compte distant du fédivers.
 */
#[ORM\Entity(repositoryClass: AccountRepository::class)]
#[ORM\Table(name: 'accounts')]
#[ORM\UniqueConstraint(name: 'uniq_accounts_username_domain', columns: ['username', 'domain'])]
class Account
{
    /** Lettres minuscules, chiffres, point et tiret bas, comme Mastodon. */
    public const string USERNAME_PATTERN = '[a-z0-9_](?:[a-z0-9_.]{0,28}[a-z0-9_])?';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $bio = null;

    /** Langue de l'interface choisie par la personne ; null : celle de son navigateur (voir Language). */
    #[ORM\Column(length: 5, nullable: true, enumType: Language::class)]
    private ?Language $language = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $avatarPath = null;

    /** Photo déposée avant recadrage, gardée pour la recadrer plus tard. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $avatarSourcePath = null;

    /** Cadre choisi dans la photo source : « x,y,largeur,hauteur » en fractions de l'image. */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $avatarCrop = null;

    /** Image de couverture déposée ici (compte local, ou surcharge d'un compte distant). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $coverPath = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $coverSourcePath = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $coverCrop = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** Identifiant ActivityPub de l'acteur distant (null pour un compte local : il est calculé). */
    #[ORM\Column(length: 500, unique: true, nullable: true)]
    private ?string $apUri = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $inboxUrl = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $sharedInboxUrl = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $outboxUrl = null;

    /** Page de profil HTML du compte distant. */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $profileUrl = null;

    /** Photo de profil d'un compte distant (adresse sur son instance). */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $avatarUrl = null;

    /** Image de couverture d'un compte distant (adresse sur son instance). */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $coverUrl = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $publicKeyPem = null;

    /** Clé privée d'un compte local, chiffrée (voir Federation\Infrastructure\KeyVault). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $privateKeyEncrypted = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $fetchedAt = null;

    /** Compte distant : dernière lecture de son historique (outbox), à l'ouverture de son profil ou à l'abonnement. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $backfilledAt = null;

    /** Compte distant : nombres publiés par son instance (collections followers, following, outbox) ; null si inconnus. */
    #[ORM\Column(nullable: true)]
    private ?int $remoteFollowersCount = null;

    #[ORM\Column(nullable: true)]
    private ?int $remoteFollowingCount = null;

    #[ORM\Column(nullable: true)]
    private ?int $remotePostsCount = null;

    /** Listes des abonnés et abonnements réservées au titulaire et à ses abonnés. */
    #[ORM\Column(options: ['default' => false])]
    private bool $networkHidden = false;

    /** Demandes d'abonnement validées une à une par le titulaire (sinon acceptées d'office). */
    #[ORM\Column(options: ['default' => false])]
    private bool $manuallyApprovesFollowers = false;

    /**
     * Thème du profil public, vu par les visiteurs non connectés (« auto » : celui de leur appareil). Les personnes
     * connectées gardent leur propre thème.
     */
    #[ORM\Column(length: 16, enumType: Theme::class, options: ['default' => 'auto'])]
    private Theme $publicTheme = Theme::Auto;

    public function __construct(
        #[ORM\Column(length: 100)]
        private string $username,
        #[ORM\Column(length: 200)]
        private string $displayName,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $domain = null,
    ) {
        $this->id = Uuid::v7();
        $this->username = mb_strtolower($username);
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getDomain(): ?string
    {
        return $this->domain;
    }

    public function isLocal(): bool
    {
        return null === $this->domain;
    }

    public function getDisplayName(): string
    {
        return '' !== $this->displayName ? $this->displayName : $this->username;
    }

    public function getBio(): ?string
    {
        return $this->bio;
    }

    public function getAvatarPath(): ?string
    {
        return $this->avatarPath;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLanguage(): ?Language
    {
        return $this->language;
    }

    public function chooseLanguage(?Language $language): void
    {
        $this->language = $language;
    }

    public function updateProfile(string $displayName, ?string $bio): void
    {
        $this->displayName = trim($displayName);
        $bio = null !== $bio ? trim($bio) : null;
        $this->bio = '' === $bio ? null : $bio;
    }

    public function isNetworkHidden(): bool
    {
        return $this->networkHidden;
    }

    public function hideNetwork(bool $hidden): void
    {
        $this->networkHidden = $hidden;
    }

    public function getPublicTheme(): Theme
    {
        return $this->publicTheme;
    }

    public function choosePublicTheme(Theme $theme): void
    {
        $this->publicTheme = $theme;
    }

    public function manuallyApprovesFollowers(): bool
    {
        return $this->manuallyApprovesFollowers;
    }

    public function requireFollowApproval(bool $required): void
    {
        $this->manuallyApprovesFollowers = $required;
    }

    /**
     * Photo affichée, avec la photo source dont elle est le recadrage et ce cadre (null : cadrage automatique).
     */
    public function changeAvatar(?string $avatarPath, ?string $sourcePath = null, ?string $crop = null): void
    {
        $this->avatarPath = $avatarPath;
        $this->avatarSourcePath = $sourcePath;
        $this->avatarCrop = $crop;
    }

    public function getAvatarSourcePath(): ?string
    {
        return $this->avatarSourcePath;
    }

    public function getAvatarCrop(): ?string
    {
        return $this->avatarCrop;
    }

    public function getCoverPath(): ?string
    {
        return $this->coverPath;
    }

    public function changeCover(?string $coverPath, ?string $sourcePath = null, ?string $crop = null): void
    {
        $this->coverPath = $coverPath;
        $this->coverSourcePath = $sourcePath;
        $this->coverCrop = $crop;
    }

    public function getCoverSourcePath(): ?string
    {
        return $this->coverSourcePath;
    }

    public function getCoverCrop(): ?string
    {
        return $this->coverCrop;
    }

    /**
     * Initiales affichées quand le compte n'a pas de photo de profil.
     */
    public static function remote(string $username, string $domain, string $apUri): self
    {
        $account = new self($username, $username, mb_strtolower($domain));
        $account->apUri = $apUri;

        return $account;
    }

    /**
     * Met à jour un compte distant à partir de son acteur ActivityPub.
     */
    public function refreshRemote(
        string $displayName,
        ?string $bio,
        string $inboxUrl,
        ?string $sharedInboxUrl,
        ?string $outboxUrl,
        ?string $profileUrl,
        ?string $avatarUrl,
        ?string $publicKeyPem,
        \DateTimeImmutable $now,
        ?string $coverUrl = null,
    ): void {
        if ($this->isLocal()) {
            throw new \DomainException('Un compte local ne se met pas à jour depuis le fédivers.');
        }
        $this->displayName = mb_substr(trim($displayName), 0, 200);
        $bio = null !== $bio ? trim($bio) : null;
        $this->bio = '' === $bio ? null : $bio;
        $this->inboxUrl = $inboxUrl;
        $this->sharedInboxUrl = $sharedInboxUrl;
        $this->outboxUrl = $outboxUrl;
        $this->profileUrl = $profileUrl;
        $this->avatarUrl = $avatarUrl;
        $this->coverUrl = $coverUrl;
        $this->publicKeyPem = $publicKeyPem;
        $this->fetchedAt = $now;
    }

    public function getApUri(): ?string
    {
        return $this->apUri;
    }

    public function getInboxUrl(): ?string
    {
        return $this->inboxUrl;
    }

    /**
     * Boîte de réception où livrer : la boîte partagée de l'instance si elle existe.
     */
    public function getDeliveryInbox(): ?string
    {
        return $this->sharedInboxUrl ?? $this->inboxUrl;
    }

    public function getOutboxUrl(): ?string
    {
        return $this->outboxUrl;
    }

    public function getProfileUrl(): ?string
    {
        return $this->profileUrl;
    }

    public function getAvatarUrl(): ?string
    {
        return $this->avatarUrl;
    }

    public function getCoverUrl(): ?string
    {
        return $this->coverUrl;
    }

    public function getPublicKeyPem(): ?string
    {
        return $this->publicKeyPem;
    }

    public function getPrivateKeyEncrypted(): ?string
    {
        return $this->privateKeyEncrypted;
    }

    public function getFetchedAt(): ?\DateTimeImmutable
    {
        return $this->fetchedAt;
    }

    public function getBackfilledAt(): ?\DateTimeImmutable
    {
        return $this->backfilledAt;
    }

    public function markBackfilled(\DateTimeImmutable $now): void
    {
        $this->backfilledAt = $now;
    }

    /**
     * Compte distant : nombres d'abonnés, d'abonnements et de publications donnés par son instance (null si inconnus).
     */
    public function updateRemoteCounts(?int $followers, ?int $following, ?int $posts): void
    {
        $this->remoteFollowersCount = $followers;
        $this->remoteFollowingCount = $following;
        $this->remotePostsCount = $posts;
    }

    public function getRemoteFollowersCount(): ?int
    {
        return $this->remoteFollowersCount;
    }

    public function getRemoteFollowingCount(): ?int
    {
        return $this->remoteFollowingCount;
    }

    public function getRemotePostsCount(): ?int
    {
        return $this->remotePostsCount;
    }

    /**
     * Clés de signature d'un compte local, créées à la première fédération.
     */
    public function setKeys(string $publicKeyPem, string $privateKeyEncrypted): void
    {
        if (!$this->isLocal()) {
            throw new \DomainException('Seul un compte local possède une clé privée.');
        }
        $this->publicKeyPem = $publicKeyPem;
        $this->privateKeyEncrypted = $privateKeyEncrypted;
    }

    /**
     * « camille » pour un compte local, « camille@pixelfed.social » pour un compte distant.
     */
    public function getAcct(): string
    {
        return $this->isLocal() ? $this->username : $this->username.'@'.$this->domain;
    }

    public function getInitials(): string
    {
        $words = preg_split('/[\s._-]+/u', $this->getDisplayName(), -1, \PREG_SPLIT_NO_EMPTY) ?: [$this->username];
        $initials = '';
        foreach (\array_slice($words, 0, 2) as $word) {
            $initials .= mb_strtoupper(mb_substr($word, 0, 1));
        }

        return $initials;
    }

    /**
     * Teinte stable (0-359) pour le dégradé de l'avatar par défaut.
     */
    public function getHue(): int
    {
        return hexdec(substr(hash('crc32b', $this->username.'@'.$this->domain), 0, 4)) % 360;
    }
}
