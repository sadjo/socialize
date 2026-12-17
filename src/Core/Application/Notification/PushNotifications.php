<?php

declare(strict_types=1);

namespace App\Core\Application\Notification;

use App\Core\Application\Account\Languages;
use App\Core\Application\Account\PilotedAccounts;
use App\Core\Application\Post\PostAccess;
use App\Core\Application\Story\StoryAccess;
use App\Core\Domain\Account\Account;
use App\Core\Domain\Event\PostPublished;
use App\Core\Domain\Event\StoryPublished;
use App\Core\Domain\Notification\NotificationPreferences;
use App\Core\Domain\Notification\PushKind;
use App\Core\Domain\Notification\PushSubscription;
use App\Core\Domain\Post\Post;
use App\Core\Domain\Slideshow\Slideshow;
use App\Core\Domain\Social\Comment;
use App\Core\Infrastructure\Doctrine\FollowRepository;
use App\Core\Infrastructure\Doctrine\NotificationPreferencesRepository;
use App\Core\Infrastructure\Doctrine\PushSubscriptionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Notifications sur les appareils (Web Push, application ajoutée à l'écran d'accueil) : nouvelles publications et
 * stories des comptes suivis (pour les abonnés qui ont le droit de les voir), J'aime et commentaires reçus, mentions,
 * diaporamas partagés, demandes d'abonnement à valider. Pour les comptes de l'instance et les comptes Mastodon qui s'y
 * connectent (pilotés), tant qu'ils ne se sont pas déconnectés. Chacun choisit ce qu'il reçoit ; l'envoi se fait en
 * tâche de fond.
 */
