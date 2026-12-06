<?php

declare(strict_types=1);

namespace App\Web\Twig;

use App\Core\Application\Slideshow\Slideshows;
use App\Core\Domain\Account\Account;
use App\Web\Security\CurrentAccount;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Attribute\AsTwigFunction;

/**
 * Le menu Diaporamas n'apparaît qu'au compte qui a enregistré un diaporama, ou à qui on en a partagé un. Gardé le
 * temps d'une requête (le menu paraît deux fois), remis à zéro entre deux (worker FrankenPHP).
 */
final class SlideshowExtension implements ResetInterface
{
    private ?bool $any = null;

    public function __construct(
        private readonly Slideshows $slideshows,
        private readonly CurrentAccount $currentAccount,
    ) {
    }

    #[AsTwigFunction('has_slideshows')]
    public function hasSlideshows(): bool
    {
        $account = $this->currentAccount->get();
        if (!$account instanceof Account) {
            return false;
        }

        return $this->any ??= $this->slideshows->hasAny($account);
    }

    public function reset(): void
    {
        $this->any = null;
    }
}
