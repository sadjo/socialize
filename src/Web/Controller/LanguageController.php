<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Domain\Account\Language;
use App\Web\I18n\LanguageResolver;
use App\Web\Security\CurrentAccount;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Sélecteur de langue (menu, écran de connexion, Réglages) : le choix est enregistré sur le compte connecté et dans un
 * cookie (visiteurs, et avant la connexion). « auto » revient à la langue du navigateur.
 */
final class LanguageController extends AbstractController
{
    public const string TOKEN = 'language';

    #[Route('/language', name: 'app_language', methods: ['POST'])]
    public function __invoke(Request $request, CurrentAccount $currentAccount, EntityManagerInterface $em): RedirectResponse
    {
        $back = $this->back($request);
        if (!$this->isCsrfTokenValid(self::TOKEN, (string) $request->request->get('_token'))) {
            return $back;
        }
        $language = Language::tryFrom((string) $request->request->get('language'));
        $account = $currentAccount->get();
        if ($account instanceof \App\Core\Domain\Account\Account) {
            $account->chooseLanguage($language);
            $em->flush();
        }
        $back->headers->setCookie(null === $language
            ? Cookie::create(LanguageResolver::COOKIE, null, 1)
            : Cookie::create(LanguageResolver::COOKIE, $language->value, new \DateTimeImmutable('+1 year'), sameSite: Cookie::SAMESITE_LAX));

        return $back;
    }

    /**
     * Retour à la page d'où vient le choix (même site seulement), sinon à l'accueil.
     */
    private function back(Request $request): RedirectResponse
    {
        $referer = (string) $request->headers->get('referer');
        $sameSite = '' !== $referer && parse_url($referer, \PHP_URL_HOST) === $request->getHost();

        return new RedirectResponse($sameSite ? $referer : $this->generateUrl('app_home'), Response::HTTP_SEE_OTHER);
    }
}