final readonly class PushNotifications
{
    private const int EXCERPT = 120;

    public function __construct(
        private PushSubscriptionRepository $subscriptions,
        private NotificationPreferencesRepository $preferences,
        private FollowRepository $follows,
        private PostAccess $posts,
        private StoryAccess $stories,
        private MessageBusInterface $bus,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private PilotedAccounts $piloted,
        private TranslatorInterface $translator,
        private Languages $languages,
    ) {
    }

    /**
     * Texte dans la langue du destinataire.
     *
     * @param array<string, string> $parameters
     */
    private function trans(Account $recipient, string $message, array $parameters = []): string
    {
        return $this->translator->trans($message, $parameters, null, $this->languages->of($recipient)->value);
    }

    /**
     * Abonne un appareil (ou le rattache au compte qui s'y connecte).
     */
    public function subscribe(Account $account, string $endpoint, string $publicKey, string $authToken): void
    {
        $subscription = $this->subscriptions->forEndpoint($endpoint);
        if ($subscription instanceof PushSubscription) {
            $subscription->renew($account, $publicKey, $authToken);
        } else {
            $this->em->persist(new PushSubscription($account, $endpoint, $publicKey, $authToken, $this->clock->now()));
        }
        $this->em->flush();
    }

    public function unsubscribe(Account $account, string $endpoint): void
    {
        $subscription = $this->subscriptions->forEndpoint($endpoint);
        if ($subscription instanceof PushSubscription && $subscription->getAccount()->getId()->equals($account->getId())) {
            $this->em->remove($subscription);
            $this->em->flush();
        }
    }

    public function devicesCount(Account $account): int
    {
        return \count($this->subscriptions->of($account));
    }

    public function preferences(Account $account): NotificationPreferences
    {
        return $this->preferences->forAccount($account) ?? new NotificationPreferences($account);
    }

    public function choose(Account $account, bool $posts, bool $stories, bool $likes, bool $comments, bool $followRequests = true, bool $mentions = true, bool $slideshows = true): void
    {
        $preferences = $this->preferences->forAccount($account);
        if (!$preferences instanceof NotificationPreferences) {
            $preferences = new NotificationPreferences($account);
            $this->em->persist($preferences);
        }
        $preferences->choose($posts, $stories, $likes, $comments, $followRequests, $mentions, $slideshows);
        $this->em->flush();
    }

    public function liked(Account $recipient, Account $actor, Post $post): void
    {
        $this->push($recipient, PushKind::Like, ['%name% a aimé votre publication', ['%name%' => $actor->getDisplayName()]], $this->excerpt($post->getCaption()), '/p/'.$post->getPublicId(), 'like-'.$post->getPublicId());
    }

    public function commented(Account $recipient, Comment $comment): void
    {
        $post = $comment->getPost();
        $this->push($recipient, PushKind::Comment, ['%name% a commenté votre publication', ['%name%' => $comment->getAccount()->getDisplayName()]], $this->excerpt($comment->getContent()), '/p/'.$post->getPublicId().'#comment-'.$comment->getPublicId(), 'comment-'.$comment->getPublicId());
    }

    /**
     * Mention dans la légende d'une publication, ou dans un commentaire ($comment).
     */
    public function mentioned(Account $recipient, Account $actor, Post $post, ?Comment $comment = null): void
    {
        if ($comment instanceof Comment) {
            $this->push($recipient, PushKind::Mention, ['%name% vous a mentionné dans un commentaire', ['%name%' => $actor->getDisplayName()]], $this->excerpt($comment->getContent()), '/p/'.$post->getPublicId().'#comment-'.$comment->getPublicId(), 'mention-comment-'.$comment->getPublicId());

            return;
        }
        $this->push($recipient, PushKind::Mention, ['%name% vous a mentionné', ['%name%' => $actor->getDisplayName()]], $this->excerpt($post->getCaption()), '/p/'.$post->getPublicId(), 'mention-'.$post->getPublicId());
    }

    /** Diaporama partagé : son lecteur s'ouvre depuis la notification. */
    public function slideshowShared(Account $recipient, Slideshow $slideshow): void
    {
        $this->push($recipient, PushKind::SlideshowShared, ['%name% vous a partagé un diaporama', ['%name%' => $slideshow->getOwner()->getDisplayName()]], $this->excerpt($slideshow->getTitle()), '/diaporamas/'.$slideshow->getPublicId().'/lecture', 'slideshow-'.$slideshow->getPublicId());
    }

    public function followRequested(Account $recipient, Account $follower): void
    {
        $this->push($recipient, PushKind::FollowRequest, ['%name% demande à vous suivre', ['%name%' => $follower->getDisplayName()]], '@'.$follower->getAcct(), '/abonnes/demandes', 'follow-request-'.$follower->getAcct());
    }

    /**
     * Nouvelle publication : ses abonnés d'ici qui peuvent la voir (pas les publications importées d'une archive).
     */
    #[AsEventListener]
    public function onPostPublished(PostPublished $event): void
    {
        $post = $event->post;
        $author = $post->getAccount();
        if (!$author->isLocal() || $post->isImported()) {
            return;
        }
        $body = $this->excerpt($post->getCaption());
        foreach ($this->reachable($this->follows->followersOf($author)) as $follower) {
            if ($this->posts->canView($post, $follower)) {
                $this->push($follower, PushKind::Post, ['Nouvelle publication de %name%', ['%name%' => $author->getDisplayName()]], '' !== $body ? $body : $this->trans($follower, $post->hasVideo() ? 'Nouvelle vidéo' : 'Nouvelle photo'), '/p/'.$post->getPublicId(), 'post-'.$post->getPublicId());
            }
        }
    }

    #[AsEventListener]
    public function onStoryPublished(StoryPublished $event): void
    {
        $story = $event->story;
        $author = $story->getAccount();
        if (!$author->isLocal()) {
            return;
        }
        $now = $this->clock->now();
        foreach ($this->reachable($this->follows->followersOf($author)) as $follower) {
            if ($this->stories->canView($story, $follower, $now)) {
                $this->push($follower, PushKind::Story, ['%name% a publié une story', ['%name%' => $author->getDisplayName()]], $this->excerpt($story->getText() ?? ''), '/@'.$author->getUsername().'/stories', 'story-'.$author->getUsername());
            }
        }
    }

    /**
     * Abonnés qu'une notification peut atteindre : ceux d'ici, et ceux d'autres serveurs qui ont abonné un appareil ici
     * (comptes Mastodon pilotés), sans interroger la base pour chaque abonné distant.
     *
     * @param list<Account> $followers
     *
     * @return list<Account>
     */
    private function reachable(array $followers): array
    {
        $subscribed = null;

        return array_values(array_filter($followers, function (Account $follower) use (&$subscribed): bool {
            if ($follower->isLocal()) {
                return true;
            }
            $subscribed ??= array_flip($this->subscriptions->subscribedAccountIds());

            return isset($subscribed[$follower->getId()->toRfc4122()]);
        }));
    }

    /**
     * Compte qui reçoit ses notifications ici : compte local, ou compte Mastodon connecté (piloté).
     */
    private function managedHere(Account $account): bool
    {
        return $account->isLocal() || $this->piloted->isPiloted($account);
    }

    /**
     * @param array{0: string, 1: array<string, string>} $title titre en français et ses valeurs, traduit dans la langue du
     *                                                          destinataire
     */
    private function push(Account $recipient, PushKind $kind, array $title, string $body, string $url, string $tag): void
    {
        $title = $this->trans($recipient, $title[0], $title[1]);
        if ([] === $this->subscriptions->of($recipient) || !$this->managedHere($recipient) || !$this->preferences($recipient)->wants($kind)) {
            return;
        }
        $this->bus->dispatch(new SendPush($recipient->getId()->toRfc4122(), ['title' => $title, 'body' => $body, 'url' => $url, 'tag' => $tag]));
    }

    private function excerpt(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > self::EXCERPT ? mb_substr($text, 0, self::EXCERPT - 1).'…' : $text;
    }
}
