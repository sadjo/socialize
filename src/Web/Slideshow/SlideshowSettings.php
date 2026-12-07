<?php

declare(strict_types=1);

namespace App\Web\Slideshow;

use App\Core\Domain\Post\Post;
use App\Core\Domain\Post\Visibility;

/**
 * Réglages d'un diaporama, lus dans le formulaire de l'écran de réglage.
 */
final readonly class SlideshowSettings
{
    public const string MEDIA_ALL = 'all';
    public const string MEDIA_PHOTOS = 'photos';
    public const string MEDIA_VIDEOS = 'videos';

    public const string ORDER_OLDEST = 'oldest';
    public const string ORDER_NEWEST = 'newest';
    public const string ORDER_RANDOM = 'random';

    public const string FRAMING_FIT = 'fit';
    public const string FRAMING_FILL = 'fill';

    public const int MIN_PHOTO_DURATION = 3;
    public const int MAX_PHOTO_DURATION = 20;
    public const int DEFAULT_PHOTO_DURATION = 6;

    /** Préfixe d'un groupe dans le filtre de visibilité (« group:<identifiant public> »). */
    public const string GROUP_PREFIX = 'group:';

    /**
     * @param list<string>      $posts        identifiants publics des publications choisies
     * @param list<string>|null $visibilities visibilités retenues (valeurs de Visibility, ou GROUP_PREFIX suivi de
     *                                        l'identifiant public d'un groupe) ; null : toutes
     */
    public function __construct(
        public array $posts,
        public ?\DateTimeImmutable $from = null,
        public ?\DateTimeImmutable $to = null,
        public string $media = self::MEDIA_ALL,
        public string $order = self::ORDER_OLDEST,
        public int $photoDuration = self::DEFAULT_PHOTO_DURATION,
        public bool $allMedia = true,
        public bool $captions = true,
        public bool $postMusic = true,
        public bool $loop = false,
        public string $framing = self::FRAMING_FIT,
        public ?array $visibilities = null,
    ) {
    }

    /**
     * @param array{posts: ?string, from: ?\DateTimeImmutable, to: ?\DateTimeImmutable, media: string, order: string, photoDuration: int, allMedia: bool, captions: bool, postMusic: bool, loop: bool, framing: string, visibility: list<string>} $data
     */
    public static function fromForm(array $data): self
    {
        return new self(
            posts: self::postIds($data['posts']),
            from: $data['from'],
            to: $data['to'],
            media: $data['media'],
            order: $data['order'],
            photoDuration: max(self::MIN_PHOTO_DURATION, min(self::MAX_PHOTO_DURATION, $data['photoDuration'])),
            allMedia: $data['allMedia'],
            captions: $data['captions'],
            postMusic: $data['postMusic'],
            loop: $data['loop'],
            framing: $data['framing'],
            visibilities: $data['visibility'],
        );
    }

    /**
     * Données du formulaire prêtes à être enregistrées avec un diaporama (JSON) : dates au format AAAA-MM-JJ, sans
     * le titre (gardé à part).
     *
     * @param array<string, mixed> $values données du formulaire SlideshowType
     *
     * @return array<string, mixed>
     */
    public static function toStored(array $values): array
    {
        unset($values['title'], $values['share']);
        foreach (['from', 'to'] as $date) {
            $values[$date] = ($values[$date] ?? null) instanceof \DateTimeInterface ? $values[$date]->format('Y-m-d') : null;
        }

        return $values;
    }

    /**
     * Données du formulaire SlideshowType d'un diaporama enregistré (l'inverse de toStored()).
     *
     * @param array<string, mixed> $stored
     *
     * @return array<string, mixed>
     */
    public static function fromStored(array $stored, string $title): array
    {
        foreach (['from', 'to'] as $date) {
            $day = $stored[$date] ?? null;
            $stored[$date] = \is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? new \DateTimeImmutable($day) : null;
        }

        return ['title' => $title] + $stored;
    }

    /**
     * Réglages d'un diaporama enregistré, pour le lecteur.
     *
     * @param array<string, mixed> $stored
     */
    public static function fromSaved(array $stored): self
    {
        $string = static fn (string $key, string $default): string => \is_string($stored[$key] ?? null) ? $stored[$key] : $default;
        $bool = static fn (string $key, bool $default): bool => \is_bool($stored[$key] ?? null) ? $stored[$key] : $default;
        $data = self::fromStored($stored, '');
        $visibility = $stored['visibility'] ?? null;

        return new self(
            posts: self::postIds($stored['posts'] ?? null),
            from: $data['from'] instanceof \DateTimeImmutable ? $data['from'] : null,
            to: $data['to'] instanceof \DateTimeImmutable ? $data['to'] : null,
            media: $string('media', self::MEDIA_ALL),
            order: $string('order', self::ORDER_OLDEST),
            photoDuration: max(self::MIN_PHOTO_DURATION, min(self::MAX_PHOTO_DURATION, \is_int($stored['photoDuration'] ?? null) ? $stored['photoDuration'] : self::DEFAULT_PHOTO_DURATION)),
            allMedia: $bool('allMedia', true),
            captions: $bool('captions', true),
            postMusic: $bool('postMusic', true),
            loop: $bool('loop', false),
            framing: $string('framing', self::FRAMING_FIT),
            visibilities: \is_array($visibility) ? array_values(array_filter($visibility, \is_string(...))) : null,
        );
    }

    /**
     * Musique de fond d'un diaporama enregistré : identifiant Openverse et départ, en secondes.
     *
     * @param array<string, mixed> $stored
     *
     * @return array{track: ?string, start: int}
     */
    public static function savedMusic(array $stored): array
    {
        $music = \is_array($stored['music'] ?? null) ? $stored['music'] : [];

        return [
            'track' => \is_string($music['track'] ?? null) && '' !== $music['track'] ? $music['track'] : null,
            'start' => is_numeric($music['start'] ?? null) ? (int) $music['start'] : 0,
        ];
    }

    /**
     * Identifiants publics des publications cochées, lus dans le champ caché (séparés par des virgules).
     *
     * @return list<string>
     */
    public static function postIds(mixed $field): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), explode(',', \is_string($field) ? $field : '')), static fn (string $id): bool => '' !== $id)));
    }

    /**
     * La publication a une des visibilités retenues (publique, abonnés…). Réservée à des groupes : retenue si l'un de
     * ses groupes est coché (ou « Groupes », tous les groupes) ; sans plus aucun groupe, elle n'est visible que par
     * son autrice ou son auteur et suit le choix « Privé ».
     *
     * @param list<string> $groups identifiants publics des groupes auxquels la publication est réservée
     */
    public function hasVisibility(Visibility $visibility, array $groups = []): bool
    {
        if (null === $this->visibilities) {
            return true;
        }
        if (Visibility::Groups !== $visibility) {
            return \in_array($visibility->value, $this->visibilities, true);
        }
        if ([] === $groups) {
            return \in_array(Visibility::Private->value, $this->visibilities, true);
        }
        if (\in_array(Visibility::Groups->value, $this->visibilities, true)) {
            return true;
        }

        return array_any($groups, fn (string $group): bool => \in_array(self::GROUP_PREFIX.$group, $this->visibilities, true));
    }

    /**
     * La date de publication est dans la période choisie (bornes comprises, au jour près).
     */
    /**
     * Publications cochées (dans l'ordre de la sélection) qui sont de la période réglée, parmi celles trouvées.
     *
     * @param list<Post> $found publications cochées encore présentes
     *
     * @return list<string>
     */
    public static function inPeriodOnly(self $settings, array $found): array
    {
        $kept = [];
        foreach ($found as $post) {
            if ($settings->inPeriod($post->getPublishedAt())) {
                $kept[$post->getPublicId()] = true;
            }
        }

        return array_values(array_filter($settings->posts, static fn (string $id): bool => isset($kept[$id])));
    }

    public function inPeriod(\DateTimeImmutable $publishedAt): bool
    {
        $day = $publishedAt->format('Y-m-d');

        return (!$this->from instanceof \DateTimeImmutable || $day >= $this->from->format('Y-m-d'))
            && (!$this->to instanceof \DateTimeImmutable || $day <= $this->to->format('Y-m-d'));
    }
}
