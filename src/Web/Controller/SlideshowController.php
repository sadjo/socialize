<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Application\Post\PostAccess;
use App\Core\Application\Slideshow\Slideshows;
use App\Core\Domain\Account\Account;
use App\Core\Domain\Post\Post;
use App\Core\Domain\Slideshow\Slideshow;
use App\Core\Domain\Slideshow\SlideshowShare;
use App\Core\Infrastructure\Doctrine\AudienceGroupRepository;
use App\Core\Infrastructure\Doctrine\LikeRepository;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Core\Infrastructure\Doctrine\SlideshowRepository;
use App\Core\Infrastructure\Doctrine\SlideshowShareRepository;
use App\Integration\Openverse\Application\MusicLibrary;
use App\Integration\Openverse\Application\OpenverseException;
use App\Web\Feed\CommentPreviews;
use App\Web\Feed\NextPage;
use App\Web\Form\SlideshowType;
use App\Web\Security\CurrentAccount;
use App\Web\Slideshow\ShareRecipients;
use App\Web\Slideshow\SlideshowData;
use App\Web\Slideshow\SlideshowMemory;
use App\Web\Slideshow\SlideshowSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\SubmitButton;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Diaporama des publications de son propre compte : écran de réglage (période, type, ordre, publications cochées,
 * musique), puis lecteur plein écran, pensé pour être projeté sur un téléviseur (HDMI, AirPlay, Cast). Les réglages
 * s'enregistrent sous un titre (écran Diaporamas), pour relancer le diaporama tel quel ou le partager ; un diaporama
 * partagé se regarde dans le même lecteur.
 */
final class SlideshowController extends AbstractController
{
    /** Publications par page de la vue en liste (les suivantes se chargent au défilement). */
    public const int LIST_PAGE_SIZE = 12;

    public function __construct(
        private readonly CurrentAccount $currentAccount,
        private readonly PostRepository $posts,
        private readonly AudienceGroupRepository $groups,
        private readonly SlideshowData $data,
        private readonly SlideshowMemory $memory,
        private readonly MusicLibrary $music,
        private readonly Slideshows $slideshows,
        private readonly EntityManagerInterface $em,
        private readonly ShareRecipients $recipients,
        private readonly SlideshowShareRepository $shares,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/diaporamas/nouveau', name: 'app_slideshow_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        return $this->setup($request, $this->author(), null);
    }

    #[Route('/diaporamas/{id}', name: 'app_slideshow_edit', requirements: ['id' => Requirement::UID_BASE58], methods: ['GET', 'POST'])]
    public function edit(string $id, Request $request, SlideshowRepository $slideshows): Response
    {
        $account = $this->author();

        return $this->setup($request, $account, $slideshows->findOwned($account, $id) ?? throw $this->createNotFoundException('Diaporama introuvable.'));
    }

    /**
     * Grille des publications d'une période (du, au : AAAA-MM-JJ, facultatifs), rechargée dans l'écran de réglage
     * quand la période change : les publications plus anciennes que les MAX_POSTS plus récentes y deviennent
     * accessibles. Toutes cochées ; slideshow-setup y reporte les publications décochées.
     */
    #[Route('/diaporamas/publications', name: 'app_slideshow_posts', methods: ['GET'])]
    public function posts(Request $request): Response
    {
        $account = $this->author();
        $day = static function (string $value): ?\DateTimeImmutable {
            $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

            return $date instanceof \DateTimeImmutable && $date->format('Y-m-d') === $value ? $date : null;
        };
        $from = $day($request->query->getString('du'));
        $to = $day($request->query->getString('au'));

        return $this->render('slideshow/_posts.html.twig', [
            'posts' => $this->posts->forSlideshow($account, SlideshowType::MAX_POSTS, $from, $to),
            'selection' => null,
            'from' => $from?->format('Y-m-d') ?? '',
            'to' => $to?->format('Y-m-d') ?? '',
        ]);
    }

    /** Ancienne adresse (bouton du profil) : l'écran de réglage est désormais dans Créer › Diaporama. */
    #[Route('/@{username}/diaporama', name: 'app_slideshow_legacy', requirements: ['username' => '[A-Za-z0-9_](?:[A-Za-z0-9_.\-]{0,98}[A-Za-z0-9_])?'], methods: ['GET'])]
    public function legacy(): RedirectResponse
    {
        return $this->redirectToRoute('app_slideshow_new', status: Response::HTTP_MOVED_PERMANENTLY);
    }

