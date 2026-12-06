<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Domain\Account\Account;
use App\Core\Infrastructure\Doctrine\AccountRepository;
use App\Core\Infrastructure\Doctrine\AudienceGroupRepository;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Integration\Openverse\Application\MusicLibrary;
use App\Integration\Openverse\Application\OpenverseException;
use App\Media\Application\MediaUrls;
use App\Media\Application\Slideshow\SlideshowVideos;
use App\Web\Form\SlideshowType;
use App\Web\Security\CurrentAccount;
use App\Web\Slideshow\SlideshowData;
use App\Web\Slideshow\SlideshowMemory;
use App\Web\Slideshow\SlideshowSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Diaporama en vidéo pour le téléviseur (prototype) : le serveur fabrique une vidéo du diaporama, diffusée pendant
 * sa fabrication, que le téléphone envoie en AirPlay (vidéo, pas recopie) ou en HDMI, en plein écran, et pilote.
 */
final class SlideshowVideoController extends AbstractController
{
    private const string USERNAME = '[A-Za-z0-9_](?:[A-Za-z0-9_.\-]{0,98}[A-Za-z0-9_])?';
    private const string TOKEN = '[0-9a-f]{32}';

    #[Route('/@{username}/diaporama/video', name: 'app_slideshow_video_start', requirements: ['username' => self::USERNAME], methods: ['POST'])]
    public function start(string $username, Request $request, CurrentAccount $currentAccount, AccountRepository $accounts, PostRepository $posts, AudienceGroupRepository $groups, SlideshowData $data, SlideshowMemory $memory, MusicLibrary $music, SlideshowVideos $videos, EntityManagerInterface $em): RedirectResponse
    {
        $account = $this->owner($username, $currentAccount, $accounts);
        $form = $this->createForm(SlideshowType::class, options: ['groups' => $groups->ownedBy($account)]);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->back($account, 'Les réglages du diaporama ne sont pas valides.');
        }

        /** @var array{posts: ?string, from: ?\DateTimeImmutable, to: ?\DateTimeImmutable, media: string, order: string, photoDuration: int, allMedia: bool, captions: bool, postMusic: bool, loop: bool, framing: string, visibility: list<string>, music: array{track: ?string, start: ?string}} $values */
        $values = $form->getData();
        $memory->remember($account, $values);
        $settings = SlideshowSettings::fromForm($values);
        $slides = $this->localSlides($data->slides($posts->forSlideshow($account, SlideshowType::MAX_POSTS), $settings));
        $em->flush();
        if ([] === $slides) {
            return $this->back($account, 'Aucune photo ni vidéo de cette instance ne correspond à ces réglages.');
        }

        try {
            $choice = $music->choice($values['music']['track'], (int) $values['music']['start']);
        } catch (OpenverseException $e) {
            return $this->back($account, $e->getMessage());
        }

        $token = $videos->start(
            $account->getId()->toRfc4122(),
            $slides,
            SlideshowSettings::FRAMING_FILL === $settings->framing,
            SlideshowData::CROSSFADE,
            SlideshowData::EDGE_FADE,
            $choice instanceof \App\Core\Domain\Music\MusicChoice ? ['path' => $choice->track->getPath(), 'start' => $choice->start] : null,
        );

