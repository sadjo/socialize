<?php

declare(strict_types=1);

namespace App\Core\Infrastructure\Doctrine;

use App\Core\Domain\Account\Account;
use App\Core\Domain\PublicId;
use App\Core\Domain\Slideshow\Slideshow;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Slideshow>
 */
final class SlideshowRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Slideshow::class);
    }

    /**
     * Diaporamas d'un compte, du dernier modifié au plus ancien.
     *
     * @return list<Slideshow>
     */
    public function ownedBy(Account $owner): array
    {
        /* @var list<Slideshow> */
        return $this->findBy(['owner' => $owner], ['updatedAt' => 'DESC'], Slideshow::MAX_PER_ACCOUNT);
    }

    /**
     * Diaporama du compte portant ce titre (tel qu'enregistré), s'il y en a un.
     */
    public function findOwnedTitled(Account $owner, string $title): ?Slideshow
    {
        return $this->findOneBy(['owner' => $owner, 'title' => $title]);
    }

    public function countOwnedBy(Account $owner): int
    {
        return $this->count(['owner' => $owner]);
    }

    public function findByPublicId(string $publicId): ?Slideshow
    {
        $id = PublicId::decode($publicId);

        return $id instanceof Uuid ? $this->find($id) : null;
    }

    public function findOwned(Account $owner, string $publicId): ?Slideshow
    {
        $slideshow = $this->findByPublicId($publicId);

        return $slideshow instanceof Slideshow && $slideshow->isOwnedBy($owner) ? $slideshow : null;
    }
}