    /**
     * Lecteur d'un diaporama enregistré : pour son autrice ou son auteur, pour les comptes avec qui il est partagé, ou
     * avec la clé d'un partage (lien envoyé à un compte du fédivers), sans se connecter.
     */
    #[Route('/diaporamas/{id}/lecture', name: 'app_slideshow_play', requirements: ['id' => Requirement::UID_BASE58], methods: ['GET'])]
    public function play(string $id, Request $request, SlideshowRepository $slideshows): Response
    {
        [$slideshow, $viewer, $key] = $this->viewable($id, $request, $slideshows);

        $owner = $slideshow->getOwner();
        $mine = $slideshow->isOwnedBy($viewer);
        $settings = SlideshowSettings::fromSaved($slideshow->getSettings());
        $slides = $this->data->slides($this->posts->chosenForSlideshow($owner, $settings->posts), $settings);
        $this->em->flush();
        if ([] === $slides) {
            if ($mine) {
                $this->addFlash('error', 'Ce diaporama ne contient plus aucune photo ni vidéo : modifiez ses réglages.');

                return $this->redirectToRoute('app_slideshow_edit', ['id' => $slideshow->getPublicId()], Response::HTTP_SEE_OTHER);
            }
            throw new NotFoundHttpException('Ce diaporama ne contient plus aucune photo ni vidéo.');
        }

        $music = SlideshowSettings::savedMusic($slideshow->getSettings());
        try {
            $choice = $this->music->choice($music['track'], $music['start']);
        } catch (OpenverseException) {
            // Musique devenue introuvable : le diaporama passe sans elle.
            $choice = null;
        }

        $list = $mine ? $this->generateUrl('app_slideshows') : $this->generateUrl('app_slideshows', ['onglet' => 'partages']);
        $close = $viewer instanceof Account ? $list : $this->generateUrl('app_profile', ['username' => $owner->getAcct()]);

        return $this->render('slideshow/play.html.twig', [
            'data' => $this->data->build($slides, $settings, $choice, $close, $slideshow->getTitle()),
            'editUrl' => $mine ? $this->generateUrl('app_slideshow_edit', ['id' => $slideshow->getPublicId()]) : null,
            'listUrl' => $this->generateUrl('app_slideshow_list', ['id' => $slideshow->getPublicId()] + ('' !== $key ? ['cle' => $key] : [])),
            'backUrl' => $close,
            'backLabel' => $viewer instanceof Account ? 'Retour aux diaporamas' : \sprintf('Profil de %s', $owner->getDisplayName()),
        ]);
    }

    /**
     * Publications du diaporama en liste, comme dans un fil, de la plus récente à la plus ancienne : mêmes droits que le lecteur
     * (clé de partage comprise). Une publication que le compte ne pourrait pas voir ailleurs (réservée à des abonnés, à
     * un groupe, privée) s'y montre sans j'aime, commentaires ni lien vers sa page, qui lui resteraient fermés.
     */
    #[Route('/diaporamas/{id}/publications', name: 'app_slideshow_list', requirements: ['id' => Requirement::UID_BASE58], methods: ['GET'])]
    public function list(string $id, Request $request, SlideshowRepository $slideshows, PostAccess $access, LikeRepository $likes, CommentPreviews $previews): Response
    {
        [$slideshow, $viewer, $key] = $this->viewable($id, $request, $slideshows);
        $owner = $slideshow->getOwner();
        $settings = SlideshowSettings::fromSaved($slideshow->getSettings());
        $all = $this->data->posts($this->posts->chosenForSlideshow($owner, $settings->posts), $settings);
        $page = max(1, $request->query->getInt('page', 1));
        $posts = \array_slice($all, ($page - 1) * self::LIST_PAGE_SIZE, self::LIST_PAGE_SIZE);
        $previews->prime($posts);
        $keyParam = '' !== $key ? ['cle' => $key] : [];
        $parameters = [
            'slideshow' => $slideshow,
            'posts' => $posts,
            'liked' => $likes->likedAmong($viewer, $posts),
            'readonly' => array_fill_keys(array_map(
                static fn (Post $post): string => $post->getPublicId(),
                array_filter($posts, static fn (Post $post): bool => !$access->canView($post, $viewer)),
            ), true),
            'next_url' => \count($all) > $page * self::LIST_PAGE_SIZE
                ? $this->generateUrl('app_slideshow_list', ['id' => $slideshow->getPublicId(), 'page' => $page + 1] + $keyParam)
                : null,
        ];
        if (NextPage::requested($request)) {
            return $this->render('slideshow/_list_page.stream.html.twig', $parameters);
        }
        $mine = $slideshow->isOwnedBy($viewer);

        return $this->render('slideshow/list.html.twig', $parameters + [
            'count' => \count($all),
            'playUrl' => $this->generateUrl('app_slideshow_play', ['id' => $slideshow->getPublicId()] + $keyParam),
            'editUrl' => $mine ? $this->generateUrl('app_slideshow_edit', ['id' => $slideshow->getPublicId()]) : null,
            'backUrl' => match (true) {
                $mine => $this->generateUrl('app_slideshows'),
                $viewer instanceof Account => $this->generateUrl('app_slideshows', ['onglet' => 'partages']),
                default => $this->generateUrl('app_profile', ['username' => $owner->getAcct()]),
            },
            'backLabel' => $viewer instanceof Account ? 'Diaporamas' : \sprintf('Profil de %s', $owner->getDisplayName()),
        ]);
    }

