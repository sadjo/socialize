<?php

declare(strict_types=1);

namespace App\Media\Application;

/**
 * Message Messenger : regrouper en un carrousel des publications du même jour, avec leurs légendes mises bout à bout
 * (regroupement de tous les jours proposés d'un coup).
 */
final readonly class MergePosts
{
    /**
     * @param list<string> $postIds identifiants (RFC 4122) des publications
     */
    public function __construct(
        public string $accountId,
        public array $postIds,
    ) {
    }
}
