<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Application\Slideshow\Slideshows;
use App\Core\Domain\Account\Account;
use App\Core\Domain\Media\MediaAttachment;
use App\Core\Domain\PublicId;
use App\Core\Domain\Slideshow\Slideshow;
use App\Core\Domain\Slideshow\SlideshowShare;
use App\Core\Infrastructure\Doctrine\MediaAttachmentRepository;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Core\Infrastructure\Doctrine\SlideshowRepository;
use App\Core\Infrastructure\Doctrine\SlideshowShareRepository;
use App\Web\Form\SlideshowShareType;
use App\Web\Security\CurrentAccount;
use App\Web\Slideshow\ShareRecipients;
use App\Web\Slideshow\SlideshowSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Écran Diaporamas : onglets « Mes diaporamas » (enregistrés depuis Créer › Diaporama) et « Partagés avec moi » ;
 * partage d'un ou de plusieurs diaporamas avec des comptes d'ici ou du fédivers, suppression, et retrait d'un diaporama
 * partagé avec moi.
 */
#[IsGranted('ROLE_USER')]
final class SlideshowLibraryController extends AbstractController
{
    public const string TAB_SHARED = 'partages';

    public function __construct(
        private readonly Slideshows $slideshows,
        private readonly SlideshowRepository $repository,
        private readonly SlideshowShareRepository $shares,
        private readonly CurrentAccount $currentAccount,
        private readonly ShareRecipients $recipients,
        private readonly PostRepository $posts,
        private readonly EntityManagerInterface $em,
        private readonly MediaAttachmentRepository $media,
    ) {
    }

