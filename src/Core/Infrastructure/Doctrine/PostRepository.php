<?php

declare(strict_types=1);

namespace App\Core\Infrastructure\Doctrine;

use App\Core\Application\Feed\Cursor;
use App\Core\Application\Feed\TimelinePage;
use App\Core\Domain\Account\Account;
use App\Core\Domain\Media\MediaAttachment;
use App\Core\Domain\Post\Post;
use App\Core\Domain\Post\PostSource;
use App\Core\Domain\Post\Visibility;
use App\Core\Domain\PublicId;
use App\Core\Domain\Social\AudienceGroup;
use App\Core\Domain\Social\Follow;
use App\Core\Domain\Social\FollowState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Post>
 */
final class PostRepository extends ServiceEntityRepository
{
    /** Le visiteur (:viewer) est membre d'un des groupes de la publication p. */
    private const string MEMBER_OF_GROUPS = 'EXISTS (SELECT g.id FROM '.AudienceGroup::class.' g JOIN g.members gm WHERE g MEMBER OF p.audienceGroups AND gm.id = :viewer)';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Post::class);
    }

    /**
     * Publications rédigées par le compte, de la plus ancienne à la plus récente (depuis une date, si donnée), pour
     * les renvoyer dans l'ordre au fédivers (commande app:federation:reorder).
     *
     * @return list<Post>
     */
    public function chronologicalOf(Account $account, ?\DateTimeImmutable $since = null): array
    {
        $qb = $this->createQueryBuilder('p')
            ->where('p.account = :account')
            ->setParameter('account', $account->getId(), UuidType::NAME)
            ->orderBy('p.publishedAt', \SortDirection::Ascending)
            ->addOrderBy('p.id', \SortDirection::Ascending);
        if ($since instanceof \DateTimeImmutable) {
            $qb->andWhere('p.publishedAt >= :since')->setParameter('since', $since);
        }
        /** @var list<Post> $posts */
        $posts = $qb->getQuery()->getResult();

        return $posts;
    }

    /**
     * Empreinte légère des publications du compte (archivées comprises) : légende, date d'origine (sinon de
     * publication) et nombre de médias, pour reconnaître une publication déjà présente lors d'un import.
     *
     * @return list<array{id: Uuid, caption: string, at: \DateTimeImmutable, media: int}>
     */
    public function footprintsOf(Account $account): array
    {
        /** @var list<array{id: Uuid, caption: string, original: ?\DateTimeImmutable, published: \DateTimeImmutable, media: int|string}> $rows */
        $rows = $this->createQueryBuilder('p')
            ->select('p.id AS id', 'p.caption AS caption', 'p.originalCreatedAt AS original', 'p.publishedAt AS published')
            ->addSelect(\sprintf('(SELECT COUNT(m.id) FROM %s m WHERE m.post = p) AS media', MediaAttachment::class))
            ->where('p.account = :account')
            ->setParameter('account', $account->getId(), UuidType::NAME)
            ->getQuery()
            ->getResult();

        return array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'caption' => $row['caption'],
            'at' => $row['original'] ?? $row['published'],
            'media' => (int) $row['media'],
        ], $rows);
    }

    /**
     * Publications du compte qu'on peut regrouper sans rien perdre (avec médias, parues, rédigées ici, sans
     * commentaire ni J'aime, jamais envoyées sur Instagram) : date d'origine, visibilité, groupes, état, médias.
     *
     * @return list<array{id: Uuid, at: \DateTimeImmutable, visibility: Visibility, archived: bool, groups: list<string>, media: int}>
     */
    public function mergeFootprintsOf(Account $account): array
    {
        /** @var list<array{id: Uuid, original: ?\DateTimeImmutable, published: \DateTimeImmutable, visibility: Visibility, archivedAt: ?\DateTimeImmutable, media: int|string}> $rows */
        $rows = $this->createQueryBuilder('p')
            ->select('p.id AS id', 'p.originalCreatedAt AS original', 'p.publishedAt AS published', 'p.visibility AS visibility', 'p.archivedAt AS archivedAt')
            ->addSelect(\sprintf('(SELECT COUNT(m.id) FROM %s m WHERE m.post = p) AS media', MediaAttachment::class))
            ->where('p.account = :account')
            ->andWhere('p.source != :federated')
            ->andWhere('p.pending = false')
            ->andWhere('p.likesCount = 0')
            ->andWhere('p.commentsCount = 0')
            ->andWhere('p.crosspostTargets IS NULL')
            ->setParameter('account', $account->getId(), UuidType::NAME)
            ->setParameter('federated', PostSource::Federated)
            ->getQuery()
            ->getResult();

        /** @var list<array{post: Uuid, group: Uuid}> $memberships */
        $memberships = $this->createQueryBuilder('p')
            ->select('p.id AS post', 'g.id AS group')
            ->join('p.audienceGroups', 'g')
            ->where('p.account = :account')
            ->setParameter('account', $account->getId(), UuidType::NAME)
            ->getQuery()
            ->getResult();
        $groups = [];
        foreach ($memberships as $membership) {
            $groups[$membership['post']->toRfc4122()][] = $membership['group']->toRfc4122();
        }

        $footprints = [];
        foreach ($rows as $row) {
            if ((int) $row['media'] < 1) {
                continue;
            }
            $ids = $groups[$row['id']->toRfc4122()] ?? [];
            sort($ids);
            $footprints[] = [
                'id' => $row['id'],
                'at' => $row['original'] ?? $row['published'],
                'visibility' => $row['visibility'],
                'archived' => null !== $row['archivedAt'],
                'groups' => $ids,
                'media' => (int) $row['media'],
            ];
        }

        return $footprints;
    }

    public function findByPublicId(string $publicId): ?Post
    {
        $id = PublicId::decode($publicId);

        return $id instanceof Uuid ? $this->find($id) : null;
    }

    /**
     * Fil « Publications » : ses propres publications et celles des comptes suivis.
     *
     * @param bool|null $local true : comptes de l'instance seulement (onglet Instance) ; false : comptes du fédivers
     *                         (onglet Fédéré) ; null : tous (onglet Abonnements)
     */
    public function homeTimeline(Account $viewer, ?Cursor $cursor, int $limit, ?bool $local = null): TimelinePage
    {
        // Auteurs lus d'abord, puis passés en liste : « p.account IN (liste) » en condition principale permet à la base
        // de parcourir l'index (account_id, published_at) de ces seuls comptes. Avec « p.account = :viewer OR
        // p.account IN (sous-requête) », MariaDB lisait toute la table posts (fédérées comprises) puis la triait.
        /** @var list<Uuid|string> $followed */
        $followed = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(f.following) AS id')
            ->from(Follow::class, 'f')
            ->where('f.follower = :viewer')
            ->andWhere('f.state = :accepted')
            ->setParameter('viewer', $viewer->getId(), UuidType::NAME)
            ->setParameter('accepted', FollowState::Accepted)
            ->getQuery()
            ->getSingleColumnResult();

        $qb = $this->base()
            ->where('p.account IN (:authors)')
            ->andWhere(\sprintf('p.account = :viewer OR p.visibility IN (:shared) OR (p.visibility = :groups AND %s)', self::MEMBER_OF_GROUPS))
            ->setParameter('authors', UuidList::of([$viewer->getId(), ...$followed], $this->getEntityManager()->getConnection()->getDatabasePlatform()), ArrayParameterType::STRING)
            ->setParameter('viewer', $viewer->getId(), UuidType::NAME)
            ->setParameter('shared', [Visibility::Public, Visibility::Unlisted, Visibility::Followers])
            ->setParameter('groups', Visibility::Groups);
        if (null !== $local) {
            $qb->andWhere($local ? 'a.domain IS NULL' : 'a.domain IS NOT NULL');
        }

        return $this->page($qb, $cursor, $limit);
    }

    /**
     * Fil « Local » : publications publiques des comptes de l'instance.
     */
    public function localTimeline(?Cursor $cursor, int $limit): TimelinePage
    {
        $qb = $this->base()
            ->where('a.domain IS NULL')
            ->andWhere('p.visibility = :public')
            ->setParameter('public', Visibility::Public);

        return $this->page($qb, $cursor, $limit);
    }

    /**
     * Publications d'un profil, filtrées selon ce que le visiteur a le droit de voir.
     *
     * @param list<Visibility> $visible
     * @param bool|null        $withMedia     true : avec photos ou vidéos (onglet Photos) ; false : publications
     *                                        texte (onglet Textes) ; null : toutes
     * @param bool             $withoutPinned sans les publications épinglées (montrées à part, en tête du profil)
     */
    public function profileTimeline(Account $account, array $visible, ?Cursor $cursor, int $limit, ?Account $viewer = null, ?bool $withMedia = null, bool $withoutPinned = false): TimelinePage
    {
        $qb = $this->base()
            ->where('p.account = :account')
            ->setParameter('account', $account->getId(), UuidType::NAME);
        $this->visibleTo($qb, $account, $visible, $viewer);
        $this->withMedia($qb, $withMedia);
        if ($withoutPinned) {
            $qb->andWhere('p.pinnedAt IS NULL');
        }

        return $this->page($qb, $cursor, $limit);
    }

    /**
     * Publications épinglées en tête d'un profil, la dernière épinglée d'abord, filtrées selon ce que le visiteur a
     * le droit de voir.
     *
     * @param list<Visibility> $visible
     * @param bool|null        $withMedia comme pour profileTimeline() : onglet Photos, onglet Textes ou toutes
     *
     * @return list<Post>
     */
    public function pinnedOf(Account $account, array $visible, ?Account $viewer = null, ?bool $withMedia = null): array
    {
        $qb = $this->createQueryBuilder('p')
            ->addSelect('a')
            ->join('p.account', 'a')
            ->where('p.account = :account')
            ->andWhere('p.pinnedAt IS NOT NULL')
            ->andWhere('p.archivedAt IS NULL')
            ->andWhere('p.pending = false')
            ->setParameter('account', $account->getId(), UuidType::NAME)
            ->orderBy('p.pinnedAt', \SortDirection::Descending)
            ->addOrderBy('p.id', \SortDirection::Descending);
        $this->visibleTo($qb, $account, $visible, $viewer);
        $this->withMedia($qb, $withMedia);

        /* @var list<Post> */
        return $qb->getQuery()->getResult();
    }

    /**
     * Nombre de publications épinglées par le compte (toutes visibilités), pour la limite de trois.
     */
    public function countPinned(Account $account): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.account = :account')
            ->andWhere('p.pinnedAt IS NOT NULL')
            ->andWhere('p.archivedAt IS NULL')
            ->setParameter('account', $account->getId(), UuidType::NAME)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Publications d'un profil plus récentes qu'une position donnée, les plus proches d'abord.
     *
     * @param list<Visibility> $visible
     *
     * @return list<Post> au plus $limit publications, de la plus récente à la plus ancienne
     */
    public function profileNewerThan(Account $account, array $visible, Cursor $from, int $limit, ?Account $viewer = null): array
    {
        $qb = $this->createQueryBuilder('p')
            ->addSelect('a')
            ->join('p.account', 'a')
            ->where('p.account = :account')
            ->andWhere('p.archivedAt IS NULL')
            ->andWhere('p.pending = false')
            ->andWhere('p.publishedAt > :cursorDate OR (p.publishedAt = :cursorDate AND p.id > :cursorId)')
            ->setParameter('account', $account->getId(), UuidType::NAME);
        $this->visibleTo($qb, $account, $visible, $viewer);
        /** @var list<Post> $posts */
        $posts = $qb
            ->setParameter('cursorDate', $from->publishedAt)
            ->setParameter('cursorId', $from->id, UuidType::NAME)
            ->orderBy('p.publishedAt', \SortDirection::Ascending)
            ->addOrderBy('p.id', \SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return array_reverse($posts);
    }

    /**
     * Publications avec photos ou vidéos d'un compte, pour son diaporama (toutes visibilités : il est réservé à son
     * auteur), de la plus récente à la plus ancienne. Ni archivées, ni en attente de conversion. Avec une période, les
     * $limit plus récentes de cette période (un jour de marge de chaque côté pour le fuseau horaire : la période exacte
     * est appliquée ensuite, au jour près).
     *
     * @return list<Post>
     */
    public function forSlideshow(Account $account, int $limit, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null): array
    {
        $qb = $this->slideshowPosts($account);
        if ($from instanceof \DateTimeImmutable) {
            $qb->andWhere('p.publishedAt >= :from')->setParameter('from', $from->setTime(0, 0)->modify('-1 day'), Types::DATETIME_IMMUTABLE);
        }
        if ($to instanceof \DateTimeImmutable) {
            $qb->andWhere('p.publishedAt < :to')->setParameter('to', $to->setTime(0, 0)->modify('+2 days'), Types::DATETIME_IMMUTABLE);
        }

        /* @var list<Post> */
        return $qb->setMaxResults($limit)->getQuery()->getResult();
    }

    /**
     * Publications choisies pour un diaporama (identifiants publics), parmi celles du compte, de la plus récente à la
     * plus ancienne : quelle que soit leur ancienneté.
     *
     * @param list<string> $publicIds
     *
     * @return list<Post>
     */
    public function chosenForSlideshow(Account $account, array $publicIds): array
    {
        $ids = array_values(array_filter(array_map(PublicId::decode(...), $publicIds)));
        if ([] === $ids) {
            return [];
        }

        /* @var list<Post> */
        return $this->slideshowPosts($account)
            ->andWhere('p.id IN (:ids)')
            ->setParameter('ids', UuidList::of($ids, $this->getEntityManager()->getConnection()->getDatabasePlatform()), ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();
    }

    private function slideshowPosts(Account $account): QueryBuilder
    {
        $qb = $this->base()
            ->where('p.account = :account')
            ->andWhere('p.archivedAt IS NULL')
            ->andWhere('p.pending = false')
            ->setParameter('account', $account->getId(), UuidType::NAME);
        $this->withMedia($qb, true);

        return $qb;
    }

    /**
     * Avec photos ou vidéos (true), sans (false : publications texte) ou toutes (null). Sous-requête EXISTS, portable.
     */
    private function withMedia(QueryBuilder $qb, ?bool $withMedia): void
    {
        if (null === $withMedia) {
            return;
        }
        $exists = $this->getEntityManager()->createQueryBuilder()
            ->select('1')
            ->from(MediaAttachment::class, 'pm')
            ->where('pm.post = p')
            ->getDQL();
        $qb->andWhere(($withMedia ? 'EXISTS' : 'NOT EXISTS').'('.$exists.')');
    }

    /**
     * @param list<Visibility> $visible
     */
    public function countForProfile(Account $account, array $visible, ?Account $viewer = null, ?bool $withMedia = null): int
    {
        $qb = $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.account = :account')
            ->andWhere('p.archivedAt IS NULL')
            ->andWhere('p.pending = false')
            ->setParameter('account', $account->getId(), UuidType::NAME);
        $this->visibleTo($qb, $account, $visible, $viewer);
        $this->withMedia($qb, $withMedia);

        return (int) $qb->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Publications d'un compte en attente de la conversion de leurs vidéos, les plus récentes d'abord.
     *
     * @return list<Post>
     */
    public function pendingOf(Account $account): array
    {
        /* @var list<Post> */
        return $this->createQueryBuilder('p')
            ->where('p.account = :account')
            ->andWhere('p.pending = true')
            ->setParameter('account', $account->getId(), UuidType::NAME)
            ->orderBy('p.publishedAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Publications archivées d'un compte, de la plus récente à la plus ancienne.
     */
    public function archiveOf(Account $account, ?Cursor $cursor, int $limit): TimelinePage
    {
        $qb = $this->base()
            ->where('p.account = :account')
            ->andWhere('p.archivedAt IS NOT NULL')
            ->setParameter('account', $account->getId(), UuidType::NAME);

        return $this->page($qb, $cursor, $limit, archived: true);
    }

    public function countArchived(Account $account): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.account = :account')
            ->andWhere('p.archivedAt IS NOT NULL')
            ->setParameter('account', $account->getId(), UuidType::NAME)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Publications importées sans annonce au fédivers, de la plus ancienne à la plus récente : celles que
     * leurs abonnés distants peuvent recevoir (ni privées, ni archivées).
     *
     * @return list<Post>
     */
    public function importedNotAnnounced(Account $account): array
    {
        /* @var list<Post> */
        return $this->createQueryBuilder('p')
            ->where('p.account = :account')
            ->andWhere('p.source IN (:sources)')
            ->andWhere('p.announce = false')
            ->andWhere('p.archivedAt IS NULL')
            ->andWhere('p.pending = false')
            ->andWhere('p.visibility != :private')
            ->setParameter('account', $account->getId(), UuidType::NAME)
            ->setParameter('sources', array_map(static fn (PostSource $s): string => $s->value, PostSource::imports()))
            ->setParameter('private', Visibility::Private)
            ->orderBy('p.publishedAt', \SortDirection::Ascending)
            ->addOrderBy('p.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Restreint aux visibilités permises ; « Groupes » seulement pour l'autrice ou l'auteur, et pour un visiteur
     * membre d'un des groupes de la publication (l'abonnement est vérifié par PostAccess::visibleFor).
     *
     * @param list<Visibility> $visible
     */
    private function visibleTo(QueryBuilder $qb, Account $author, array $visible, ?Account $viewer): void
    {
        $plain = array_values(array_filter($visible, static fn (Visibility $v): bool => Visibility::Groups !== $v));
        $conditions = [] !== $plain ? ['p.visibility IN (:visible)'] : [];
        if ([] !== $plain) {
            $qb->setParameter('visible', $plain);
        }
        if (\in_array(Visibility::Groups, $visible, true) && $viewer instanceof Account) {
            $conditions[] = $viewer->getId()->equals($author->getId())
                ? 'p.visibility = :groups'
                : 'p.visibility = :groups AND '.self::MEMBER_OF_GROUPS;
            $qb->setParameter('groups', Visibility::Groups);
            if (!$viewer->getId()->equals($author->getId())) {
                $qb->setParameter('viewer', $viewer->getId(), UuidType::NAME);
            }
        }
        $qb->andWhere([] === $conditions ? '1 = 0' : '('.implode(') OR (', $conditions).')');
    }

    private function base(): QueryBuilder
    {
        return $this->createQueryBuilder('p')
            ->addSelect('a')
            ->join('p.account', 'a')
            ->orderBy('p.publishedAt', \SortDirection::Descending)
            ->addOrderBy('p.id', \SortDirection::Descending);
    }

    /**
     * Les fils ne montrent jamais les publications archivées, sauf la page des archives.
     */
    private function page(QueryBuilder $qb, ?Cursor $cursor, int $limit, bool $archived = false): TimelinePage
    {
        if (!$archived) {
            $qb->andWhere('p.archivedAt IS NULL');
        }
        // En attente de la conversion de ses vidéos : seulement dans le bloc « En préparation » de son auteur.
        $qb->andWhere('p.pending = false');
        if ($cursor instanceof Cursor) {
            $qb->andWhere('p.publishedAt < :cursorDate OR (p.publishedAt = :cursorDate AND p.id < :cursorId)')
                ->setParameter('cursorDate', $cursor->publishedAt)
                ->setParameter('cursorId', $cursor->id, UuidType::NAME);
        }

        /** @var list<Post> $posts */
        $posts = $qb->setMaxResults($limit + 1)->getQuery()->getResult();

        $next = null;
        if (\count($posts) > $limit) {
            array_pop($posts);
            $last = array_last($posts);
            \assert(null !== $last);
            $next = Cursor::after($last);
        }

        return new TimelinePage($posts, $next);
    }
}
