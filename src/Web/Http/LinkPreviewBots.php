<?php

declare(strict_types=1);

namespace App\Web\Http;

use Symfony\Component\HttpFoundation\Request;

/**
 * Robots des messageries et réseaux qui chargent une page pour en fabriquer l'aperçu (WhatsApp, Telegram, iMessage,
 * Messenger, Slack, Discord…) : leur passage n'est pas une visite.
 */
final class LinkPreviewBots
{
    private const string PATTERN = '/WhatsApp|facebookexternalhit|Facebot|meta-externalagent|Twitterbot|TelegramBot|Slackbot|Discordbot|SkypeUriPreview|LinkedInBot|Mastodon|Pleroma|Snapchat|Iframely|Embedly|redditbot|Google-PageRenderer|bot\b|crawler|spider|preview/i';

    public static function matches(Request $request): bool
    {
        $agent = $request->headers->get('User-Agent');

        return null === $agent || '' === trim($agent) || 1 === preg_match(self::PATTERN, $agent);
    }
}
