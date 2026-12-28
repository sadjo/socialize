<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Domain\Account\User;
use App\Core\Domain\Post\Visibility;
use App\Crosspost\Meta\Application\InstagramConnections;
use App\Crosspost\Meta\Application\InstagramException;
use App\Crosspost\Meta\Application\InstagramPublishing;
use App\Crosspost\Meta\Domain\InstagramAppSettings;
use App\Crosspost\Meta\Domain\InstagramConnection;
use App\Crosspost\Meta\Domain\InstagramCrosspost;
use App\Crosspost\Meta\Infrastructure\Doctrine\InstagramCrosspostRepository;
use App\Import\Instagram\Infrastructure\Doctrine\InstagramImportRepository;
use App\Integration\Mastodon\Domain\MastodonUser;
use App\Web\Form\InstagramAppType;
use App\Web\Form\InstagramRulesType;
use App\Web\Security\CurrentAccount;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Crosspost Instagram : connexion du compte professionnel (OAuth), règles par défaut, nouvel essai d'un envoi.
 */
final class InstagramController extends AbstractController
{
    private const string STATE = 'instagram_oauth_state';

    public function __construct(
        private readonly InstagramConnections $connections,
        private readonly CurrentAccount $currentAccount,
        private readonly ClockInterface $clock,
        #[Autowire(env: 'DEFAULT_URI')]
        private readonly string $defaultUri,
    ) {
    }

    /**
     * Instagram dans les réglages : publier aussi sur Instagram (publieurs) et importer son archive (droit d'import).
     * Un compte Mastodon autorisé à importer n'y voit que l'import.
     */
    #[Route('/settings/instagram', name: 'app_settings_instagram', methods: ['GET', 'POST'])]
    #[IsGranted(new Expression("is_granted('".User::ROLE_PUBLISHER."') or (is_granted('".MastodonUser::ROLE."') and is_granted('".User::ROLE_INSTAGRAM_IMPORTER."'))"), message: 'Votre compte n’a pas le droit de publier.')]
    public function settings(Request $request, InstagramImportRepository $imports): Response
    {
        $account = $this->currentAccount->require();
        $import = $this->isGranted(User::ROLE_INSTAGRAM_IMPORTER) ? ['active' => $imports->activeFor($account)] : null;
        if (!$this->isGranted(User::ROLE_PUBLISHER)) {
            return $this->render('settings/instagram.html.twig', ['account' => $account, 'crosspost' => false, 'import' => $import]);
        }
        $connection = $this->connections->of($account);
        $form = null;
        if ($connection instanceof InstagramConnection) {
            $form = $this->createForm(InstagramRulesType::class, ['visibilities' => $connection->getAutoVisibilities(), 'stories' => $connection->sharesStories()]);
            $form->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid()) {
                /** @var array{visibilities: list<Visibility>, stories: bool} $data */
                $data = $form->getData();
                $this->connections->chooseRules($connection, $data['visibilities'], $data['stories']);
                $this->addFlash('success', 'Règles du crosspost Instagram enregistrées.');

                return $this->redirectToRoute('app_settings_instagram', status: Response::HTTP_SEE_OTHER);
            }
        }

        // Application Meta propre au compte (sinon celle de l'instance, si elle en a une).
        $own = $this->connections->ownApp($account);
        $appForm = $this->createForm(InstagramAppType::class, ['appId' => $own?->getAppId(), 'configId' => $own?->getConfigId()], ['has_secret' => $own instanceof InstagramAppSettings]);
        $appForm->handleRequest($request);
        if ($appForm->isSubmitted() && $appForm->isValid()) {
            /** @var array{appId: string, secret: ?string, configId: ?string} $data */
            $data = $appForm->getData();
            try {
                $this->connections->saveApp($account, $data['appId'], $data['secret'], $data['configId']);
                $this->addFlash('success', 'Application Meta enregistrée.');

                return $this->redirectToRoute('app_settings_instagram', status: Response::HTTP_SEE_OTHER);
            } catch (InstagramException $e) {
                $appForm->get('secret')->addError(new \Symfony\Component\Form\FormError($e->getMessage()));
            }
        }

