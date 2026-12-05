<?php

declare(strict_types=1);

namespace App\Web\Command;

use App\Core\Domain\Media\MediaAttachment;
use App\Core\Domain\Media\MediaStatus;
use App\Core\Domain\Media\MediaType;
use App\Media\Application\MediaIngestor;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Relève si les vidéos déjà publiées ont leur propre son : le diaporama efface sa musique pendant une vidéo qui en a,
 * et la garde pendant une vidéo muette. À lancer une fois après la mise à jour ; relancée, elle ne refait que ce qui
 * manque encore.
 */
#[AsCommand(name: 'app:media:detect-audio', description: 'Relève si les vidéos déjà publiées ont leur propre son')]
final readonly class DetectVideoAudioCommand
{
    /** Médias traités entre deux écritures en base (la mémoire est libérée à chaque fois). */
    private const int BATCH = 20;

    public function __construct(
        private EntityManagerInterface $em,
        private MediaIngestor $ingestor,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $query = $this->em->createQueryBuilder()
            ->select('m')->from(MediaAttachment::class, 'm')
            ->where('m.status = :ready')->andWhere('m.type = :video')
            ->andWhere('m.remoteUrl IS NULL')->andWhere('m.hasAudio IS NULL')
            ->setParameter('ready', MediaStatus::Ready)
            ->setParameter('video', MediaType::Video)
            ->orderBy('m.createdAt', \SortDirection::Ascending)
            ->getQuery();

        $seen = $failed = 0;
        foreach ($query->toIterable() as $media) {
            try {
                if ($this->ingestor->detectAudio($media)) {
                    ++$seen;
                }
            } catch (FilesystemException $e) {
                ++$failed;
                $io->warning(\sprintf('Vidéo %s : %s', $media->getId()->toBase58(), $e->getMessage()));
            }
            if (0 === ($seen + $failed) % self::BATCH) {
                $this->em->flush();
                $this->em->clear();
            }
        }
        $this->em->flush();
        $this->em->clear();

        $io->success(\sprintf('%d vidéo%s vérifiée%s.', $seen, $seen > 1 ? 's' : '', $seen > 1 ? 's' : ''));
        if ($failed > 0) {
            $io->warning(\sprintf('%d vidéo%s sans original lisible (voir ci-dessus).', $failed, $failed > 1 ? 's' : ''));
        }

        return 0 === $failed ? Command::SUCCESS : Command::FAILURE;
    }
}
