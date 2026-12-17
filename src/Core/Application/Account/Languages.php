<?php

declare(strict_types=1);

namespace App\Core\Application\Account;

use App\Core\Domain\Account\Account;
use App\Core\Domain\Account\Language;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Langue de l'instance (APP_DEFAULT_LOCALE) et langue d'un destinataire (e-mail, notification) : la sienne, sinon
 * celle de l'instance.
 */
final readonly class Languages
{
    public function __construct(
        #[Autowire(param: 'kernel.default_locale')]
        private string $defaultLocale,
    ) {
    }

    public function default(): Language
    {
        return Language::tryFrom($this->defaultLocale) ?? Language::French;
    }

    public function of(?Account $account): Language
    {
        return $account?->getLanguage() ?? $this->default();
    }
}
