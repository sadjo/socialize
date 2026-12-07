<?php

declare(strict_types=1);

namespace App\Core\Infrastructure\Doctrine;

use App\Core\Domain\Media\MediaAttachment;
use App\Core\Domain\PublicId;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MediaAttachment>
 */
final class MediaAttachmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MediaAttachment::class);
    }

    /**
     * Médias désignés par leurs identifiants publics (couvertures des diaporamas), rangés par identifiant public.
     *
     * @param list<string> $publicIds
     *
     * @return array<string, MediaAttachment>
     */
    public function byPublicIds(array $publicIds): array
    {
        $ids = array_values(array_filter(array_map(PublicId::decode(...), array_values(array_unique($publicIds)))));
        if ([] === $ids) {
            return [];
        }
        /** @var list<MediaAttachment> $found */
        $found = $this->createQueryBuilder('m')
            ->addSelect('p')
            ->join('m.post', 'p')
            ->where('m.id IN (:ids)')
            ->setParameter('ids', UuidList::of($ids, $this->getEntityManager()->getConnection()->getDatabasePlatform()), ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();
        $media = [];
        foreach ($found as $item) {
            $media[$item->getPublicId()] = $item;
        }

        return $media;
    }

    /**
     * Progression de la conversion d'une vidéo, enregistrée directement (sans toucher au reste de l'unité de travail) ;
     * null l'efface (conversion terminée).
     */
    public function saveProgress(MediaAttachment $media, ?int $percent): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->update(MediaAttachment::class, 'm')
            ->set('m.progress', ':progress')
            ->where('m.id = :id')
            ->setParameter('progress', null === $percent ? null : max(0, min(99, $percent)))
            ->setParameter('id', $media->getId(), \Symfony\Bridge\Doctrine\Types\UuidType::NAME)
            ->getQuery()
            ->execute();
    }
}
