<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use Jcupitt\Vips\Image;

/**
 * Légende d'une diapositive en image transparente (PNG), incrustée ensuite par ffmpeg : texte de la publication, puis
 * date et lieu en plus petit. Dessinée par libvips (Pango) et non par les sous-titres de ffmpeg (libass), qui ne
 * savent pas afficher les emojis en couleur. Texte blanc cerné d'un contour et d'une ombre sombres, lisible sur une
 * photo claire.
 */
final class SlideshowCaptionPainter
{
    private const string FONT = 'DejaVu Sans';
    private const int SIZE = 46;
    private const int META_SIZE = 32;
    /** Marge autour du texte, pour le contour et l'ombre. */
    public const int PADDING = 10;

    /**
     * Écrit l'image de la légende dans `file` (au plus `width` pixels de texte de large, à la ligne au besoin).
     */
    public function paint(?string $caption, ?string $meta, int $width, string $file): void
    {
        $lines = [];
        if (null !== $caption && '' !== $caption) {
            $lines[] = $this->escape($caption);
        }
        if (null !== $meta && '' !== $meta) {
            $lines[] = \sprintf('<span size="%d" alpha="81%%">%s</span>', self::META_SIZE * 1024, $this->escape($meta));
        }
        // À 72 points par pouce, un point vaut un pixel.
        $text = Image::text('<span foreground="white">'.implode("\n", $lines).'</span>', [
            'font' => self::FONT.' '.self::SIZE, 'dpi' => 72, 'width' => $width, 'rgba' => true,
        ]);

        $p = self::PADDING;
        $w = $text->width + 2 * $p;
        $h = $text->height + 2 * $p;
        $text = $text->embed($p, $p, $w, $h);
        $alpha = $text->extract_band(3);
        // Contour : le tracé du texte un peu élargi ; ombre : décalée vers le bas à droite, plus floue.
        $outline = $alpha->gaussblur(1.8)->linear(5, 0)->cast('uchar')->linear(0.8, 0);
        $shadow = $alpha->embed(4, 4, $w, $h)->gaussblur(2.5)->linear(2, 0)->cast('uchar')->linear(0.6, 0);
        $halo = $outline->more($shadow)->ifthenelse($outline, $shadow)->cast('uchar');
        $black = $halo->linear(0, 0)->cast('uchar');
        $background = $black->bandjoin([$black, $black, $halo])->copy(['interpretation' => 'srgb']);

        $background->composite2($text, 'over')->cast('uchar')->writeToFile($file);
    }

    /** Texte brut dans le balisage de Pango. */
    private function escape(string $text): string
    {
        return htmlspecialchars($text, \ENT_QUOTES | \ENT_XML1 | \ENT_SUBSTITUTE, 'UTF-8');
    }
}
