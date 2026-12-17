<?php

declare(strict_types=1);

namespace App\Core\Domain\Story;

/**
 * Filtre de couleur d'une story. Chaque filtre est une suite de fonctions de filtre CSS (appliquée telle quelle dans
 * le navigateur), que le rendu pour le partage reproduit par la même transformation affine des couleurs (matrice 3×3
 * et décalage, formules de la spécification « Filter Effects »), avec libvips et ffmpeg.
 */
enum StoryFilter: string
{
    case Original = 'original';
    case Bright = 'bright';
    case Warm = 'warm';
    case Cool = 'cool';
    case Vintage = 'vintage';
    case Mono = 'mono';
    case Punch = 'punch';
    case Fade = 'fade';

    public function label(): string
    {
        return match ($this) {
            self::Original => 'Original',
            self::Bright => 'Lumineux',
            self::Warm => 'Chaud',
            self::Cool => 'Froid',
            self::Vintage => 'Vintage',
            self::Mono => 'Noir et blanc',
            self::Punch => 'Intense',
            self::Fade => 'Pastel',
        };
    }

    /**
     * Fonctions de filtre CSS, dans l'ordre (nom, valeur ; degrés pour hue-rotate).
     *
     * @return list<array{0: string, 1: float}>
     */
    public function functions(): array
    {
        return match ($this) {
            self::Original => [],
            self::Bright => [['brightness', 1.1], ['contrast', 1.05], ['saturate', 1.15]],
            self::Warm => [['sepia', 0.2], ['saturate', 1.3], ['brightness', 1.04]],
            self::Cool => [['hue-rotate', -10], ['saturate', 0.85], ['contrast', 1.05], ['brightness', 1.05]],
            self::Vintage => [['sepia', 0.45], ['contrast', 0.9], ['brightness', 1.05], ['saturate', 0.85]],
            self::Mono => [['grayscale', 1], ['contrast', 1.15]],
            self::Punch => [['contrast', 1.3], ['saturate', 1.25]],
            self::Fade => [['contrast', 0.85], ['brightness', 1.1], ['saturate', 0.7]],
        };
    }

    /**
     * Propriété CSS « filter » (« none » pour l'original).
     */
    public function css(): string
    {
        $parts = array_map(static fn (array $f): string => 'hue-rotate' === $f[0] ? \sprintf('hue-rotate(%sdeg)', self::number($f[1])) : \sprintf('%s(%s)', $f[0], self::number($f[1])), $this->functions());

        return [] === $parts ? 'none' : implode(' ', $parts);
    }

    /**
     * Transformation des couleurs (composantes sRGB de 0 à 1) : couleur = matrice × couleur + décalage.
     *
     * @return array{matrix: list<list<float>>, offset: list<float>}
     */
    public function transform(): array
    {
        $matrix = [[1.0, 0.0, 0.0], [0.0, 1.0, 0.0], [0.0, 0.0, 1.0]];
        $offset = [0.0, 0.0, 0.0];
        foreach ($this->functions() as [$name, $value]) {
            [$a, $b] = self::step($name, $value);
            $matrix = self::multiply($a, $matrix);
            $offset = array_map(static fn (int $r): float => $a[$r][0] * $offset[0] + $a[$r][1] * $offset[1] + $a[$r][2] * $offset[2] + $b[$r], [0, 1, 2]);
        }

        return ['matrix' => $matrix, 'offset' => $offset];
    }

    public function isOriginal(): bool
    {
        return self::Original === $this;
    }

    /**
     * @return array{0: list<list<float>>, 1: list<float>}
     */
    private static function step(string $name, float $v): array
    {
        $identity = [[1.0, 0.0, 0.0], [0.0, 1.0, 0.0], [0.0, 0.0, 1.0]];
        $scale = static fn (float $s): array => [[$s, 0.0, 0.0], [0.0, $s, 0.0], [0.0, 0.0, $s]];

        return match ($name) {
            'brightness' => [$scale($v), [0.0, 0.0, 0.0]],
            'contrast' => [$scale($v), array_fill(0, 3, 0.5 - 0.5 * $v)],
            'saturate' => [[
                [0.213 + 0.787 * $v, 0.715 - 0.715 * $v, 0.072 - 0.072 * $v],
                [0.213 - 0.213 * $v, 0.715 + 0.285 * $v, 0.072 - 0.072 * $v],
                [0.213 - 0.213 * $v, 0.715 - 0.715 * $v, 0.072 + 0.928 * $v],
            ], [0.0, 0.0, 0.0]],
            'grayscale' => (static function (float $g): array {
                $k = 1 - min(1.0, $g);

                return [[
                    [0.2126 + 0.7874 * $k, 0.7152 - 0.7152 * $k, 0.0722 - 0.0722 * $k],
                    [0.2126 - 0.2126 * $k, 0.7152 + 0.2848 * $k, 0.0722 - 0.0722 * $k],
                    [0.2126 - 0.2126 * $k, 0.7152 - 0.7152 * $k, 0.0722 + 0.9278 * $k],
                ], [0.0, 0.0, 0.0]];
            })($v),
            'sepia' => (static function (float $s): array {
                $k = 1 - min(1.0, $s);

                return [[
                    [0.393 + 0.607 * $k, 0.769 - 0.769 * $k, 0.189 - 0.189 * $k],
                    [0.349 - 0.349 * $k, 0.686 + 0.314 * $k, 0.168 - 0.168 * $k],
                    [0.272 - 0.272 * $k, 0.534 - 0.534 * $k, 0.131 + 0.869 * $k],
                ], [0.0, 0.0, 0.0]];
            })($v),
            'hue-rotate' => (static function (float $degrees): array {
                $c = cos(deg2rad($degrees));
                $s = sin(deg2rad($degrees));

                return [[
                    [0.213 + $c * 0.787 - $s * 0.213, 0.715 - $c * 0.715 - $s * 0.715, 0.072 - $c * 0.072 + $s * 0.928],
                    [0.213 - $c * 0.213 + $s * 0.143, 0.715 + $c * 0.285 + $s * 0.140, 0.072 - $c * 0.072 - $s * 0.283],
                    [0.213 - $c * 0.213 - $s * 0.787, 0.715 - $c * 0.715 + $s * 0.715, 0.072 + $c * 0.928 + $s * 0.072],
                ], [0.0, 0.0, 0.0]];
            })($v),
            default => [$identity, [0.0, 0.0, 0.0]],
        };
    }

    /**
     * @param list<list<float>> $a
     * @param list<list<float>> $b
     *
     * @return list<list<float>>
     */
    private static function multiply(array $a, array $b): array
    {
        return array_map(
            static fn (array $row): array => array_map(static fn (int $c): float => $row[0] * $b[0][$c] + $row[1] * $b[1][$c] + $row[2] * $b[2][$c], [0, 1, 2]),
            $a,
        );
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(\sprintf('%.3F', $value), '0'), '.');
    }
}
