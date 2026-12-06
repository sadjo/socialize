<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Domain\Account\Account;
use App\Core\Infrastructure\Doctrine\AccountRepository;
use App\Core\Infrastructure\Doctrine\AudienceGroupRepository;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Integration\Openverse\Application\MusicLibrary;
use App\Integration\Openverse\Application\OpenverseException;
use App\Web\Controller\Payload\ScreenState;
use App\Web\Form\SlideshowType;
use App\Web\Security\CurrentAccount;
use App\Web\Slideshow\SlideshowData;
use App\Web\Slideshow\SlideshowScreens;
use App\Web\Slideshow\SlideshowSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Diaporama sur un téléviseur (prototype) : le navigateur du téléviseur ouvre /tv, qui affiche un code ; le
 * téléphone prépare le diaporama, saisit ce code, puis pilote le téléviseur (voir SlideshowScreens).
 */
final class SlideshowTvController extends AbstractController
{
    private const string USERNAME = '[A-Za-z0-9_](?:[A-Za-z0-9_.\-]{0,98}[A-Za-z0-9_])?';
    private const string TOKEN = '[0-9a-f]{32}';
    private const string CSRF = 'slideshow-tv';

    /* ---------- Téléviseur (sans compte : son jeton lui sert d'accès) ---------- */

    #[Route('/tv', name: 'app_tv', methods: ['GET'])]
    public function screen(SlideshowScreens $screens): Response
    {
        $screen = $screens->openScreen();

        return $this->noStore($this->render('slideshow/tv_pair.html.twig', [
            'code' => $screen['code'],
            'statusUrl' => $this->generateUrl('app_tv_status', ['token' => $screen['token']]),
            'playUrl' => $this->generateUrl('app_tv_play', ['token' => $screen['token']]),
        ]));
    }

    /** Écran en attente : relié (le diaporama est prêt), en attente du code, ou expiré. */
    #[Route('/tv/{token}/attente', name: 'app_tv_status', requirements: ['token' => self::TOKEN], methods: ['GET'])]
    public function status(string $token, SlideshowScreens $screens): JsonResponse
    {
        $status = null !== $screens->screenData($token) ? 'paired' : (null !== $screens->screen($token) ? 'waiting' : 'gone');

        return new JsonResponse(['status' => $status]);
    }

    #[Route('/tv/{token}', name: 'app_tv_play', requirements: ['token' => self::TOKEN], methods: ['GET'])]
    public function play(string $token, SlideshowScreens $screens): Response
    {
        $data = $screens->screenData($token);
        if (null === $data) {
            return $this->redirectToRoute('app_tv');
        }

        return $this->noStore($this->render('slideshow/play.html.twig', [
            'data' => $data,
            'tv' => [
                'commands' => $this->generateUrl('app_tv_commands', ['token' => $token]),
                'state' => $this->generateUrl('app_tv_state', ['token' => $token]),
            ],
        ]));
    }

