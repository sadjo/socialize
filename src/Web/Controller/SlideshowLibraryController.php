<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Application\Slideshow\Slideshows;
use App\Core\Domain\Account\Account;
use App\Core\Domain\PublicId;
use App\Core\Domain\Slideshow\Slideshow;
use App\Core\Domain\Slideshow\SlideshowShare;
use App\Core\Infrastructure\Doctrine\AccountRepository;
use App\Core\Infrastructure\Doctrine\SlideshowRepository;
use App\Core\Infrastructure\Doctrine\SlideshowShareRepository;
use App\Federation\Application\RemoteAccounts;
use App\Federation\Infrastructure\FederationException;
use App\Web\Form\SlideshowShareType;
use App\Web\Security\CurrentAccount;
use App\Web\Slideshow\SlideshowSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Écran Diaporamas : onglets « Mes diaporamas » (enregistrés depuis Créer › Diaporama) et « Partagés avec moi » ;
 * partage d'un diaporama avec des comptes d'ici ou du fédivers, suppression, et retrait d'un diaporama partagé avec moi.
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
    ) {
    }

    #[Route('/diaporamas', name: 'app_slideshows', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $account = $this->currentAccount->require();
        $mine = $account->isLocal() ? $this->repository->ownedBy($account) : [];
        $received = $this->shares->receivedBy($account);
        // Onglet demandé, s'il a du contenu ; sinon celui qui en a (mes diaporamas d'abord).
        $tab = self::TAB_SHARED === $request->query->getString('onglet') && [] !== $received ? 'shared' : ([] !== $mine || [] === $received ? 'mine' : 'shared');
        $sharedCounts = [];
        $postCounts = [];
        foreach ($mine as $slideshow) {
            $sharedCounts[$slideshow->getPublicId()] = $this->shares->countOf($slideshow);
            $postCounts[$slideshow->getPublicId()] = \count(SlideshowSettings::postIds($slideshow->getSettings()['posts'] ?? null));
        }

        return $this->render('slideshow/index.html.twig', [
            'tab' => $tab,
            'mine' => $mine,
            'received' => $received,
            'sharedCounts' => $sharedCounts,
            'postCounts' => $postCounts,
            'canCreate' => $account->isLocal(),
        ]);
    }

    #[Route('/diaporamas/{id}/partage', name: 'app_slideshow_share', requirements: ['id' => Requirement::UID_BASE58], methods: ['GET', 'POST'])]
    public function share(string $id, Request $request, AccountRepository $accounts, RemoteAccounts $remote, #[Autowire(param: 'app.local_domain')] string $localDomain): Response
    {
        $account = $this->currentAccount->require();
        $slideshow = $this->owned($account, $id);
        $form = $this->createForm(SlideshowShareType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{account: string} $data */
            $data = $form->getData();
            try {
                $recipient = $this->recipient($data['account'], $accounts, $remote, $localDomain);
                $this->slideshows->share($slideshow, $recipient);
                $this->addFlash('success', $recipient->isLocal()
                    ? \sprintf('Diaporama partagé avec %s.', $recipient->getDisplayName())
                    : \sprintf('Diaporama partagé avec %s : un message privé lui envoie le lien.', $recipient->getDisplayName()));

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
     * Compte désigné par « @nom » (d'ici) ou « @nom@serveur » (d'ici ou du fédivers, trouvé par WebFinger).
     *
     * @throws \DomainException
     */
    private function recipient(string $handle, AccountRepository $accounts, RemoteAccounts $remote, string $localDomain): Account
    {
        $handle = ltrim(trim($handle), '@');
        if (preg_match('/^([A-Za-z0-9_.\-]+)@([a-z0-9\-]+(?:\.[a-z0-9\-]+)+(?::\d+)?)$/i', $handle, $m)) {
            if (mb_strtolower($m[2]) === mb_strtolower($localDomain)) {
                return $accounts->findLocal($m[1]) ?? throw new \DomainException(\sprintf('Le compte @%s n’existe pas sur cette instance.', $m[1]));
            }
            try {
                return $remote->byHandle($m[1], $m[2]);
            } catch (FederationException) {
                throw new \DomainException(\sprintf('Le compte @%s@%s est introuvable, ou son serveur ne répond pas.', $m[1], $m[2]));
            }
        }
        if (preg_match('/^[A-Za-z0-9_.\-]+$/', $handle)) {
            return $accounts->findLocal($handle) ?? throw new \DomainException(\sprintf('Le compte @%s n’existe pas sur cette instance. Pour un compte du fédivers, indiquez son adresse complète (@nom@serveur).', $handle));
        }

        throw new \DomainException('Indiquez un compte sous la forme @nom ou @nom@serveur.');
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
