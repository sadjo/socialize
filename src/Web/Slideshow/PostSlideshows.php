<?php

declare(strict_types=1);

namespace App\Web\Slideshow;

use App\Core\Application\Slideshow\Slideshows;
use App\Core\Domain\Account\Account;
use App\Core\Domain\Media\MediaAttachment;
use App\Core\Domain\Post\Post;
use App\Core\Domain\Post\Visibility;
use App\Core\Domain\Slideshow\Slideshow;
use App\Core\Domain\Social\AudienceGroup;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Core\Infrastructure\Doctrine\SlideshowRepository;
use App\Web\Form\SlideshowType;

/**
 * Diaporamas d'une publication, choisis depuis l'écran de création ou de modification de la publication.
 *
 * Un diaporama montre les publications cochées de sa sélection qui sont de sa période : y ajouter une publication
 * l'ajoute à la sélection et, si elle est hors de la période, élargit la période jusqu'à son jour (la sélection étant
 * explicite, aucune autre publication n'y entre). Les filtres du diaporama (photos ou vidéos seulement, visibilités)
 * restent tels quels : la publication peut donc y être sans y paraître, ce que assign() signale.
 */
final readonly class PostSlideshows
{
    public function __construct(
        private SlideshowRepository $repository,
        private Slideshows $slideshows,
        private PostRepository $posts,
    ) {
    }

    /**
     * Diaporamas du compte, du dernier modifié au plus ancien.
     *
     * @return list<Slideshow>
     */
    public function ownedBy(Account $account): array
    {
        return $account->isLocal() ? $this->repository->ownedBy($account) : [];
    }

    /**
     * Diaporamas du compte dont la sélection contient la publication.
     *
     * @return list<Slideshow>
     */
    public function containing(Post $post): array
    {
        $id = $post->getPublicId();

        return array_values(array_filter($this->ownedBy($post->getAccount()), static fn (Slideshow $slideshow): bool => \in_array($id, SlideshowSettings::postIds($slideshow->getSettings()['posts'] ?? null), true)));
    }

    /**
     * Place la publication dans les diaporamas choisis et la retire des autres diaporamas de son compte.
     *
     * @param list<Slideshow> $chosen
     *
     * @return list<string> titres des diaporamas où elle est ajoutée mais ne paraîtra pas (filtres du diaporama), ou
     *                      qui en contiennent déjà le maximum
     */
    public function assign(Post $post, array $chosen): array
    {
        $id = $post->getPublicId();
        $wanted = [];
        foreach ($chosen as $slideshow) {
            if ($slideshow->isOwnedBy($post->getAccount())) {
                $wanted[(string) $slideshow->getId()] = true;
            }
        }
        $notices = [];
        foreach ($this->ownedBy($post->getAccount()) as $slideshow) {
            $settings = $slideshow->getSettings();
            $ids = SlideshowSettings::postIds($settings['posts'] ?? null);
            $inside = \in_array($id, $ids, true);
            $want = isset($wanted[(string) $slideshow->getId()]);
            if ($want === $inside) {
                if ($want && !$this->shows($post, $slideshow)) {
                    $notices[] = $slideshow->getTitle();
                }
                continue;
            }
            if (!$want) {
                $settings['posts'] = implode(',', array_values(array_filter($ids, static fn (string $other): bool => $other !== $id)));
                $this->slideshows->update($slideshow, $slideshow->getTitle(), $settings);
                continue;
            }
            if (\count($ids) >= SlideshowType::MAX_POSTS) {
                $notices[] = $slideshow->getTitle();
                continue;
            }
            $settings = $this->widened($slideshow, $settings, $ids, $post->getPublishedAt());
            $settings['posts'] = implode(',', [...SlideshowSettings::postIds($settings['posts'] ?? null), $id]);
            $this->slideshows->update($slideshow, $slideshow->getTitle(), $settings);
            if (!$this->shows($post, $slideshow)) {
                $notices[] = $slideshow->getTitle();
            }
        }

        return $notices;
    }

    /**
     * Avertissement pour les diaporamas rendus par assign() (null : aucun).
     *
     * @param list<string> $titles
     */
    public static function warning(array $titles): ?string
    {
        if ([] === $titles) {
            return null;
        }

        return \sprintf('La publication ne paraîtra pas dans %s : diaporama plein (%d publications), ou réglé pour n’en montrer que les photos, les vidéos ou certaines visibilités.', implode(', ', array_map(static fn (string $title): string => '« '.$title.' »', $titles)), SlideshowType::MAX_POSTS);
    }

    /**
     * Période élargie au jour de la publication, si elle n'en est pas. Un ancien diaporama (sélection pouvant contenir
     * des publications hors de sa période) ne garde d'abord que celles de sa période : elles seules y paraissaient.
     *
     * @param array<string, mixed> $settings
     * @param list<string>         $ids
     *
     * @return array<string, mixed>
     */
    private function widened(Slideshow $slideshow, array $settings, array $ids, \DateTimeImmutable $publishedAt): array
    {
        $current = SlideshowSettings::fromSaved($settings);
        if ($current->inPeriod($publishedAt)) {
            return $settings;
        }
        if (!$slideshow->hasPostsInPeriod()) {
            $settings['posts'] = implode(',', SlideshowSettings::inPeriodOnly($current, $this->posts->chosenForSlideshow($slideshow->getOwner(), $ids)));
            $settings[Slideshow::POSTS_IN_PERIOD] = true;
        }
        $day = $publishedAt->format('Y-m-d');
        if ($current->from instanceof \DateTimeImmutable && $day < $current->from->format('Y-m-d')) {
            $settings['from'] = $day;
        }
        if ($current->to instanceof \DateTimeImmutable && $day > $current->to->format('Y-m-d')) {
            $settings['to'] = $day;
        }

        return $settings;
    }

    /**
     * La publication passe les filtres du diaporama : type de médias et visibilité.
     */
    private function shows(Post $post, Slideshow $slideshow): bool
    {
        $settings = SlideshowSettings::fromSaved($slideshow->getSettings());
        $media = array_filter($post->getMedia()->toArray(), static fn (MediaAttachment $m): bool => match ($settings->media) {
            SlideshowSettings::MEDIA_PHOTOS => !$m->isVideo(),
            SlideshowSettings::MEDIA_VIDEOS => $m->isVideo(),
            default => true,
        });
        $groups = Visibility::Groups === $post->getVisibility() ? array_map(static fn (AudienceGroup $g): string => $g->getPublicId(), $post->getAudienceGroups()) : [];

        return [] !== $media && $settings->hasVisibility($post->getVisibility(), $groups);
    }
}
