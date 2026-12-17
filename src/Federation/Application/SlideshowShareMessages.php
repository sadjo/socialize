<?php

declare(strict_types=1);

namespace App\Federation\Application;

use App\Core\Domain\Event\SlideshowShared;
use App\Core\Domain\Event\SlideshowUnsharing;
use App\Core\Domain\Slideshow\SlideshowShare;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Diaporama partagé avec un compte du fédivers : il reçoit un message privé (Note adressée à lui seul) avec le lien du
 * diaporama, qui porte la clé du partage et s'ouvre sans se connecter. Partage retiré : le message est supprimé.
 */
final readonly class SlideshowShareMessages
{
    public function __construct(
        private Outbox $outbox,
        private ApUrls $urls,
        private UrlGeneratorInterface $router,
    ) {
    }

    #[AsEventListener]
    public function onSlideshowShared(SlideshowShared $event): void
    {
        $share = $event->share;
        $recipient = $share->getRecipient();
        if ($recipient->isLocal() || null === $recipient->getApUri()) {
            return;
        }
        $owner = $share->getSlideshow()->getOwner();
        $note = $this->note($share);
        $this->outbox->deliver($owner, [$recipient->getInboxUrl() ?? $recipient->getDeliveryInbox()], [
            'id' => $this->noteId($share).'/activity',
            'type' => 'Create',
            'actor' => $this->urls->actor($owner),
            'published' => $note['published'],
            'to' => $note['to'],
            'cc' => [],
            'object' => $note,
        ]);
    }

    #[AsEventListener]
    public function onSlideshowUnsharing(SlideshowUnsharing $event): void
    {
        $share = $event->share;
        $recipient = $share->getRecipient();
        if ($recipient->isLocal() || null === $recipient->getApUri()) {
            return;
        }
        $owner = $share->getSlideshow()->getOwner();
        $this->outbox->deliver($owner, [$recipient->getInboxUrl() ?? $recipient->getDeliveryInbox()], [
            'id' => $this->noteId($share).'#delete',
            'type' => 'Delete',
            'actor' => $this->urls->actor($owner),
            'to' => [$recipient->getApUri()],
            'object' => ['id' => $this->noteId($share), 'type' => 'Tombstone'],
        ]);
    }

    /**
     * Message privé : mention de la personne, titre du diaporama et lien (avec la clé du partage).
     *
     * @return array<string, mixed>
     */
    public function note(SlideshowShare $share): array
    {
        $slideshow = $share->getSlideshow();
        $owner = $slideshow->getOwner();
        $recipient = $share->getRecipient();
        $link = $this->link($share);
        $handle = '@'.$recipient->getUsername().'@'.$recipient->getDomain();
        $content = \sprintf(
            '<p><span class="h-card"><a href="%s" class="u-url mention">@<span>%s</span></a></span> %s vous a partagé le diaporama « %s » : <a href="%s" rel="nofollow noopener" target="_blank">%s</a></p>',
            $this->e($recipient->getProfileUrl() ?? (string) $recipient->getApUri()),
            $this->e($recipient->getUsername()),
            $this->e($owner->getDisplayName()),
            $this->e($slideshow->getTitle()),
            $this->e($link),
            $this->e($link),
        );

        return [
            'id' => $this->noteId($share),
            'type' => 'Note',
            'attributedTo' => $this->urls->actor($owner),
            'published' => $share->getCreatedAt()->format(\DATE_ATOM),
            'to' => [(string) $recipient->getApUri()],
            'cc' => [],
            'content' => $content,
            'contentMap' => ['fr' => $content],
            'tag' => [['type' => 'Mention', 'href' => (string) $recipient->getApUri(), 'name' => $handle]],
        ];
    }

    /** Lien du diaporama, avec la clé du partage. */
    public function link(SlideshowShare $share): string
    {
        return $this->urls->base().$this->router->generate('app_slideshow_play', ['id' => $share->getSlideshow()->getPublicId(), 'cle' => $share->getKey()]);
    }

    /**
     * Identifiant ActivityPub de la note : il reste celui d'avant le passage des chemins en anglais (v0.9.105), les notes
     * déjà envoyées et leur suppression y font référence.
     */
    private function noteId(SlideshowShare $share): string
    {
        return $this->urls->base().'/diaporamas/'.$share->getSlideshow()->getPublicId().'/partages/'.$share->getPublicId();
    }

    private function e(string $text): string
    {
        return htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE | \ENT_HTML5);
    }
}