        return $this->render('settings/instagram.html.twig', [
            'account' => $account,
            'connection' => $connection,
            'expired' => $connection?->isExpired($this->clock->now()) ?? false,
            'available' => $this->connections->isAvailable($account),
            'own_app' => $own,
            'own_app_unreadable' => $own instanceof InstagramAppSettings && !$this->connections->isReadable($own),
            'instance_app' => $this->connections->hasInstanceApp(),
            'app_form' => $appForm,
            'redirect_uri' => $this->redirectUri(),
            'form' => $form,
            'crosspost' => true,
            'import' => $import,
        ]);
    }

    /**
     * Vers Instagram : l'utilisateur s'y connecte et autorise la publication.
     */
    #[IsGranted(User::ROLE_PUBLISHER, message: 'Votre compte n’a pas le droit de publier.')]
    #[Route('/settings/instagram/connect', name: 'app_settings_instagram_connect', methods: ['POST'])]
    public function connect(Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('instagram-connect', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide. Rechargez la page et réessayez.');
        }
        $account = $this->currentAccount->require();
        if (!$this->connections->isAvailable($account)) {
            $this->addFlash('error', 'Réglez d’abord l’application Meta à utiliser.');

            return $this->redirectToRoute('app_settings_instagram', status: Response::HTTP_SEE_OTHER);
        }
        $state = bin2hex(random_bytes(16));
        $request->getSession()->set(self::STATE, $state);

        return new RedirectResponse($this->connections->authorizeUrl($account, $this->redirectUri(), $state), Response::HTTP_SEE_OTHER);
    }

    /**
     * Retour d'Instagram : code échangé contre un jeton, après vérification de l'état (contre la falsification).
     */
    #[IsGranted(User::ROLE_PUBLISHER, message: 'Votre compte n’a pas le droit de publier.')]
    #[Route('/reglages/instagram/retour', name: 'app_settings_instagram_callback', methods: ['GET'])]
    public function callback(Request $request): RedirectResponse
    {
        $expected = $request->getSession()->remove(self::STATE);
        $state = $request->query->getString('state');
        if (!\is_string($expected) || '' === $state || !hash_equals($expected, $state)) {
            $this->addFlash('error', 'La connexion à Instagram a expiré ou ne vient pas de cette page : recommencez.');

            return $this->redirectToRoute('app_settings_instagram', status: Response::HTTP_SEE_OTHER);
        }
        if ($request->query->has('error')) {
            $this->addFlash('error', 'Connexion à Instagram annulée.');

            return $this->redirectToRoute('app_settings_instagram', status: Response::HTTP_SEE_OTHER);
        }
        // Instagram ajoute « #_ » à l'adresse de retour : il ne fait pas partie du code.
        $code = (string) preg_replace('/#_$/', '', $request->query->getString('code'));
        try {
            $connection = $this->connections->connect($this->currentAccount->require(), $code, $this->redirectUri());
            $this->addFlash('success', \sprintf('Instagram connecté (@%s).', $connection->getUsername()));
        } catch (InstagramException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_settings_instagram', status: Response::HTTP_SEE_OTHER);
    }

    #[IsGranted(User::ROLE_PUBLISHER, message: 'Votre compte n’a pas le droit de publier.')]
    #[Route('/settings/instagram/app/remove', name: 'app_settings_instagram_app_remove', methods: ['POST'])]
    public function removeApp(Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('instagram-app-remove', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide. Rechargez la page et réessayez.');
        }
        $this->connections->removeApp($this->currentAccount->require());
        $this->addFlash('success', 'Application Meta retirée.');

        return $this->redirectToRoute('app_settings_instagram', status: Response::HTTP_SEE_OTHER);
    }

    #[IsGranted(User::ROLE_PUBLISHER, message: 'Votre compte n’a pas le droit de publier.')]
    #[Route('/settings/instagram/disconnect', name: 'app_settings_instagram_disconnect', methods: ['POST'])]
    public function disconnect(Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('instagram-disconnect', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide. Rechargez la page et réessayez.');
        }
        $this->connections->disconnect($this->currentAccount->require());
        $this->addFlash('success', 'Instagram déconnecté. Les publications déjà envoyées restent sur Instagram.');

        return $this->redirectToRoute('app_settings_instagram', status: Response::HTTP_SEE_OTHER);
    }

    /**
     * Envoi après coup d'une publication déjà en ligne (menu ⋯, ou bouton de sa page).
     */
    #[IsGranted(User::ROLE_PUBLISHER, message: 'Votre compte n’a pas le droit de publier.')]
    #[Route('/p/{id}/instagram', name: 'app_post_instagram', requirements: ['id' => Requirement::UID_BASE58], methods: ['POST'])]
    public function sendPost(string $id, Request $request, \App\Core\Infrastructure\Doctrine\PostRepository $posts, InstagramPublishing $publishing): RedirectResponse
    {
        $post = $posts->findByPublicId($id);
        if (!$post instanceof \App\Core\Domain\Post\Post || !$post->isOwnedBy($this->currentAccount->require())) {
            throw new NotFoundHttpException();
        }
        if (!$this->isCsrfTokenValid('instagram-send-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide. Rechargez la page et réessayez.');
        }
        try {
            $this->addFlash('success', $publishing->sendExisting($post) instanceof InstagramCrosspost ? 'Envoi vers Instagram en cours.' : 'Envoi vers Instagram dès que la vidéo sera prête.');
        } catch (InstagramException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        // Retour sur la page affichée (menu ⋯ du fil, du profil…), si elle est sur cette instance.
        $referer = parse_url((string) $request->headers->get('referer'));
        $path = \is_array($referer) ? $referer['path'] ?? '' : '';
        if (\is_array($referer) && ($referer['host'] ?? null) === $request->getHost() && str_starts_with($path, '/') && !str_starts_with($path, '//')) {
            return $this->redirect($path.(isset($referer['query']) ? '?'.$referer['query'] : ''), Response::HTTP_SEE_OTHER);
        }

        return $this->redirectToRoute('app_post_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /**
     * Relance d'un envoi : après un échec, s'il est bloqué, ou pour republier (la publication Instagram précédente
     * est d'abord supprimée si possible).
     */
    #[IsGranted(User::ROLE_PUBLISHER, message: 'Votre compte n’a pas le droit de publier.')]
    #[Route('/instagram/crossposts/{id}/retry', name: 'app_instagram_retry', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function retry(string $id, Request $request, InstagramCrosspostRepository $crossposts, InstagramPublishing $publishing, TranslatorInterface $translator): RedirectResponse
    {
        $crosspost = $crossposts->find(Uuid::fromString($id));
        if (!$crosspost instanceof InstagramCrosspost || !$crosspost->getAccount()->getId()->equals($this->currentAccount->require()->getId())) {
            throw new NotFoundHttpException();
        }
        if (!$this->isCsrfTokenValid('instagram-retry-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide. Rechargez la page et réessayez.');
        }
        if (!$publishing->canRelaunch($crosspost)) {
            $this->addFlash('error', 'L’envoi vers Instagram est en cours : il pourra être relancé s’il n’a pas abouti dans un quart d’heure.');
        } else {
            $notice = $publishing->retry($crosspost);
            // Complément traduit ici ; le reste du message l'est à l'affichage (modèle).
            $this->addFlash('success', null !== $notice ? \sprintf('Nouvel envoi vers Instagram en cours. %s', $translator->trans($notice)) : 'Nouvel envoi vers Instagram en cours.');
        }
        $post = $crosspost->getPost();

        return $post instanceof \App\Core\Domain\Post\Post
            ? $this->redirectToRoute('app_post_show', ['id' => $post->getPublicId()], Response::HTTP_SEE_OTHER)
            : $this->redirectToRoute('app_story_manage', status: Response::HTTP_SEE_OTHER);
    }

    /**
     * Adresse de retour déclarée dans l'application Meta : https://<instance>/reglages/instagram/retour.
     */
    private function redirectUri(): string
    {
        $parts = parse_url($this->defaultUri);
        $base = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? 'localhost').(isset($parts['port']) ? ':'.$parts['port'] : '');

        return $base.$this->generateUrl('app_settings_instagram_callback');
    }
}
