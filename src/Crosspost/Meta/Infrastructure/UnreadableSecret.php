<?php

declare(strict_types=1);

namespace App\Crosspost\Meta\Infrastructure;

/**
 * Valeur chiffrée qui ne se déchiffre plus : APP_SECRET a changé depuis son enregistrement (ou base copiée
 * depuis une autre instance).
 */
final class UnreadableSecret extends \RuntimeException
{
}
