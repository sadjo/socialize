<?php

declare(strict_types=1);

namespace App\Web\I18n;

use App\Core\Application\Account\Languages;
use App\Core\Domain\Account\Language;
use App\Web\Security\CurrentAccount;
use Symfony\Component\HttpFoundation\Request;

/**
 * Langue de l'interface pour une requête : celle choisie par le compte connecté, sinon celle choisie par le visiteur
 * (cookie « lang »), sinon la préférée de son navigateur parmi celles proposées, sinon celle de l'instance
 * (APP_DEFAULT_LOCALE).
 */
final readonly class LanguageResolver
{
    public const string COOKIE = 'lang';

    public function __construct(
        private CurrentAccount $currentAccount,
        private Languages $languages,
    ) {
    }

    public function resolve(Request $request): Language
    {
        $chosen = $this->currentAccount->get()?->getLanguage();
        if ($chosen instanceof Language) {
            return $chosen;
        }
        $cookie = Language::tryFrom((string) $request->cookies->get(self::COOKIE));
        if ($cookie instanceof Language) {
            return $cookie;
        }
        if ('' !== (string) $request->headers->get('Accept-Language')) {
            $preferred = Language::tryFrom((string) $request->getPreferredLanguage(Language::codes()));
            if ($preferred instanceof Language) {
                return $preferred;
            }
        }

        return $this->languages->default();
    }

    public function default(): Language
    {
        return $this->languages->default();
    }
}
