<?php

declare(strict_types=1);

namespace App\Web\Twig;

use App\Core\Application\Post\SameDayGroup;
use App\Core\Application\Post\SameDayPosts;
use App\Core\Domain\Post\Post;
use App\Web\Security\CurrentAccount;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Attribute\AsTwigFunction;

/**
 * Entrée « Regrouper avec les publications du même jour » du menu d'une publication : les jours regroupables du
 * compte connecté sont calculés une fois par requête (une seule requête, quel que soit le nombre de cartes du flux).
 */
final class MergeExtension implements ResetInterface
{
    /** @var list<SameDayGroup>|null */
    private ?array $groups = null;

    public function __construct(
        private readonly SameDayPosts $sameDay,
        private readonly CurrentAccount $currentAccount,
    ) {
    }

    #[AsTwigFunction('can_merge_same_day')]
    public function canMergeSameDay(Post $post): bool
    {
        $account = $this->currentAccount->get();
        if (!$account instanceof \App\Core\Domain\Account\Account || !$post->isOwnedBy($account) || !SameDayPosts::isMergeable($post)) {
            return false;
        }
        $this->groups ??= $this->sameDay->groupsOf($account);

        return SameDayPosts::findIn($this->groups, $post) instanceof SameDayGroup;
    }

    public function reset(): void
    {
        $this->groups = null;
    }
}
