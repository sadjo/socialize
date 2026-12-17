<?php

declare(strict_types=1);

namespace App\Core\Domain\Story;

/**
 * Texte posé sur une story. Position et taille sont relatives au cadre 9:16 de la story, pour un rendu identique
 * quelle que soit la taille de l'écran : x et y (0 à 1) placent le centre du texte, size est la hauteur des lettres
 * en part de la largeur du cadre, rotation est en degrés.
 */
final readonly class StoryText
{
    public const int MAX_LENGTH = 200;
    public const float MIN_SIZE = 0.03;
    public const float MAX_SIZE = 0.25;
    public const float DEFAULT_SIZE = 0.07;

    private function __construct(
        public string $content,
        public StoryFont $font,
        public string $color,
        public TextBackground $background,
        public TextAlign $align,
        public float $x,
        public float $y,
        public float $size,
        public float $rotation,
    ) {
    }

    public static function create(string $content, StoryFont $font = StoryFont::Classic, string $color = '#ffffff', TextBackground $background = TextBackground::None, TextAlign $align = TextAlign::Center, float $x = 0.5, float $y = 0.5, float $size = self::DEFAULT_SIZE, float $rotation = 0.0): ?self
    {
        // Retours à la ligne gardés (texte sur plusieurs lignes), espaces superflus et caractères de contrôle retirés
        // (pas les caractères de format : le liant des emojis composés en est un).
        $content = (string) preg_replace(['/\r\n?/', '/\t/', '/[^\P{Cc}\n]/u', '/ {2,}/', '/\n{3,}/'], ["\n", ' ', '', ' ', "\n\n"], $content);
        $content = trim(mb_substr(trim($content), 0, self::MAX_LENGTH));
        if ('' === $content) {
            return null;
        }
        $color = strtolower($color);

        return new self(
            $content,
            $font,
            1 === preg_match('/^#[0-9a-f]{6}$/', $color) ? $color : '#ffffff',
            $background,
            $align,
            self::clamp($x, 0.0, 1.0),
            self::clamp($y, 0.0, 1.0),
            self::clamp($size, self::MIN_SIZE, self::MAX_SIZE),
            // Angle ramené entre -180 et 180 degrés.
            round(fmod(fmod($rotation, 360.0) + 540.0, 360.0) - 180.0, 1),
        );
    }

    /**
     * Texte lu depuis le JSON de l'éditeur ; valeurs inconnues remplacées par celles par défaut.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $string = static fn (string $key): string => isset($data[$key]) && \is_scalar($data[$key]) ? (string) $data[$key] : '';
        $number = static fn (string $key, float $default): float => isset($data[$key]) && is_numeric($data[$key]) && is_finite((float) $data[$key]) ? (float) $data[$key] : $default;

        return self::create(
            $string('content'),
            StoryFont::tryFrom($string('font')) ?? StoryFont::Classic,
            '' !== $string('color') ? $string('color') : '#ffffff',
            TextBackground::tryFrom($string('background')) ?? TextBackground::None,
            TextAlign::tryFrom($string('align')) ?? TextAlign::Center,
            $number('x', 0.5),
            $number('y', 0.5),
            $number('size', self::DEFAULT_SIZE),
            $number('rotation', 0.0),
        );
    }

    /**
     * @return array{type: string, content: string, font: string, color: string, background: string, align: string, x: float, y: float, size: float, rotation: float}
     */
    public function toArray(): array
    {
        return [
            'type' => 'text',
            'content' => $this->content,
            'font' => $this->font->value,
            'color' => $this->color,
            'background' => $this->background->value,
            'align' => $this->align->value,
            'x' => round($this->x, 4),
            'y' => round($this->y, 4),
            'size' => round($this->size, 4),
            'rotation' => $this->rotation,
        ];
    }

    private static function clamp(float $value, float $min, float $max): float
    {
        return max($min, min($max, $value));
    }
}
