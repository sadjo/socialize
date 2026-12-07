<?php

declare(strict_types=1);

namespace App\Core\Infrastructure\Doctrine;

use App\Core\Domain\Account\Account;
use App\Core\Domain\Slideshow\Slideshow;
use App\Core\Domain\Slideshow\SlideshowShare;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<SlideshowShare>
 */
final class SlideshowShareRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SlideshowShare::class);
    }

    /**
     * Partages reçus par un compte, du plus récent au plus ancien, avec leur diaporama et son autrice ou auteur.
     *
     * @return list<SlideshowShare>
     */
    public function receivedBy(Account $recipient, int $limit = 200): array
    {
        /* @var list<SlideshowShare> */
        return $this->createQueryBuilder('s')
            ->addSelect('d', 'o')
            ->join('s.slideshow', 'd')
            ->join('d.owner', 'o')
            ->where('s.recipient = :recipient')
            ->setParameter('recipient', $recipient->getId(), UuidType::NAME)
            ->orderBy('s.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function countReceivedBy(Account $recipient): int
    {
        return $this->count(['recipient' => $recipient]);
    }

    /**
     * Personnes avec qui le diaporama est partagé, dans l'ordre du partage.
     *
     * @return list<SlideshowShare>
     */
    public function of(Slideshow $slideshow): array
    {
        /* @var list<SlideshowShare> */
        return $this->createQueryBuilder('s')
            ->addSelect('r')
            ->join('s.recipient', 'r')
            ->where('s.slideshow = :slideshow')
            ->setParameter('slideshow', $slideshow->getId(), UuidType::NAME)
            ->orderBy('s.createdAt', 'ASC')
            ->setMaxResults(SlideshowShare::MAX_PER_SLIDESHOW)
            ->getQuery()
            ->getResult();
    }

    /**
     * Partages de plusieurs diaporamas, rangés par diaporama (identifiant public), chacun dans l'ordre du partage.
     *
     * @param list<Slideshow> $slideshows
     *
     * @return array<string, list<SlideshowShare>>
     */
    public function ofEach(array $slideshows): array
    {
        if ([] === $slideshows) {
            return [];
        }
        /** @var list<SlideshowShare> $shares */
        $shares = $this->createQueryBuilder('s')
            ->addSelect('r')
            ->join('s.recipient', 'r')
            ->where('s.slideshow IN (:slideshows)')
            ->setParameter('slideshows', UuidList::of(array_map(static fn (Slideshow $slideshow): Uuid => $slideshow->getId(), $slideshows), $this->getEntityManager()->getConnection()->getDatabasePlatform()), ArrayParameterType::STRING)
            ->orderBy('s.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
        $grouped = array_fill_keys(array_map(static fn (Slideshow $slideshow): string => $slideshow->getPublicId(), $slideshows), []);
        foreach ($shares as $share) {
            $grouped[$share->getSlideshow()->getPublicId()][] = $share;
        }

        return $grouped;
    }

    public function countOf(Slideshow $slideshow): int
    {
        return $this->count(['slideshow' => $slideshow]);
    }

    public function findFor(Slideshow $slideshow, Account $recipient): ?SlideshowShare
    {
        return $this->findOneBy(['slideshow' => $slideshow, 'recipient' => $recipient]);
    }

    public function findByKey(Slideshow $slideshow, string $key): ?SlideshowShare
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $key)) {
            return null;
        }
        $share = $this->findOneBy(['key' => $key]);

        return $share instanceof SlideshowShare && $share->getSlideshow()->getId()->equals($slideshow->getId()) && $share->opensWith($key) ? $share : null;
    }
}