    /**
     * Diaporama enregistré que l'on peut regarder : le sien, un diaporama partagé avec soi, ou celui d'une clé de
     * partage (lien envoyé à un compte du fédivers), sans se connecter.
     *
     * @return array{Slideshow, ?Account, string} diaporama, compte connecté, clé de partage (vide sans clé)
     */
    private function viewable(string $id, Request $request, SlideshowRepository $slideshows): array
    {
        $viewer = $this->currentAccount->get();
        $slideshow = $slideshows->findByPublicId($id);
        $key = $request->query->getString('cle');
        $allowed = $slideshow instanceof Slideshow && ($this->slideshows->canView($slideshow, $viewer) || ('' !== $key && $this->shares->findByKey($slideshow, $key) instanceof SlideshowShare));
        if (!$allowed) {
            // Visiteur sans clé : invité à se connecter ; sinon, rien à voir ici.
            if (!$viewer instanceof Account && '' === $key) {
                $this->currentAccount->require();
            }
            throw new NotFoundHttpException('Ce diaporama n’existe pas, ou il ne vous est pas partagé.');
        }

        return [$slideshow, $viewer, $key];
    }

    /**
     * Écran de réglage d'un nouveau diaporama ($slideshow null) ou d'un diaporama enregistré : « Lancer » ouvre le
     * lecteur, « Enregistrer » garde les réglages sous un titre.
     */
    private function setup(Request $request, Account $account, ?Slideshow $slideshow): Response
    {
        $scope = $slideshow?->getPublicId();
        // Réglages du dernier lancement : en quittant le lecteur, on retrouve l'écran tel qu'on l'avait laissé ; sinon,
        // ceux du diaporama enregistré.
        $initial = $this->memory->recall($account, $scope)
            ?? ($slideshow instanceof Slideshow ? SlideshowSettings::fromStored($slideshow->getSettings(), $slideshow->getTitle()) : null);
        $form = $this->createForm(SlideshowType::class, $initial, ['groups' => $this->groups->ownedBy($account)]);
        $form->handleRequest($request);
        $setupUrl = $slideshow instanceof Slideshow ? $this->generateUrl('app_slideshow_edit', ['id' => $slideshow->getPublicId()]) : $this->generateUrl('app_slideshow_new');

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{title: ?string, share: ?string, posts: ?string, from: ?\DateTimeImmutable, to: ?\DateTimeImmutable, media: string, order: string, photoDuration: int, allMedia: bool, captions: bool, postMusic: bool, loop: bool, framing: string, visibility: list<string>, music: array{track: ?string, start: ?string}} $values */
            $values = $form->getData();
            $save = $form->get('save');
            $saving = $save instanceof SubmitButton && $save->isClicked();
            $settings = SlideshowSettings::fromForm($values);
            $chosen = $this->posts->chosenForSlideshow($account, $settings->posts);
            $slides = $this->data->slides($chosen, $settings);
            // Son des vidéos relevé pendant la préparation (vidéos publiées avant ce relevé) : gardé pour la suite.
            $this->em->flush();
            if ([] === $slides) {
                $form->addError(new FormError('Aucune photo ni vidéo ne correspond à ces réglages : cochez au moins une publication de la période choisie.'));
            } elseif ($saving) {
                $saved = $this->save($form, $account, $slideshow, $values, SlideshowSettings::inPeriodOnly($settings, $chosen));
                if (null !== $saved) {
                    [$saved, $recipients] = $saved;
                    $this->memory->forget($account, $scope);
                    $this->addFlash('success', [] === $recipients
                        ? \sprintf('Diaporama « %s » enregistré.', $saved->getTitle())
                        : \sprintf('Diaporama « %s » enregistré et partagé avec %s.', $saved->getTitle(), implode(', ', array_map(static fn (Account $recipient): string => $recipient->getDisplayName(), $recipients))));

                    return $this->redirectToRoute('app_slideshows', status: Response::HTTP_SEE_OTHER);
                }
            } else {
                $this->memory->remember($account, $values, $scope);
                try {
                    $choice = $this->music->choice($values['music']['track'], (int) $values['music']['start']);
                    $title = $slideshow?->getTitle() ?? (null !== $values['title'] && '' !== trim($values['title']) ? trim($values['title']) : $this->translator->trans(\sprintf('Diaporama de %s', $account->getDisplayName())));
                    $any = $this->slideshows->hasAny($account);

                    return $this->render('slideshow/play.html.twig', [
                        'data' => $this->data->build($slides, $settings, $choice, $setupUrl, $title),
                        'editUrl' => $setupUrl,
                        'backUrl' => $any ? $this->generateUrl('app_slideshows') : $this->generateUrl('app_profile', ['username' => $account->getUsername()]),
                        'backLabel' => $any ? 'Retour aux diaporamas' : 'Retour au profil',
                    ]);
                } catch (OpenverseException $e) {
                    $form->addError(new FormError($e->getMessage()));
                }
            }
        }