    /**
     * Liste des diaporamas, avec les comptes avec qui chacun est partagé ; les diaporamas cochés se partagent d'un coup
     * avec un ou plusieurs comptes.
     */
    #[Route('/diaporamas', name: 'app_slideshows', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $account = $this->currentAccount->require();
        $mine = $account->isLocal() ? $this->repository->ownedBy($account) : [];
        $received = $this->shares->receivedBy($account);
        $form = null;
        if ([] !== $mine) {
            $form = $this->createForm(SlideshowShareType::class, options: ['slideshows' => $mine, 'action' => $this->generateUrl('app_slideshows')]);
            $form->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid()) {
                /** @var array{account: string, slideshows: list<Slideshow>} $data */
                $data = $form->getData();
                try {
                    $recipients = $this->recipients->resolve($data['account']);
                    $this->slideshows->shareAll($data['slideshows'], $recipients);
                    $this->addFlash('success', \sprintf(
                        '%s partagé%s avec %s.',
                        1 === \count($data['slideshows']) ? \sprintf('Diaporama « %s »', $data['slideshows'][0]->getTitle()) : \sprintf('%d diaporamas', \count($data['slideshows'])),
                        \count($data['slideshows']) > 1 ? 's' : '',
                        implode(', ', array_map(static fn (Account $recipient): string => $recipient->getDisplayName(), $recipients)),
                    ));

                    return $this->redirectToRoute('app_slideshows', status: Response::HTTP_SEE_OTHER);
                } catch (\DomainException $e) {
                    $form->get('account')->addError(new FormError($e->getMessage()));
                }
            }
        } elseif ($request->isMethod('POST')) {
            throw $this->createNotFoundException('Aucun diaporama à partager.');
        }
        $this->tidy([...$mine, ...array_map(static fn (SlideshowShare $share): Slideshow => $share->getSlideshow(), $received)]);
        $submitted = $form?->isSubmitted() ?? false;
        // Onglet demandé, s'il a du contenu ; sinon celui qui en a (mes diaporamas d'abord).
        $tab = !$submitted && self::TAB_SHARED === $request->query->getString('onglet') && [] !== $received ? 'shared' : ([] !== $mine || [] === $received ? 'mine' : 'shared');
        $postCounts = [];
        foreach ($mine as $slideshow) {
            $postCounts[$slideshow->getPublicId()] = \count(SlideshowSettings::postIds($slideshow->getSettings()['posts'] ?? null));
        }

        return $this->render('slideshow/index.html.twig', [
            'tab' => $tab,
            'mine' => $mine,
            'received' => $received,
            'shares' => $this->shares->ofEach($mine),
            'covers' => $this->covers([...$mine, ...array_map(static fn (SlideshowShare $share): Slideshow => $share->getSlideshow(), $received)]),
            'postCounts' => $postCounts,
            'canCreate' => $account->isLocal(),
            'form' => $form,
        ], new Response(status: $submitted ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/diaporamas/{id}/partage', name: 'app_slideshow_share', requirements: ['id' => Requirement::UID_BASE58], methods: ['GET', 'POST'])]
    public function share(string $id, Request $request): Response
    {
        $account = $this->currentAccount->require();
        $slideshow = $this->owned($account, $id);
        $form = $this->createForm(SlideshowShareType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{account: string} $data */
            $data = $form->getData();
            try {
                $recipients = $this->recipients->resolve($data['account']);
                $this->slideshows->shareAll([$slideshow], $recipients);
                $names = implode(', ', array_map(static fn (Account $recipient): string => $recipient->getDisplayName(), $recipients));
                $remote = array_filter($recipients, static fn (Account $recipient): bool => !$recipient->isLocal());
                $this->addFlash('success', match (true) {
                    [] === $remote => \sprintf('Diaporama partagé avec %s.', $names),
                    1 === \count($recipients) => \sprintf('Diaporama partagé avec %s : un message privé lui envoie le lien.', $names),
                    default => \sprintf('Diaporama partagé avec %s : les comptes du fédivers reçoivent le lien par message privé.', $names),
                });

                return $this->redirectToRoute('app_slideshow_share', ['id' => $slideshow->getPublicId()], Response::HTTP_SEE_OTHER);
            } catch (\DomainException $e) {
                $form->get('account')->addError(new FormError($e->getMessage()));
            }
        }

        return $this->render('slideshow/share.html.twig', [
            'slideshow' => $slideshow,
            'form' => $form,
            'shares' => $this->shares->of($slideshow),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/diaporamas/{id}/partage/{share}/retirer', name: 'app_slideshow_unshare', requirements: ['id' => Requirement::UID_BASE58, 'share' => Requirement::UID_BASE58], methods: ['POST'])]
    public function unshare(string $id, string $share, Request $request): RedirectResponse
    {
        $slideshow = $this->owned($this->currentAccount->require(), $id);
        $this->checkToken('slideshow-unshare-'.$share, $request);
        $shareId = PublicId::decode($share);
        $found = $shareId instanceof \Symfony\Component\Uid\Uuid ? $this->shares->find($shareId) : null;
        if (!$found instanceof SlideshowShare || !$found->getSlideshow()->getId()->equals($slideshow->getId())) {
            throw $this->createNotFoundException('Partage introuvable.');
        }
        $name = $found->getRecipient()->getDisplayName();
        $this->slideshows->unshare($found);
        $this->addFlash('success', \sprintf('%s n’a plus accès au diaporama.', $name));

        return $this->redirectToRoute('app_slideshow_share', ['id' => $slideshow->getPublicId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/diaporamas/{id}/supprimer', name: 'app_slideshow_delete', requirements: ['id' => Requirement::UID_BASE58], methods: ['POST'])]
    public function delete(string $id, Request $request): RedirectResponse
    {
        $slideshow = $this->owned($this->currentAccount->require(), $id);
        $this->checkToken('slideshow-delete-'.$id, $request);
        $title = $slideshow->getTitle();
        $this->slideshows->delete($slideshow);
        $this->addFlash('success', \sprintf('Diaporama « %s » supprimé.', $title));

        return $this->redirectToRoute('app_slideshows', status: Response::HTTP_SEE_OTHER);
    }

    /**
     * Diaporama partagé avec moi, retiré de ma liste : le partage prend fin, comme si son autrice ou son auteur l'avait
     * retiré (sa notification disparaît).
     */
    #[Route('/diaporamas/{id}/retirer', name: 'app_slideshow_leave', requirements: ['id' => Requirement::UID_BASE58], methods: ['POST'])]
    public function leave(string $id, Request $request): RedirectResponse
    {
        $account = $this->currentAccount->require();
        $slideshow = $this->repository->findByPublicId($id);
        $share = $slideshow instanceof Slideshow ? $this->shares->findFor($slideshow, $account) : null;
        if (!$share instanceof SlideshowShare) {
            throw $this->createNotFoundException('Ce diaporama ne vous est pas partagé.');
        }
        $this->checkToken('slideshow-leave-'.$id, $request);
        $title = $slideshow->getTitle();
        $this->slideshows->unshare($share);
        $this->addFlash('success', \sprintf('Diaporama « %s » retiré de votre liste.', $title));

        return $this->redirectToRoute('app_slideshows', ['onglet' => self::TAB_SHARED], Response::HTTP_SEE_OTHER);
    }

    /**
     * Diaporamas enregistrés avant la v0.9.87 : leur sélection gardait les publications cochées hors de leur période
     * (couverture et nombre de publications faux). Remise en ordre une fois, sans changer leur date de modification.
     *
     * @param list<Slideshow> $slideshows
     */
    private function tidy(array $slideshows): void
    {
        $changed = false;
        foreach ($slideshows as $slideshow) {
            if ($slideshow->hasPostsInPeriod()) {
                continue;
            }
            $settings = SlideshowSettings::fromSaved($slideshow->getSettings());
            $slideshow->keepPosts(SlideshowSettings::inPeriodOnly($settings, $this->posts->chosenForSlideshow($slideshow->getOwner(), $settings->posts)));
            $changed = true;
        }
        if ($changed) {
            $this->em->flush();
        }
    }

    /**
     * Image de couverture de chaque diaporama (identifiant public → média) : celle choisie dans l'écran de réglage,
     * si elle fait toujours partie du diaporama ; sinon le premier média prêt de ses premières publications (une requête
     * par autrice ou auteur). Sans publication restante, pas de couverture.
     *
     * @param list<Slideshow> $slideshows
     *
     * @return array<string, MediaAttachment>
     */
    private function covers(array $slideshows): array
    {
        $firsts = [];
        $byOwner = [];
        foreach ($slideshows as $slideshow) {
            $firsts[$slideshow->getPublicId()] = \array_slice(SlideshowSettings::postIds($slideshow->getSettings()['posts'] ?? null), 0, 3);
            $byOwner[$slideshow->getOwner()->getId()->toRfc4122()] ??= ['owner' => $slideshow->getOwner(), 'ids' => []];
            array_push($byOwner[$slideshow->getOwner()->getId()->toRfc4122()]['ids'], ...$firsts[$slideshow->getPublicId()]);
        }
        $posts = [];
        foreach ($byOwner as ['owner' => $owner, 'ids' => $ids]) {
            foreach ($this->posts->chosenForSlideshow($owner, array_values(array_unique($ids))) as $post) {
                $posts[$post->getPublicId()] = $post;
            }
        }
        // Couverture choisie dans l'écran de réglage : un média d'une publication retenue, encore prêt.
        $chosen = [];
        foreach ($slideshows as $slideshow) {
            $cover = $slideshow->getSettings()['cover'] ?? null;
            if (\is_string($cover) && '' !== $cover) {
                $chosen[$slideshow->getPublicId()] = $cover;
            }
        }
        $media = $this->media->byPublicIds(array_values($chosen));
        $covers = [];
        foreach ($slideshows as $slideshow) {
            $picked = $media[$chosen[$slideshow->getPublicId()] ?? ''] ?? null;
            $post = $picked?->getPost();
            if (null !== $post && $picked->isReady() && $post->getAccount()->getId()->equals($slideshow->getOwner()->getId())
                && \in_array($post->getPublicId(), SlideshowSettings::postIds($slideshow->getSettings()['posts'] ?? null), true)) {
                $covers[$slideshow->getPublicId()] = $picked;
            }
        }
        foreach ($firsts as $slideshow => $ids) {
            if (isset($covers[$slideshow])) {
                continue;
            }
            foreach ($ids as $id) {
                $ready = isset($posts[$id]) ? $posts[$id]->getMedia()->filter(static fn (MediaAttachment $media): bool => $media->isReady())->first() : false;
                if ($ready instanceof MediaAttachment) {
                    $covers[$slideshow] = $ready;
                    break;
                }
            }
        }

        return $covers;
    }

    private function owned(Account $account, string $id): Slideshow
    {
        return $this->repository->findOwned($account, $id) ?? throw $this->createNotFoundException('Diaporama introuvable.');
    }

    private function checkToken(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide. Rechargez la page et réessayez.');
        }
    }
}
