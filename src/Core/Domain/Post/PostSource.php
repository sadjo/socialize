<?php

declare(strict_types=1);

namespace App\Core\Domain\Post;

enum PostSource: string
{
    case Local = 'local';
    case Federated = 'federated';
    case InstagramImport = 'instagram_import';
    case FacebookImport = 'facebook_import';

    /**
     * Publication venue d'une archive (Instagram, Facebook).
     */
    public function isImport(): bool
    {
        return self::InstagramImport === $this || self::FacebookImport === $this;
    }

    /**
     * @return list<self>
     */
    public static function imports(): array
    {
        return [self::InstagramImport, self::FacebookImport];
    }
}
