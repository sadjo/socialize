<?php

declare(strict_types=1);

namespace App\Core\Domain\Notification;

/**
 * Nature d'une notification. D'autres viendront (abonnements, mentions…).
 */
enum NotificationType: string
{
    case Like = 'like';
    case Comment = 'comment';
    /** Mention dans la légende d'une publication, ou dans un commentaire (la notification porte alors le commentaire). */
    case Mention = 'mention';
    /** Nouveau compte (inscription, ou première connexion avec Mastodon), pour les administrateurs. */
    case Signup = 'signup';
    /** Demande d'abonnement à valider (compte qui valide ses abonnés). */
    case FollowRequest = 'follow_request';
    /** Diaporama partagé par un autre compte (la notification porte le diaporama). */
    case SlideshowShared = 'slideshow_shared';
}
