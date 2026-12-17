<?php

declare(strict_types=1);

namespace App\Core\Domain\Story;

/**
 * Sticker posé sur une story, placé comme un texte (StoryText) : x et y (0 à 1) situent son centre, rotation en
 * degrés. size est la hauteur des lettres (stickers de texte) ou la largeur de l'image, en part de la largeur du cadre.
 * Une image vient d'une bibliothèque libre (source, ref) ; une fois copiée sur l'instance, path est son fichier
 * public, avec son crédit (titre, auteur, licence), ses proportions (hauteur / largeur) et animated pour un GIF animé.
 */
final readonly class StorySticker
{
    public const array SOURCES = ['openverse', 'openmoji'];
    public const float MIN_SIZE = 0.03;
    public const float MAX_SIZE = 0.9;

    private function __construct(
        public StickerKind $kind,
        public string $content,
        public float $x,
        public float $y,
        public float $size,
        public float $rotation,
        public ?string $source = null,
        public ?string $ref = null,
        public ?string $path = null,
        public ?string $credit = null,
        public float $ratio = 1.0,
        public bool $animated = false,
    ) {
    }

    public static function create(StickerKind $kind, string $content, float $x = 0.5, float $y = 0.5, ?float $size = null, float $rotation = 0.0, ?string $source = null, ?string $ref = null): ?self
    {
        $content = trim((string) preg_replace('/\s+/u', ' ', $content));
        $content = match ($kind) {
            StickerKind::Emoji => 1 === preg_match('/^\S{1,16}$/u', $content) && 1 !== preg_match('/[\p{L}\p{N}]/u', $content) ? $content : '',
            StickerKind::Mention => 1 === preg_match('/^@?([A-Za-z0-9_](?:[A-Za-z0-9_.\-]{0,98}[A-Za-z0-9_])?(?:@[a-z0-9\-]+(?:\.[a-z0-9\-]+)+)?)$/i', $content, $m) ? '@'.$m[1] : '',
            StickerKind::Hashtag => 1 === preg_match('/^#?([\p{L}\p{N}_]{1,50})$/u', $content, $m) ? '#'.$m[1] : '',
            StickerKind::Clock => 1 === preg_match('/^([01]?\d|2[0-3])[:h]([0-5]\d)$/', $content, $m) ? \sprintf('%02d:%s', (int) $m[1], $m[2]) : '',
            StickerKind::Location => mb_substr($content, 0, 60),
            StickerKind::Image => '',
        };
        if (StickerKind::Image === $kind) {
            if (!\in_array($source, self::SOURCES, true) || null === $ref || 1 !== preg_match('/^[0-9A-Za-z-]{1,64}$/', $ref)) {
                return null;
            }
        } elseif ('' === $content) {
            return null;
        }
        $size ??= StickerKind::Image === $kind || StickerKind::Emoji === $kind ? 0.3 : 0.06;

        return new self(
            $kind,
            $content,
            max(0.0, min(1.0, $x)),
            max(0.0, min(1.0, $y)),
            max(self::MIN_SIZE, min(self::MAX_SIZE, $size)),
            round(fmod(fmod($rotation, 360.0) + 540.0, 360.0) - 180.0, 1),
            StickerKind::Image === $kind ? $source : null,
            StickerKind::Image === $kind ? $ref : null,
        );
    }

    /**
     * Sticker lu depuis le JSON de l'éditeur ou de la base. Le fichier d'une image (path, crédit…) n'est repris que
     * depuis la base ($trusted) : celui du navigateur est ignoré, l'image sera copiée par le serveur.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data, bool $trusted = false): ?self
    {
        $string = static fn (string $key): ?string => isset($data[$key]) && \is_scalar($data[$key]) ? (string) $data[$key] : null;
        $number = static fn (string $key): ?float => isset($data[$key]) && is_numeric($data[$key]) && is_finite((float) $data[$key]) ? (float) $data[$key] : null;
        $kind = StickerKind::tryFrom((string) $string('kind'));
        if (null === $kind) {
            return null;
        }
        $sticker = self::create($kind, (string) $string('content'), $number('x') ?? 0.5, $number('y') ?? 0.5, $number('size'), $number('rotation') ?? 0.0, $string('source'), $string('ref'));
        if ($sticker instanceof self && $trusted && StickerKind::Image === $kind && null !== $string('path')) {
            return $sticker->stored($string('path'), (string) $string('credit'), $number('ratio') ?? 1.0, true === ($data['animated'] ?? false));
        }

        return $sticker;
    }

    /**
     * Image copiée sur l'instance.
     */
    public function stored(string $path, string $credit, float $ratio, bool $animated): self
    {
        return new self($this->kind, $this->content, $this->x, $this->y, $this->size, $this->rotation, $this->source, $this->ref, $path, mb_substr($credit, 0, 300), max(0.05, min(20.0, $ratio)), $animated);
    }

    /**
     * Image pas encore copiée sur l'instance ?
     */
    public function needsFile(): bool
    {
        return StickerKind::Image === $this->kind && null === $this->path;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'type' => 'sticker',
            'kind' => $this->kind->value,
            'content' => $this->content,
            'x' => round($this->x, 4),
            'y' => round($this->y, 4),
            'size' => round($this->size, 4),
            'rotation' => $this->rotation,
        ];
        if (StickerKind::Image === $this->kind) {
            $data += ['source' => $this->source, 'ref' => $this->ref, 'path' => $this->path, 'credit' => $this->credit, 'ratio' => round($this->ratio, 4), 'animated' => $this->animated];
        }

        return $data;
    }
}
