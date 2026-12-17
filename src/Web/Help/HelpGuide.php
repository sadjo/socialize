<?php

declare(strict_types=1);

namespace App\Web\Help;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Guide d'utilisation affiché dans l'application (/help), dans la langue de l'interface (français par défaut). Source unique, aussi publiée sur le wiki et le
 * site (tools/guide/build.py) : docs/guide/guide.yaml (chapitres) et docs/guide/<langue>/<chapitre>.md.
 *
 * Les titres reçoivent un identifiant calculé comme les ancres du wiki GitHub (« Créer un groupe » → créer-un-groupe),
 * cible des liens entre chapitres (groupes.md#créer-un-groupe) et des « ? » de l'interface.
 */
final class HelpGuide
{
    public const string LANGUAGE = 'fr';

    /** @var array<string, list<HelpChapter>> chapitres, par langue */
    private array $chapters = [];

    private ?MarkdownConverter $converter = null;

    public function __construct(
        #[Autowire('%kernel.project_dir%/docs/guide')]
        private readonly string $directory,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Langue du guide : celle de l'interface s'il y est écrit, sinon le français.
     */
    public function language(): string
    {
        $locale = $this->translator->getLocale();

        return is_dir($this->directory.'/'.$locale) ? $locale : self::LANGUAGE;
    }

    /**
     * Chapitres dans l'ordre de lecture ; ceux de l'administration seulement pour un administrateur.
     *
     * @return list<HelpChapter>
     */
    public function chapters(bool $admin): array
    {
        return array_values(array_filter($this->all(), static fn (HelpChapter $c): bool => $admin || !$c->adminOnly));
    }

    public function chapter(string $slug, bool $admin): ?HelpChapter
    {
        return array_find($this->chapters($admin), static fn (HelpChapter $c): bool => $c->slug === $slug);
    }

    /**
     * HTML du chapitre, sans son titre (affiché par la page) ; liens vers les autres chapitres réécrits vers /aide.
     */
    public function html(HelpChapter $chapter, ?string $language = null): string
    {
        $language ??= $this->language();
        $markdown = (string) file_get_contents($this->path($chapter->slug, $language));
        $markdown = (string) preg_replace('/\A#\s[^\n]*\n+/', '', $markdown);
        $markdown = (string) preg_replace_callback(
            '/\]\(([a-z0-9-]+)\.md(#[^)\s]*)?\)/',
            fn (array $m): string => ']('.$this->urls->generate('app_help_page', ['slug' => $m[1]]).($m[2] ?? '').')',
            $markdown,
        );

        return $this->converter()->convert($markdown)->getContent();
    }

    /**
     * Identifiants des titres d'un chapitre (pour vérifier les ancres des liens et des « ? »).
     *
     * @return list<string>
     */
    public function anchors(HelpChapter $chapter, ?string $language = null): array
    {
        preg_match_all('/<h[2-6] id="([^"]+)"/', $this->html($chapter, $language), $m);

        return $m[1];
    }

    public function path(string $slug, ?string $language = null): string
    {
        return $this->directory.'/'.($language ?? $this->language()).'/'.$slug.'.md';
    }

    /**
     * @return list<HelpChapter>
     */
    private function all(): array
    {
        $language = $this->language();
        if (!isset($this->chapters[$language])) {
            /** @var array{chapters: list<array{slug: string, audience: string, title: array<string, string>}>} $index */
            $index = Yaml::parseFile($this->directory.'/guide.yaml');
            $this->chapters[$language] = array_map(
                static fn (array $c): HelpChapter => new HelpChapter($c['slug'], $c['title'][$language] ?? $c['title'][self::LANGUAGE], 'admin' === $c['audience']),
                $index['chapters'],
            );
        }

        return $this->chapters[$language];
    }

    private function converter(): MarkdownConverter
    {
        if (!$this->converter instanceof MarkdownConverter) {
            $environment = new Environment([
                'html_input' => 'strip',
                'allow_unsafe_links' => false,
                'heading_permalink' => ['insert' => 'none', 'apply_id_to_heading' => true, 'id_prefix' => '', 'fragment_prefix' => '', 'min_heading_level' => 2],
                'external_link' => ['internal_hosts' => [], 'open_in_new_window' => true, 'nofollow' => 'external', 'noopener' => 'external', 'noreferrer' => ''],
            ]);
            $environment->addExtension(new CommonMarkCoreExtension());
            $environment->addExtension(new TableExtension());
            $environment->addExtension(new HeadingPermalinkExtension());
            $environment->addExtension(new ExternalLinkExtension());
            $this->converter = new MarkdownConverter($environment);
        }

        return $this->converter;
    }
}
