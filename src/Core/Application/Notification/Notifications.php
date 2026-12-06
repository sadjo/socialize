<?php

declare(strict_types=1);

namespace App\Core\Application\Notification;

use App\Core\Application\Account\PilotedAccounts;
use App\Core\Application\Post\Mentions;
use App\Core\Application\Post\PostAccess;
use App\Core\Domain\Account\Account;
use App\Core\Domain\Event\AccountFollowed;
use App\Core\Domain\Event\AccountRegistered;
use App\Core\Domain\Event\AccountUnfollowed;
use App\Core\Domain\Event\FollowerRemoved;
use App\Core\Domain\Event\FollowRequestAccepted;
use App\Core\Domain\Event\PostPublished;
use App\Core\Domain\Event\PostUpdated;
use App\Core\Domain\Event\SlideshowShared;
use App\Core\Domain\Event\SlideshowUnsharing;
use App\Core\Domain\Notification\Notification;
use App\Core\Domain\Notification\NotificationType;
use App\Core\Domain\Post\Post;
use App\Core\Domain\Social\Comment;
use App\Core\Infrastructure\Doctrine\NotificationRepository;
use App\Core\Infrastructure\Doctrine\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Notifications des comptes gérés ici (comptes locaux et comptes Mastodon qui s'y connectent) : « J'aime » et
 * commentaires reçus sur leurs publications, venus d'ici ou du fédivers (jamais pour ses propres actions) ; mentions
 * dans une légende ou un commentaire ; demandes d'abonnement à valider ; diaporamas partagés ; nouveaux comptes, pour les administrateurs. Lues ou non lues,
 * supprimées une à une ou toutes ensemble.
 */
final readonly class Notifications
{
    public function __construct(
        private NotificationRepository $notifications,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private PushNotifications $push,
        private UserRepository $users,
        private Mentions $mentions,
        private PostAccess $access,
        private PilotedAccounts $piloted,
    ) {
    }

    public function liked(Account $actor, Post $post): void
    {
        $recipient = $this->recipientFor($actor, $post);
        if ($recipient instanceof Account && !$this->notifications->forLike($recipient, $actor, $post) instanceof Notification) {
            $this->em->persist(new Notification($recipient, $actor, NotificationType::Like, $post, null, $this->clock->now()));
            $this->em->flush();
            $this->push->liked($recipient, $actor, $post);
        }
    }

    /**
     * « J'aime » retiré : sa notification aussi.
     */
    public function unliked(Account $actor, Post $post): void
    {
        $recipient = $this->recipientFor($actor, $post);
        $notification = $recipient instanceof Account ? $this->notifications->forLike($recipient, $actor, $post) : null;
        if ($notification instanceof Notification) {
            $this->em->remove($notification);
            $this->em->flush();
        }
    }

    /**
     * Commentaire reçu : l'auteur de la publication est prévenu, et les comptes d'ici qui y sont mentionnés aussi.
     *
     * @param list<Account>|null $mentioned comptes mentionnés (balises Mention d'une réponse du fédivers) ; null : lus
     *                                      dans le texte, pour un commentaire écrit ici
     */
    public function commented(Comment $comment, ?array $mentioned = null): void
    {
        $recipient = $this->recipientFor($comment->getAccount(), $comment->getPost());
        if ($recipient instanceof Account) {
            $this->em->persist(new Notification($recipient, $comment->getAccount(), NotificationType::Comment, $comment->getPost(), $comment, $this->clock->now()));
            $this->em->flush();
            $this->push->commented($recipient, $comment);
        }
        $this->mentionedInComment($comment, $mentioned ?? $this->mentions->accounts($comment->getContent()), $recipient);
    }

    /**
     * Publication (d'ici ou du fédivers) qui mentionne des comptes de cette instance : chacun est prévenu une fois,
     * s'il peut la voir et n'en est pas l'auteur.
     *
     * @param list<Account> $mentioned
     */
    public function mentioned(Post $post, array $mentioned): void
    {
        $author = $post->getAccount();
        $now = $this->clock->now();
        $added = [];
        foreach ($mentioned as $account) {
            if (!$this->managedHere($account) || $account->getId()->equals($author->getId()) || !$this->access->canView($post, $account)
                || $this->notifications->findOneBy(['recipient' => $account, 'post' => $post, 'comment' => null, 'type' => NotificationType::Mention]) instanceof Notification) {
                continue;
            }
            $this->em->persist(new Notification($account, $author, NotificationType::Mention, $post, null, $now));
            $added[] = $account;
        }
        if ([] !== $added) {
            $this->em->flush();
        }
        foreach ($added as $account) {
            $this->push->mentioned($account, $author, $post);
        }
    }

    #[AsEventListener]
    public function onPostPublished(PostPublished $event): void
    {
        $this->mentionedInCaption($event->post);
    }

    #[AsEventListener]
    public function onPostUpdated(PostUpdated $event): void
    {
        if ($event->contentChanged) {
            $this->mentionedInCaption($event->post);
        }
    }

    /**
     * Demande d'abonnement à valider, venue d'ici (abonnement en attente) ou du fédivers (InboxProcessor).
     */
    #[AsEventListener]
    public function onAccountFollowed(AccountFollowed $event): void
    {
        $follow = $event->follow;
        $account = $follow->getFollowing();
        if ($follow->isAccepted() || !$account->manuallyApprovesFollowers() || !$this->managedHere($account)) {
            return;
        }
        $this->em->persist(new Notification($account, $follow->getFollower(), NotificationType::FollowRequest, null, null, $this->clock->now()));
        $this->em->flush();
        $this->push->followRequested($account, $follow->getFollower());
    }

    /** Demande acceptée : sa notification n'a plus lieu d'être. */
    #[AsEventListener]
    public function onFollowRequestAccepted(FollowRequestAccepted $event): void
    {
        $this->followRequestHandled($event->follow->getFollowing(), $event->follow->getFollower());
    }

    /** Demande refusée (ou abonné retiré). */
    #[AsEventListener]
    public function onFollowerRemoved(FollowerRemoved $event): void
    {
        $this->followRequestHandled($event->account, $event->follower);
    }

    /** Demande annulée par son auteur. */
    #[AsEventListener]
    public function onAccountUnfollowed(AccountUnfollowed $event): void
    {
        $this->followRequestHandled($event->following, $event->follower);
    }

    /**
     * Demande d'abonnement traitée, annulée ou retirée : sa notification est supprimée.
     */
    public function followRequestHandled(Account $account, Account $follower): void
    {
        $found = $this->notifications->findBy(['recipient' => $account, 'actor' => $follower, 'type' => NotificationType::FollowRequest]);
        foreach ($found as $notification) {
            $this->em->remove($notification);
        }
        if ([] !== $found) {
            $this->em->flush();
        }
    }

    /**
     * Diaporama partagé avec un compte géré ici : il en est prévenu, dans l'application et sur ses appareils (un compte
     * du fédivers reçoit un message privé).
     */
    #[AsEventListener]
    public function onSlideshowShared(SlideshowShared $event): void
    {
        $share = $event->share;
        if (!$this->managedHere($share->getRecipient())) {
            return;
        }
        $this->em->persist(new Notification($share->getRecipient(), $share->getSlideshow()->getOwner(), NotificationType::SlideshowShared, null, null, $this->clock->now(), $share->getSlideshow()));
        $this->em->flush();
        $this->push->slideshowShared($share->getRecipient(), $share->getSlideshow());
    }

    /** Partage retiré : sa notification aussi. */
    #[AsEventListener]
    public function onSlideshowUnsharing(SlideshowUnsharing $event): void
    {
        foreach ($this->notifications->findBy(['recipient' => $event->share->getRecipient(), 'slideshow' => $event->share->getSlideshow(), 'type' => NotificationType::SlideshowShared]) as $notification) {
            $this->em->remove($notification);
        }
    }

    /**
     * Nouveau compte : chaque administrateur est prévenu (sauf la personne elle-même, si elle est le premier compte).
     */
    #[AsEventListener]
    public function accountRegistered(AccountRegistered $event): void
    {
        $now = $this->clock->now();
        foreach ($this->users->admins() as $admin) {
            if (!$admin->getAccount()->getId()->equals($event->account->getId())) {
                $this->em->persist(new Notification($admin->getAccount(), $event->account, NotificationType::Signup, null, null, $now));
            }
        }
        $this->em->flush();
    }

    /**
     * @return list<Notification>
     */
    public function of(Account $account): array
    {
        return $this->notifications->of($account);
    }

    public function unreadCount(Account $account): int
    {
        return $this->notifications->unreadCount($account);
    }

    public function find(Account $account, string $id): ?Notification
    {
        $notification = \Symfony\Component\Uid\Uuid::isValid($id) ? $this->notifications->find(\Symfony\Component\Uid\Uuid::fromString($id)) : null;

        return $notification instanceof Notification && $notification->isFor($account) ? $notification : null;
    }

    public function markRead(Notification $notification): void
    {
        $notification->markRead($this->clock->now());
        $this->em->flush();
    }

    public function markUnread(Notification $notification): void
    {
        $notification->markUnread();
        $this->em->flush();
    }

    public function markAllRead(Account $account): void
    {
        $now = $this->clock->now();
        foreach ($this->notifications->unreadOf($account) as $notification) {
            $notification->markRead($now);
        }
        $this->em->flush();
    }

    public function delete(Notification $notification): void
    {
        $this->em->remove($notification);
        $this->em->flush();
    }

    public function deleteAll(Account $account): void
    {
        foreach ($this->notifications->allOf($account) as $notification) {
            $this->em->remove($notification);
        }
        $this->em->flush();
    }

    /**
     * Comptes d'ici mentionnés dans un commentaire : chacun est prévenu une fois, s'il peut voir la publication et n'est
     * ni l'auteur du commentaire ni l'auteur de la publication déjà prévenu du commentaire ($commented).
     *
     * @param list<Account> $mentioned
     */
    private function mentionedInComment(Comment $comment, array $mentioned, ?Account $commented): void
    {
        $author = $comment->getAccount();
        $post = $comment->getPost();
        $now = $this->clock->now();
        $added = [];
        foreach ($mentioned as $account) {
            if (!$this->managedHere($account) || $account->getId()->equals($author->getId()) || $account->getId()->equals($commented?->getId())
                || !$this->access->canView($post, $account)
                || $this->notifications->findOneBy(['recipient' => $account, 'comment' => $comment, 'type' => NotificationType::Mention]) instanceof Notification) {
                continue;
            }
            $this->em->persist(new Notification($account, $author, NotificationType::Mention, $post, $comment, $now));
            $added[] = $account;
        }
        if ([] !== $added) {
            $this->em->flush();
        }
        foreach ($added as $account) {
            $this->push->mentioned($account, $author, $post, $comment);
        }
    }

    /**
     * Publication d'ici : comptes mentionnés dans sa légende (pas pour un texte importé d'Instagram).
     */
    private function mentionedInCaption(Post $post): void
    {
        if ($post->getAccount()->isLocal() && !$post->isImported() && !$post->isArchived()) {
            $this->mentioned($post, $this->mentions->accounts($post->getCaption()));
        }
    }

    /**
     * Auteur local de la publication, s'il n'est pas lui-même l'auteur de l'action.
     */
    private function recipientFor(Account $actor, Post $post): ?Account
    {
        $author = $post->getAccount();

        return !$author->getId()->equals($actor->getId()) && $this->managedHere($author) ? $author : null;
    }

    /**
     * Compte qui lit ses notifications ici : compte local, ou compte Mastodon qui s'y connecte (piloté).
     */
    private function managedHere(Account $account): bool
    {
        return $account->isLocal() || $this->piloted->isPiloted($account);
    }
}