    /** Commandes de la télécommande, après la dernière reçue ; 404 si l'écran n'est plus relié. */
    #[Route('/tv/{token}/commandes', name: 'app_tv_commands', requirements: ['token' => self::TOKEN], methods: ['GET'])]
    public function commands(string $token, Request $request, SlideshowScreens $screens): JsonResponse
    {
        if (null === $screens->screenData($token)) {
            return new JsonResponse(['commands' => []], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['commands' => $screens->commands($token, $request->query->getInt('apres'))]);
    }

    #[Route('/tv/{token}/etat', name: 'app_tv_state', requirements: ['token' => self::TOKEN], methods: ['POST'])]
    public function state(string $token, #[MapRequestPayload] ScreenState $state, SlideshowScreens $screens): Response
    {
        $screens->report($token, $state->toArray());

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /* ---------- Téléphone (télécommande, réservée à l'autrice ou l'auteur) ---------- */

    #[Route('/@{username}/diaporama/televiseur', name: 'app_slideshow_tv_start', requirements: ['username' => self::USERNAME], methods: ['POST'])]
    public function start(string $username, Request $request, CurrentAccount $currentAccount, AccountRepository $accounts, PostRepository $posts, AudienceGroupRepository $groups, SlideshowData $data, MusicLibrary $music, SlideshowScreens $screens, EntityManagerInterface $em): RedirectResponse
    {
        $account = $this->owner($username, $currentAccount, $accounts);
        $form = $this->createForm(SlideshowType::class, options: ['groups' => $groups->ownedBy($account)]);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->back($account, 'Les réglages du diaporama ne sont pas valides.');
        }

        /** @var array{posts: ?string, from: ?\DateTimeImmutable, to: ?\DateTimeImmutable, media: string, order: string, photoDuration: int, allMedia: bool, captions: bool, postMusic: bool, loop: bool, framing: string, visibility: list<string>, music: array{track: ?string, start: ?string}} $values */
        $values = $form->getData();
        $settings = SlideshowSettings::fromForm($values);
        $slides = $data->slides($posts->forSlideshow($account, SlideshowType::MAX_POSTS), $settings);
        $em->flush();
        if ([] === $slides) {
            return $this->back($account, 'Aucune photo ni vidéo ne correspond à ces réglages.');
        }

        try {
            $choice = $music->choice($values['music']['track'], (int) $values['music']['start']);
        } catch (OpenverseException $e) {
            return $this->back($account, $e->getMessage());
        }

        // Sur le téléviseur, quitter le diaporama ramène à l'écran d'attente (nouveau code).
        $id = $screens->openRemote($account->getId()->toRfc4122(), $data->build($slides, $settings, $choice, $this->generateUrl('app_tv'), \sprintf('Diaporama de %s', $account->getDisplayName())));

        return $this->redirectToRoute('app_slideshow_tv', ['username' => $account->getUsername(), 'id' => $id], Response::HTTP_SEE_OTHER);
    }

    #[Route('/@{username}/diaporama/televiseur/{id}', name: 'app_slideshow_tv', requirements: ['username' => self::USERNAME, 'id' => self::TOKEN], methods: ['GET'])]
    public function remote(string $username, string $id, CurrentAccount $currentAccount, AccountRepository $accounts, SlideshowScreens $screens): Response
    {
        $account = $this->owner($username, $currentAccount, $accounts);
        $session = $this->session($account, $id, $screens);

        return $this->render('slideshow/tv_remote.html.twig', [
            'account' => $account,
            'id' => $id,
            'paired' => null !== $session['screen'],
            'total' => \is_array($session['data']['slides'] ?? null) ? \count($session['data']['slides']) : 0,
            'title' => \is_string($session['data']['title'] ?? null) ? $session['data']['title'] : 'Diaporama',
        ]);
    }

    #[Route('/@{username}/diaporama/televiseur/{id}/code', name: 'app_slideshow_tv_pair', requirements: ['username' => self::USERNAME, 'id' => self::TOKEN], methods: ['POST'])]
    public function pair(string $username, string $id, Request $request, CurrentAccount $currentAccount, AccountRepository $accounts, SlideshowScreens $screens): RedirectResponse
    {
        $account = $this->owner($username, $currentAccount, $accounts);
        $this->session($account, $id, $screens);
        $code = preg_replace('/\D/', '', $request->request->getString('code')) ?? '';
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            $this->addFlash('error', 'La page a expiré : réessayez.');
        } elseif (6 !== \strlen($code) || !$screens->pair($id, $code)) {
            $this->addFlash('error', 'Ce code ne correspond à aucun téléviseur en attente : vérifiez le code affiché, ou rechargez la page du téléviseur.');
        }

        return $this->redirectToRoute('app_slideshow_tv', ['username' => $account->getUsername(), 'id' => $id], Response::HTTP_SEE_OTHER);
    }

    #[Route('/@{username}/diaporama/televiseur/{id}/commande', name: 'app_slideshow_tv_command', requirements: ['username' => self::USERNAME, 'id' => self::TOKEN], methods: ['POST'])]
    public function command(string $username, string $id, Request $request, CurrentAccount $currentAccount, AccountRepository $accounts, SlideshowScreens $screens): Response
    {
        $account = $this->owner($username, $currentAccount, $accounts);
        $this->session($account, $id, $screens);
        $action = $request->request->getString('action');
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token')) || !\in_array($action, SlideshowScreens::ACTIONS, true)) {
            return new Response(status: Response::HTTP_BAD_REQUEST);
        }
        $screens->command($id, $action);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /** État du téléviseur (diapositive affichée, pause…), lu par la télécommande. */
    #[Route('/@{username}/diaporama/televiseur/{id}/etat', name: 'app_slideshow_tv_state', requirements: ['username' => self::USERNAME, 'id' => self::TOKEN], methods: ['GET'])]
    public function remoteState(string $username, string $id, CurrentAccount $currentAccount, AccountRepository $accounts, SlideshowScreens $screens): JsonResponse
    {
        $account = $this->owner($username, $currentAccount, $accounts);
        $session = $this->session($account, $id, $screens);

        return new JsonResponse(['paired' => null !== $session['screen'], 'state' => $screens->state($id), 'now' => time()]);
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

    /**
     * @return array{owner: string, data: array<string, mixed>, screen: ?string}
     */
    private function session(Account $account, string $id, SlideshowScreens $screens): array
    {
        $session = $screens->remote($id);
        if (null === $session || $account->getId()->toRfc4122() !== $session['owner']) {
            throw new NotFoundHttpException('Cette télécommande n’existe plus : relancez le diaporama depuis ses réglages.');
        }

        return $session;
    }

    private function back(Account $account, string $error): RedirectResponse
    {
        $this->addFlash('error', $error);

        return $this->redirectToRoute('app_slideshow', ['username' => $account->getUsername()], Response::HTTP_SEE_OTHER);
    }

    private function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
