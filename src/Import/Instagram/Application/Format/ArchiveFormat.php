<?php

declare(strict_types=1);

namespace App\Import\Instagram\Application\Format;

use App\Import\Instagram\Domain\ArchiveSource;
use App\Import\Instagram\Infrastructure\ArchiveReader;

/**
 * Format d'export d'un réseau : reconnaît ses archives et en lit les publications et les stories.
 */
interface ArchiveFormat
{
    public function source(): ArchiveSource;

    public function supports(ArchiveReader $archive): bool;

    /**
     * @return iterable<ArchiveEntry>
     */
    public function entries(ArchiveReader $archive): iterable;
}
