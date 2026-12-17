<?php

declare(strict_types=1);

namespace App\Core\Domain\Account;

/**
 * Langue de l'interface : choisie par la personne (compte), sinon celle de son navigateur, sinon celle de l'instance
 * (APP_DEFAULT_LOCALE). Les e-mails et les notifications partent dans la langue du destinataire.
 */
enum Language: string
{
    case French = 'fr';
    case English = 'en';

    /**
     * Nom de la langue dans cette langue (sélecteur).
     */
    public function nativeName(): string
    {
        return match ($this) {
            self::French => 'Français',
            self::English => 'English',
        };
    }

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_map(static fn (self $l): string => $l->value, self::cases());
    }
}
