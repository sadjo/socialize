<?php

declare(strict_types=1);

namespace App\Web\I18n;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpKernel\CacheWarmer\WarmableInterface;
use Symfony\Component\Translation\MessageCatalogueInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Traducteur de l'application : celui de Symfony (catalogues translations/messages.<langue>.yaml, clés = textes
 * français), complété par des « modèles » pour les messages déjà composés en français avec sprintf (erreurs du
 * domaine, par exemple « Vous pouvez publier 10 stories à la fois au plus. »). Un message absent du catalogue est
 * comparé aux modèles de translations/patterns.<langue>.yaml (format sprintf français → format dans la langue) :
 * le premier qui correspond donne la traduction, avec les mêmes valeurs.
 */
#[AsDecorator('translator')]
final class PatternTranslator implements TranslatorInterface, TranslatorBagInterface, LocaleAwareInterface, WarmableInterface
{
    /** @var array<string, list<array{regex: string, format: string}>> modèles compilés, par langue */
    private array $patterns = [];

    public function __construct(
        #[AutowireDecorated]
        private readonly TranslatorInterface&TranslatorBagInterface&LocaleAwareInterface $inner,
        #[Autowire('%kernel.project_dir%/translations')]
        private readonly string $directory,
    ) {
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function trans(?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        $translated = $this->inner->trans((string) $id, $parameters, $domain, $locale);
        if (null === $id || '' === $id || [] !== $parameters || $translated !== $id || !\in_array($domain, [null, 'messages', 'validators'], true)) {
            return $translated;
        }

        return $this->fromPatterns($id, $locale ?? $this->inner->getLocale()) ?? $translated;
    }

    public function getCatalogue(?string $locale = null): MessageCatalogueInterface
    {
        return $this->inner->getCatalogue($locale);
    }

    public function getCatalogues(): array
    {
        return $this->inner->getCatalogues();
    }

    public function setLocale(string $locale): void
    {
        $this->inner->setLocale($locale);
    }

    public function getLocale(): string
    {
        return $this->inner->getLocale();
    }

    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        return $this->inner instanceof WarmableInterface ? $this->inner->warmUp($cacheDir, $buildDir) : [];
    }

    /**
     * Traduction d'un message composé, d'après les modèles de la langue (null si aucun ne correspond).
     */
    public function fromPatterns(string $message, string $locale): ?string
    {
        foreach ($this->patterns($locale) as $pattern) {
            if (1 === preg_match($pattern['regex'], $message, $m)) {
                array_shift($m);

                return vsprintf($pattern['format'], $m);
            }
        }

        return null;
    }

    /**
     * @return list<array{regex: string, format: string}>
     */
    private function patterns(string $locale): array
    {
        if (!isset($this->patterns[$locale])) {
            $file = \sprintf('%s/patterns.%s.yaml', $this->directory, $locale);
            /** @var array<string, string> $map */
            $map = is_file($file) ? (array) Yaml::parseFile($file) : [];
            $this->patterns[$locale] = [];
            foreach ($map as $french => $format) {
                $this->patterns[$locale][] = ['regex' => $this->regex((string) $french), 'format' => (string) $format];
            }
        }

        return $this->patterns[$locale];
    }

    /**
     * Expression régulière d'un format sprintf : %s et %d (éventuellement numérotés, %1$s) deviennent des captures.
     */
    private function regex(string $format): string
    {
        $parts = preg_split('/(%(?:\d+\$)?[sd]|%%)/', $format, -1, \PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $regex = '';
        foreach ($parts as $part) {
            $regex .= match (true) {
                '%%' === $part => '%',
                1 === preg_match('/^%(?:\d+\$)?d$/', $part) => '(-?\d+)',
                1 === preg_match('/^%(?:\d+\$)?s$/', $part) => '(.+?)',
                default => preg_quote($part, '/'),
            };
        }

        return '/^'.$regex.'$/su';
    }
}
