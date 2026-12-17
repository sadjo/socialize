<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Application\Account\RegistrationPolicy;
use App\Core\Application\Feed\Cursor;
use App\Core\Application\Feed\TimelinePage;
use App\Core\Application\Story\StoryFeed;
use App\Core\Infrastructure\Doctrine\AccountRepository;
use App\Core\Infrastructure\Doctrine\LikeRepository;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Web\Feed\CommentPreviews;
use App\Web\Feed\NextPage;
use App\Web\Security\CurrentAccount;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class FeedController extends AbstractController
{
    private const int PAGE_SIZE = 10;
    private const string TAB_FOLLOWING = 'abonnements';
    private const string TAB_FEDERATED = 'federe';

    public function __construct(
        private readonly PostRepository $posts,
        private readonly LikeRepository $likes,
        private readonly CurrentAccount $currentAccount,
        private readonly CommentPreviews $commentPreviews,
        /** Accueil réduit au formulaire de connexion pour les visiteurs (temporaire, variable HOME_LOGIN_ONLY). */
        #[Autowire(env: 'bool:HOME_LOGIN_ONLY')]
        private readonly bool $homeLoginOnly = false,
    ) {
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function home(Request $request, AccountRepository $accounts, RegistrationPolicy $registration, StoryFeed $stories, AuthenticationUtils $authentication): Response
    {
        $viewer = $this->currentAccount->get();
        // Instance pas encore ouverte au public : l'accueil des visiteurs se limite au formulaire de connexion.
        if (!$viewer instanceof \App\Core\Domain\Account\Account && $this->homeLoginOnly) {
            return $this->render('security/home.html.twig', [
                // Erreur d'une tentative de connexion (renvoyée ici depuis /connexion).
                'error' => $authentication->getLastAuthenticationError(),
                'last_email' => $authentication->getLastUsername(),
                'registration_open' => $registration->isOpen(),
            ]);
        }
        if (!$viewer instanceof \App\Core\Domain\Account\Account) {
            return $this->renderFeed($request, 'welcome', $this->posts->localTimeline($this->cursor($request), self::PAGE_SIZE), static fn (): array => [
                'registration_open' => $registration->isOpen(),
            ]);
        }

        // Onglets Abonnements (tous les comptes suivis), Instance (ceux de l'instance, onglet par défaut) et Fédéré
        // (ceux du fédivers). Une valeur inconnue, ou l'ancien « ?fil=instance », mène à l'onglet Instance.
        $filter = $request->query->getString('fil');
        $local = match ($filter) {
            self::TAB_FOLLOWING => null,
            self::TAB_FEDERATED => false,
            default => true,
        };
        $routeParams = true === $local ? [] : ['fil' => $filter];

        return $this->renderFeed($request, 'home', $this->posts->homeTimeline($viewer, $this->cursor($request), self::PAGE_SIZE, $local), static fn (): array => [
            'suggestions' => $accounts->suggestionsFor($viewer),
            'story_groups' => $stories->barFor($viewer),
        ], ['subtab' => match ($local) {
            true => 'local',
            false => 'federated',
            null => 'all',
        }, 'route_params' => $routeParams]);
    }

    #[Route('/local', name: 'app_feed_local', methods: ['GET'])]
    public function local(Request $request, AccountRepository $accounts): Response
    {
        $viewer = $this->currentAccount->get();

        return $this->renderFeed($request, 'local', $this->posts->localTimeline($this->cursor($request), self::PAGE_SIZE), static fn (): array => [
            'suggestions' => $viewer instanceof \App\Core\Domain\Account\Account ? $accounts->suggestionsFor($viewer) : [],
        ]);
    }

    /**
     * Ancien fil fédéré public : remplacé par l'onglet Fédéré de « Publications » (comptes suivis du fédivers).
     */
    #[Route('/federated', name: 'app_feed_federated', methods: ['GET'])]
    public function federated(): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        return $this->redirectToRoute('app_home', ['fil' => self::TAB_FEDERATED], Response::HTTP_MOVED_PERMANENTLY);
    }

    /**
     * @param \Closure(): array<string, mixed> $extra  blocs autour du fil (suggestions, stories…), calculés pour une
     *                                                 page complète seulement
     * @param array<string, mixed>             $shared paramètres utiles aussi aux pages suivantes (onglet)
     */
    private function renderFeed(Request $request, string $tab, TimelinePage $page, \Closure $extra, array $shared = []): Response
    {
        $this->commentPreviews->prime($page->posts);
        $parameters = $shared + [
            'tab' => $tab,
            'page' => $page,
            'liked' => $this->likes->likedAmong($this->currentAccount->get(), $page->posts),
            'route' => $request->attributes->getString('_route'),
        ];

        // Page suivante, chargée au défilement (infinite_list_controller) : seulement les publications, en flux Turbo.
        if (NextPage::requested($request)) {
            return $this->render('feed/_page.stream.html.twig', $parameters);
        }

        return $this->render('feed/index.html.twig', $parameters + $extra());
    }

    private function cursor(Request $request): ?Cursor
    {
        return Cursor::fromString($request->query->getString('apres') ?: null);
    }
}