        // Publications cochées au dernier lancement ou enregistrées (null : toutes) ; après un envoi refusé, celles de
        // l'envoi.
        $selection = $form->isSubmitted() ? SlideshowSettings::postIds($form->get('posts')->getData()) : (null === $initial ? null : SlideshowSettings::postIds($initial['posts'] ?? null));

        // Grille : publications de la période réglée (toutes, sans période), les plus récentes d'abord.
        $from = $form->get('from')->getData();
        $to = $form->get('to')->getData();
        $candidates = $this->posts->forSlideshow($account, SlideshowType::MAX_POSTS, $from instanceof \DateTimeImmutable ? $from : null, $to instanceof \DateTimeImmutable ? $to : null);

        return $this->render('slideshow/settings.html.twig', [
            'account' => $account,
            'slideshow' => $slideshow,
            'form' => $form,
            'posts' => $candidates,
            'selection' => $selection,
            'shares' => $slideshow instanceof Slideshow ? $this->shares->of($slideshow) : [],
            'from' => $from instanceof \DateTimeImmutable ? $from->format('Y-m-d') : '',
            'to' => $to instanceof \DateTimeImmutable ? $to->format('Y-m-d') : '',
            'videoUrl' => $this->generateUrl('app_slideshow_video_start', null !== $scope ? ['diaporama' => $scope] : []),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * Enregistre les réglages (nouveau diaporama, ou mise à jour de celui qu'on modifie), puis le partage avec les
     * comptes du champ « Partager avec », vérifiés avant l'enregistrement.
     *
     * Seules les publications cochées de la période réglée sont gardées : la couverture (première publication) et le
     * nombre de publications du diaporama correspondent à ce qu'il montre.
     *
     * @param FormInterface<array<string, mixed>|null> $form
     * @param array<string, mixed>                     $values
     * @param list<string>                             $posts  publications retenues (identifiants publics)
     *
     * @return array{Slideshow, list<Account>}|null
     */
    private function save(FormInterface $form, Account $account, ?Slideshow $slideshow, array $values, array $posts): ?array
    {
        $title = \is_string($values['title'] ?? null) ? trim($values['title']) : '';
        if ('' === $title) {
            $form->get('title')->addError(new FormError('Donnez un titre au diaporama pour l’enregistrer.'));

            return null;
        }
        try {
            $recipients = $this->recipients->resolve(\is_string($values['share'] ?? null) ? $values['share'] : '');
            foreach ($recipients as $recipient) {
                if ($recipient->getId()->equals($account->getId())) {
                    throw new \DomainException('Inutile de partager le diaporama avec vous-même : retirez votre compte de la liste.');
                }
            }
        } catch (\DomainException $e) {
            $form->get('share')->addError(new FormError($e->getMessage()));

            return null;
        }
        try {
            $stored = ['posts' => implode(',', $posts), Slideshow::POSTS_IN_PERIOD => true] + SlideshowSettings::toStored($values);
            // Musique importée tout de suite : le diaporama enregistré la retrouve, même partagé.
            $this->music->choice(\is_array($values['music'] ?? null) && \is_string($values['music']['track'] ?? null) ? $values['music']['track'] : null, 0);
            if ($slideshow instanceof Slideshow) {
                $this->slideshows->update($slideshow, $title, $stored);
            } else {
                $slideshow = $this->slideshows->create($account, $title, $stored);
            }
        } catch (\DomainException $e) {
            // Titre déjà pris, ou trop de diaporamas : signalé à côté du titre, près du bouton Enregistrer.
            $form->get('title')->addError(new FormError($e->getMessage()));

            return null;
        } catch (OpenverseException $e) {
            $form->addError(new FormError($e->getMessage()));

            return null;
        }
        try {
            $this->slideshows->shareAll([$slideshow], $recipients);
        } catch (\DomainException $e) {
            // Enregistré, mais pas partagé (diaporama déjà partagé avec le nombre maximal de comptes).
            $this->addFlash('error', $e->getMessage());
            $recipients = [];
        }

        return [$slideshow, $recipients];
    }

    /**
     * Compte connecté de cette instance (un compte Mastodon n'a pas ses publications ici).
     */
    private function author(): Account
    {
        $account = $this->currentAccount->require();
        if (!$account->isLocal()) {
            throw $this->createNotFoundException('Cette page n’existe pas.');
        }

        return $account;
    }
}
