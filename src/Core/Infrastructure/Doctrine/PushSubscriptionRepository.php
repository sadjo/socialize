<?php

declare(strict_types=1);

namespace App\Core\Infrastructure\Doctrine;

use App\Core\Domain\Account\Account;
use App\Core\Domain\Notification\PushSubscription;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PushSubscription>
 */
final class PushSubscriptionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PushSubscription::class);
    }

    public function forEndpoint(string $endpoint): ?PushSubscription
    {
        return $this->findOneBy(['endpointHash' => PushSubscription::hash($endpoint)]);
    }

    /**
     * Oublie tous les appareils (clés VAPID de l'instance remplacées : leurs abonnements ne servent plus).
     *
     * @return int nombre d'appareils oubliés
     */
    public function removeAll(): int
    {
        return $this->createQueryBuilder('s')->delete()->getQuery()->execute();
    }

    /**
     * @return list<PushSubscription>
     */
    public function of(Account $account): array
    {
        // findBy convertit l'identifiant avec le bon type (UUID binaire ou natif selon la base).
        return $this->findBy(['account' => $account]);
    }

    /**
     * Comptes qui ont au moins un appareil abonné (identifiants RFC 4122).
     *
     * @return list<string>
     */
    public function subscribedAccountIds(): array
    {
        /** @var list<string> $raw identifiants tels que stockés (UUID binaire ou natif selon la base) */
        $raw = $this->createQueryBuilder('s')->select('IDENTITY(s.account)')->distinct()->getQuery()->getSingleColumnResult();

        return array_map(static fn (string $id): string => \Symfony\Component\Uid\Uuid::fromString($id)->toRfc4122(), $raw);
    }
}
