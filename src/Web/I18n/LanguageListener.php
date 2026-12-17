<?php

declare(strict_types=1);

namespace App\Web\I18n;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Applique la langue de l'interface à chaque requête, après le pare-feu (le compte connecté est connu) : requête,
 * traducteur, Twig et formats de date (LocaleSwitcher).
 */
final readonly class LanguageListener
{
    public function __construct(
        private LanguageResolver $resolver,
        private LocaleSwitcher $switcher,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 7)]
    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $locale = $this->resolver->resolve($request)->value;
        $request->setLocale($locale);
        $this->switcher->setLocale($locale);
    }
}