        return $this->redirectToRoute('app_slideshow_video', ['username' => $account->getUsername(), 'token' => $token], Response::HTTP_SEE_OTHER);
    }

    /** Écran de choix : AirPlay ou adaptateur HDMI (la même vidéo sert aux deux). */
    #[Route('/@{username}/diaporama/video/{token}', name: 'app_slideshow_video', requirements: ['username' => self::USERNAME, 'token' => self::TOKEN], methods: ['GET'])]
    public function show(string $username, string $token, CurrentAccount $currentAccount, AccountRepository $accounts, SlideshowVideos $videos): Response
    {
        $account = $this->owner($username, $currentAccount, $accounts);
        $manifest = $this->video($account, $token, $videos);

        return $this->render('slideshow/video.html.twig', [
            'account' => $account,
            'token' => $token,
            'count' => \is_array($manifest['chapters'] ?? null) ? \count($manifest['chapters']) : 0,
        ]);
    }

    /**
     * Télécommande d'un mode : AirPlay (lecture et pause, reprise à une diapositive) ou HDMI (sauts dans la vidéo).
     * `a` : diapositive où reprendre, en venant de l'autre mode.
     */
    #[Route('/@{username}/diaporama/video/{token}/{mode}', name: 'app_slideshow_video_mode', requirements: ['username' => self::USERNAME, 'token' => self::TOKEN, 'mode' => 'airplay|hdmi'], methods: ['GET'])]
    public function mode(string $username, string $token, string $mode, Request $request, CurrentAccount $currentAccount, AccountRepository $accounts, SlideshowVideos $videos): Response
    {
        $account = $this->owner($username, $currentAccount, $accounts);
        $manifest = $this->video($account, $token, $videos);
        $base = MediaUrls::PREFIX.SlideshowVideos::DIRECTORY.'/'.$token.'/';

        return $this->render('slideshow/video_'.$mode.'.html.twig', [
            'account' => $account,
            'token' => $token,
            'mode' => $mode,
            'start' => max(0, $request->query->getInt('a')),
            'thumbs' => \is_array($manifest['thumbs'] ?? null) ? $manifest['thumbs'] : [],
            'from' => $this->generateUrl('app_slideshow_video_from', ['token' => $token, 'index' => 0]),
            'playlist' => $base.SlideshowVideos::PLAYLIST,
            'manifest' => $base.SlideshowVideos::MANIFEST,
        ]);
    }

    /**
     * Liste de lecture qui commence à une diapositive, pour un récepteur AirPlay (sans cookie : le jeton, long et
     * aléatoire, fait office d'accès, comme pour la vidéo elle-même).
     */
    #[Route('/diaporama-video/{token}/{index}.m3u8', name: 'app_slideshow_video_from', requirements: ['token' => self::TOKEN, 'index' => '\d{1,4}'], methods: ['GET'])]
    public function from(string $token, int $index, SlideshowVideos $videos): Response
    {
        $from = $videos->playlistFrom($token, $index, MediaUrls::PREFIX.SlideshowVideos::DIRECTORY.'/'.$token.'/');
        if (null === $from) {
            throw new NotFoundHttpException('Cette partie de la vidéo n’est pas encore fabriquée.');
        }

        return new Response($from['playlist'], headers: [
            'Content-Type' => 'application/vnd.apple.mpegurl',
            'Cache-Control' => 'no-cache',
            'X-Playlist-Offset' => (string) $from['offset'],
        ]);
    }

    /**
     * État de la vidéo, réservée à son autrice ou son auteur.
     *
     * @return array<string, mixed>
     */
    private function video(Account $account, string $token, SlideshowVideos $videos): array
    {
        $manifest = $videos->exists($token) ? $videos->manifest($token) : null;
        if (null === $manifest || $account->getId()->toRfc4122() !== ($manifest['owner'] ?? null)) {
            throw new NotFoundHttpException('Cette vidéo n’existe plus : relancez-la depuis les réglages du diaporama.');
        }

        return $manifest;
    }

    private function owner(string $username, CurrentAccount $currentAccount, AccountRepository $accounts): Account
    {
        $viewer = $currentAccount->require();
        $account = $accounts->findLocal($username);
        if (!$account instanceof Account || !$viewer->getId()->equals($account->getId())) {
            throw new NotFoundHttpException('Cette page n’existe pas.');
        }

        return $account;
    }

    private function back(Account $account, string $error): RedirectResponse
    {
        $this->addFlash('error', $error);

        return $this->redirectToRoute('app_slideshow', ['username' => $account->getUsername()], Response::HTTP_SEE_OTHER);
    }

    /**
     * Diapositives lues par ffmpeg sur le disque : copies de cette instance seulement (une vidéo restée sur son
     * instance d'origine est écartée).
     *
     * @param list<array<string, mixed>> $slides
     *
     * @return list<array{type: 'image'|'video', path: string, duration: float, caption: ?string, meta: ?string, thumb: ?string}>
     */
    private function localSlides(array $slides): array
    {
        $dates = new \IntlDateFormatter('fr_FR', \IntlDateFormatter::LONG, \IntlDateFormatter::NONE);
        $local = [];
        foreach ($slides as $slide) {
            $src = $slide['src'] ?? null;
            if (!\is_string($src) || !str_starts_with($src, MediaUrls::PREFIX) || str_contains($src, '..')) {
                continue;
            }
            $local[] = [
                'type' => 'video' === ($slide['type'] ?? null) ? 'video' : 'image',
                'path' => substr($src, \strlen(MediaUrls::PREFIX)),
                'duration' => is_numeric($slide['duration'] ?? null) ? (float) $slide['duration'] : 6.0,
                // Légende comme dans le lecteur : texte de la publication, puis date et lieu.
                'caption' => \is_string($slide['caption'] ?? null) && '' !== $slide['caption'] ? $slide['caption'] : null,
                'meta' => $this->meta($slide, $dates),
                'thumb' => \is_string($slide['thumb'] ?? null) ? $slide['thumb'] : null,
            ];
        }

        return $local;
    }

    /**
     * @param array<string, mixed> $slide
     */
    private function meta(array $slide, \IntlDateFormatter $dates): ?string
    {
        $parts = [];
        if (\is_string($slide['date'] ?? null) && false !== ($date = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $slide['date']))) {
            $parts[] = (string) $dates->format($date);
        }
        if (\is_string($slide['location'] ?? null) && '' !== trim($slide['location'])) {
            $parts[] = trim($slide['location']);
        }

        return [] === $parts ? null : implode(' · ', $parts);
    }
}
