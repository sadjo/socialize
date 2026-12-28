<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Application\Post\SameDayPosts;
use App\Core\Application\Social\AudienceGroups;
use App\Core\Domain\Account\User;
use App\Core\Domain\Post\Post;
use App\Core\Domain\Social\AudienceGroup;
use App\Core\Domain\Story\Story;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Core\Infrastructure\Doctrine\StoryRepository;
use App\Import\Instagram\Application\ArchiveImporter;
use App\Import\Instagram\Application\ArchiveUploads;
use App\Import\Instagram\Application\ChunkRejected;
use App\Import\Instagram\Application\ImportException;
use App\Import\Instagram\Application\ImportPreviews;
use App\Import\Instagram\Domain\ImportItem;
use App\Import\Instagram\Domain\ImportStatus;
use App\Import\Instagram\Domain\InstagramImport;
use App\Import\Instagram\Domain\ItemKind;
use App\Import\Instagram\Domain\ItemStatus;
use App\Import\Instagram\Domain\Placement;
use App\Import\Instagram\Infrastructure\Doctrine\ImportItemRepository;
use App\Import\Instagram\Infrastructure\Doctrine\InstagramImportRepository;
use App\Integration\Mastodon\Domain\MastodonUser;
use App\Web\Controller\Payload\StartImport;
use App\Web\Form\ImportOptionsType;
use App\Web\Form\MergePostsType;
use App\Web\Security\CurrentAccount;
use App\Web\Security\ImportVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Import d'une archive Instagram ou Facebook : envoi par morceaux, analyse, options, choix publication par publication, import.
 */
// Un compte Mastodon connecté publie sur son serveur : il n'a pas besoin du droit de publier ici.
#[IsGranted(new Expression("is_granted('".User::ROLE_PUBLISHER."') or is_granted('".MastodonUser::ROLE."')"), message: 'Votre compte n’a pas le droit de publier.')]
#[IsGranted(User::ROLE_INSTAGRAM_IMPORTER, message: 'Votre compte n’a pas le droit d’importer une archive Instagram ou Facebook.')]
final class ImportController extends AbstractController
{
    /** Jeton des envois (JavaScript) : en-tête X-CSRF-Token. */
    private const string UPLOAD_TOKEN = 'import-upload';

    public function __construct(
        private readonly InstagramImportRepository $imports,
        private readonly CurrentAccount $currentAccount,
        private readonly PostRepository $posts,
        private readonly StoryRepository $stories,
    ) {
    }

    #[Route('/import', name: 'app_import', methods: ['GET'])]
    public function index(ImportItemRepository $items): Response
    {
        $account = $this->currentAccount->require();
        $active = $this->imports->activeFor($account);
        if ($active instanceof InstagramImport && ImportStatus::Uploading !== $active->getStatus()) {
            return $this->redirectToRoute('app_import_show', ['id' => $active->getPublicId()]);
        }
        // Import terminé mais vidéos encore en traitement : sa progression reste affichée.
        $latest = $this->imports->finishedFor($account, 1)[0] ?? null;
        if (!$active instanceof InstagramImport && $latest instanceof InstagramImport && $items->videoProgress($latest)['processing'] > 0) {
            return $this->redirectToRoute('app_import_show', ['id' => $latest->getPublicId()]);
        }

        return $this->render('import/start.html.twig', [
            'resume' => $active,
            'finished' => $this->imports->finishedFor($account, 50),
        ]);
    }

    #[Route('/import/upload', name: 'app_import_begin', methods: ['POST'])]
    public function begin(#[MapRequestPayload] StartImport $payload, Request $request, ArchiveUploads $uploads, TranslatorInterface $translator): JsonResponse
    {
        $this->checkUploadToken($request);
        try {
            $import = $uploads->begin($this->currentAccount->require(), array_map(static fn (Payload\ArchivePart $p): array => ['name' => $p->name, 'size' => $p->size], $payload->parts));
        } catch (ImportException $e) {
            return $this->json(['error' => $translator->trans($e->getMessage())], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->uploadState($import));
    }

    #[Route('/import/{id}/parts/{index}', name: 'app_import_chunk', requirements: ['id' => Requirement::UID_BASE58, 'index' => '\d{1,2}'], methods: ['POST'])]
    public function chunk(
        string $id,
        int $index,
        Request $request,
        ArchiveUploads $uploads,
        TranslatorInterface $translator,
        #[Autowire(service: 'profiler')] ?Profiler $profiler = null,
    ): JsonResponse {
        // Le profileur (développement) garderait en mémoire chaque morceau de 50 Mo.
        $profiler?->disable();
        $this->checkUploadToken($request);
        $import = $this->import($id);
        $chunk = $request->getContent(true);
        try {
            $received = $uploads->append($import, $index, $request->query->getInt('debut'), $chunk);
        } catch (ChunkRejected $e) {
            return $this->json(['received' => $e->expectedOffset, 'error' => $translator->trans($e->getMessage())], Response::HTTP_CONFLICT);
        } catch (ImportException $e) {
            return $this->json(['error' => $translator->trans($e->getMessage())], Response::HTTP_UNPROCESSABLE_ENTITY);
        } finally {
            if (\is_resource($chunk)) {
                fclose($chunk);
            }
        }

        return $this->json(['received' => $received, 'status' => $import->getStatus()->value]);
    }

    #[Route('/import/{id}/status', name: 'app_import_status', requirements: ['id' => Requirement::UID_BASE58], methods: ['GET'])]
    public function status(string $id): JsonResponse
    {
        return $this->json($this->uploadState($this->import($id)));
    }

    #[Route('/import/{id}', name: 'app_import_show', requirements: ['id' => Requirement::UID_BASE58], methods: ['GET', 'POST'])]
    public function show(string $id, Request $request, ArchiveImporter $importer, ImportItemRepository $items, AudienceGroups $groups): Response
    {
        $import = $this->import($id);
        $form = null;
        $posts = [];
        if (ImportStatus::Ready === $import->getStatus()) {
            $posts = $items->posts($import);
            $accountGroups = $groups->of($import->getAccount());
            $form = $this->createForm(ImportOptionsType::class, [
                'placement' => $import->getPlacement(),
                'defaultGroup' => $import->getDefaultGroup(),
                'keepOriginalDates' => true,
                'importStories' => true,
            ], ['groups' => $accountGroups]);
            $form->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid()) {
                /** @var array{placement: Placement, defaultGroup: ?string, keepOriginalDates: bool, importStories: bool} $data */
                $data = $form->getData();
                // Une liste déroulante par publication : vide = la visibilité de tout l'import.
                $choices = $request->request->all('choix');
                // Et son groupe pour « Abonnés seulement » : vide = groupe par défaut, « all » = tous les abonnés.
                $groupChoices = $request->request->all('groupe');
                $groupIds = array_map(static fn (AudienceGroup $g): string => $g->getPublicId(), $accountGroups);
                foreach ($posts as $post) {
                    $value = $choices[$post->getPublicId()] ?? null;
                    $post->choose(\is_string($value) ? Placement::tryFrom($value) : $post->getChoice());
                    $group = $groupChoices[$post->getPublicId()] ?? null;
                    if (\is_string($group)) {
                        $post->chooseGroup(ImportItem::GROUP_ALL === $group || \in_array($group, $groupIds, true) ? $group : null);
                    }
                }
                $importer->launch($import, $data['placement'], $data['keepOriginalDates'], $data['importStories'], $data['defaultGroup']);

                return $this->redirectToRoute('app_import_show', ['id' => $id], Response::HTTP_SEE_OTHER);
            }
            if ($form->isSubmitted() && \count($request->request->all(), \COUNT_RECURSIVE) >= (int) \ini_get('max_input_vars')) {
                // Formulaire tronqué par PHP (max_input_vars) : le jeton de sécurité, envoyé en dernier, est perdu.
                $this->addFlash('error', 'Le formulaire est arrivé incomplet (trop de choix envoyés à la fois). Rechargez la page et relancez l’import : seules les publications dont vous changez la visibilité sont envoyées.');
            }
        }

        return $this->render('import/show.html.twig', $this->report($import, $items) + [
            'import' => $import,
            'form' => $form,
            'posts' => $posts,
            'day_groups' => $form instanceof \Symfony\Component\Form\FormInterface && $import->getAccount()->isLocal() ? $this->dayGroups($posts) : [],
            'placements' => Placement::cases(),
            'groups' => $form instanceof \Symfony\Component\Form\FormInterface ? $groups->of($import->getAccount()) : [],
            'progress' => $items->countByStatus($import),
            'videos' => $items->videoProgress($import),
        ]);
    }

    /**
     * Étape 3 : les publications d'un même jour regroupées en un carrousel (une seule publication sera créée).
     */
    #[Route('/import/{id}/regrouper/{day}/{kind}', name: 'app_import_group', requirements: ['id' => Requirement::UID_BASE58, 'day' => '\\d{4}-\\d{2}-\\d{2}', 'kind' => 'post|archived_post'], methods: ['GET', 'POST'])]
    public function group(string $id, string $day, string $kind, Request $request, ImportItemRepository $items, EntityManagerInterface $em): Response
    {
        [$import, $candidates] = $this->dayCandidates($id, $day, $kind, $items);
        $members = array_filter($candidates, static fn (ImportItem $i): bool => $i->isGroupLead() || $i->isGroupMember());
        $lead = array_find($candidates, static fn (ImportItem $i): bool => $i->isGroupLead());
        // Proposé par défaut : le regroupement déjà fait, sinon tout le jour sauf les publications déjà présentes.
        $selected = [] !== $members ? $members : array_filter($candidates, static fn (ImportItem $i): bool => !$i->isProbableDuplicate());
        $ids = array_map(static fn (ImportItem $i): string => $i->getPublicId(), $candidates);
        $form = $this->createForm(MergePostsType::class, [
            'posts' => array_values(array_map(static fn (ImportItem $i): string => $i->getPublicId(), $selected)),
            'caption' => $lead?->getGroupCaption() ?? SameDayPosts::joinCaptions(array_values(array_map(static fn (ImportItem $i): string => $i->getCaption(), $selected))),
        ], ['ids' => $ids]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{posts: list<string>, caption: ?string} $data */
            $data = $form->getData();
            $chosen = array_values(array_filter($candidates, static fn (ImportItem $i): bool => \in_array($i->getPublicId(), $data['posts'], true)));
            $media = array_sum(array_map(static fn (ImportItem $i): int => \count($i->getMediaUris()), $chosen));
            if ($media > Post::MAX_MEDIA) {
                $form->addError(new \Symfony\Component\Form\FormError(\sprintf('Une publication contient au plus %d médias : retirez des publications du regroupement.', Post::MAX_MEDIA)));
            } else {
                array_walk($candidates, static fn (ImportItem $i) => $i->leaveGroup());
                $head = $chosen[0];
                $head->leadGroup((string) $data['caption']);
                // Regrouper une publication réglée sur « Ne pas importer », c'est vouloir l'importer.
                if (Placement::Skip === $head->getChoice()) {
                    $head->choose(null);
                }
                foreach (\array_slice($chosen, 1) as $member) {
                    $member->joinGroup($head);
                }
                $em->flush();
                $this->addFlash('success', \sprintf('%d publications du %s regroupées : elles formeront un seul carrousel.', \count($chosen), $head->getTakenAt()->format('d/m/Y')));

                return $this->redirectToRoute('app_import_show', ['id' => $id, '_fragment' => 'regroupements'], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('import/group.html.twig', [
            'import' => $import,
            'items' => $candidates,
            'form' => $form,
            'day' => $day,
            'kind' => $kind,
            'grouped' => $lead instanceof ImportItem,
            'selected' => array_values(array_map(static fn (ImportItem $i): string => $i->getPublicId(), $selected)),
            'max_media' => Post::MAX_MEDIA,
        ]);
    }

    /**
     * Étape 3 : tous les jours pas encore regroupés, d'un coup (légendes mises bout à bout, publications déjà présentes
     * laissées à part, jours de plus de 20 médias laissés au choix).
     */
    #[Route('/import/{id}/regrouper-tout', name: 'app_import_group_all', requirements: ['id' => Requirement::UID_BASE58], methods: ['POST'])]
    public function groupAll(string $id, Request $request, ImportItemRepository $items, EntityManagerInterface $em): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('import-group-all-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide. Rechargez la page et réessayez.');
        }
        $import = $this->import($id);
        if (ImportStatus::Ready !== $import->getStatus() || !$import->getAccount()->isLocal()) {
            throw new NotFoundHttpException('Ce regroupement n’est plus possible.');
        }
        $grouped = 0;
        foreach ($this->dayGroups($items->posts($import)) as $day) {
            if ($day['grouped'] > 0) {
                continue;
            }
            $chosen = array_values(array_filter($items->pendingOfDay($import, $day['date'], ItemKind::from($day['kind'])), static fn (ImportItem $i): bool => !$i->isProbableDuplicate()));
            if (\count($chosen) < 2 || array_sum(array_map(static fn (ImportItem $i): int => \count($i->getMediaUris()), $chosen)) > Post::MAX_MEDIA) {
                continue;
            }
            $chosen[0]->leadGroup(SameDayPosts::joinCaptions(array_map(static fn (ImportItem $i): string => $i->getCaption(), $chosen)));
            foreach (\array_slice($chosen, 1) as $member) {
                $member->joinGroup($chosen[0]);
            }
            ++$grouped;
        }
        $em->flush();
        $this->addFlash('success', \sprintf('%d jours regroupés en carrousels. Ouvrez un jour pour en changer les publications ou la légende.', $grouped));

        return $this->redirectToRoute('app_import_show', ['id' => $id, '_fragment' => 'regroupements'], Response::HTTP_SEE_OTHER);
    }

    #[Route('/import/{id}/regrouper/{day}/{kind}/annuler', name: 'app_import_ungroup', requirements: ['id' => Requirement::UID_BASE58, 'day' => '\\d{4}-\\d{2}-\\d{2}', 'kind' => 'post|archived_post'], methods: ['POST'])]
    public function ungroup(string $id, string $day, string $kind, Request $request, ImportItemRepository $items, EntityManagerInterface $em): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('import-ungroup-'.$id.'-'.$day, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide. Rechargez la page et réessayez.');
        }
        [, $candidates] = $this->dayCandidates($id, $day, $kind, $items);
        array_walk($candidates, static fn (ImportItem $i) => $i->leaveGroup());
        $em->flush();
        $this->addFlash('success', 'Regroupement annulé : chaque publication sera importée à part.');

        return $this->redirectToRoute('app_import_show', ['id' => $id, '_fragment' => 'regroupements'], Response::HTTP_SEE_OTHER);
    }

    /**
     * Jours qui comptent plusieurs publications en attente (de même sorte), des plus récents aux plus anciens.
     *
     * @param list<ImportItem> $posts
     *
     * @return list<array{day: string, kind: string, date: \DateTimeImmutable, count: int, media: int, grouped: int}>
     */
    private function dayGroups(array $posts): array
    {
        $days = [];
        foreach ($posts as $item) {
            if (ItemStatus::Pending !== $item->getStatus()) {
                continue;
            }
            $key = $item->getTakenAt()->format('Y-m-d').'|'.$item->getKind()->value;
            $days[$key] ??= ['day' => $item->getTakenAt()->format('Y-m-d'), 'kind' => $item->getKind()->value, 'date' => $item->getTakenAt(), 'count' => 0, 'media' => 0, 'grouped' => 0];
            ++$days[$key]['count'];
            $days[$key]['media'] += \count($item->getMediaUris());
            $days[$key]['grouped'] += $item->isGroupLead() || $item->isGroupMember() ? 1 : 0;
        }

        return array_values(array_filter($days, static fn (array $d): bool => $d['count'] > 1));
    }

    /**
     * Publications en attente d'un jour, dans un import prêt d'un compte d'ici (vers Mastodon, pas de regroupement).
     *
     * @return array{0: InstagramImport, 1: list<ImportItem>}
     */
    private function dayCandidates(string $id, string $day, string $kind, ImportItemRepository $items): array
    {
        $import = $this->import($id);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
        if (ImportStatus::Ready !== $import->getStatus() || !$import->getAccount()->isLocal() || !$date instanceof \DateTimeImmutable) {
            throw new NotFoundHttpException('Ce regroupement n’est plus possible.');
        }
        $candidates = $items->pendingOfDay($import, $date, ItemKind::from($kind));
        if (\count($candidates) < 2) {
            throw new NotFoundHttpException('Ce jour ne compte pas plusieurs publications.');
        }

        return [$import, $candidates];
    }

    #[Route('/import/{id}/progress', name: 'app_import_progress', requirements: ['id' => Requirement::UID_BASE58], methods: ['GET'])]
    public function progress(string $id, ImportItemRepository $items): Response
    {
        $import = $this->import($id);

        return $this->render('import/_progress.html.twig', [
            'in_frame' => true,
            'import' => $import,
            'progress' => $items->countByStatus($import),
            'videos' => $items->videoProgress($import),
        ]);
    }

    #[Route('/import/{id}/preview/{item}', name: 'app_import_preview', requirements: ['id' => Requirement::UID_BASE58, 'item' => Requirement::UID_BASE58], methods: ['GET'])]
    public function preview(string $id, string $item, ImportItemRepository $items, ImportPreviews $previews): BinaryFileResponse
    {
        $element = $items->findInImport($this->import($id), $item);
        $path = $element instanceof ImportItem ? $previews->thumbnail($element) : null;
        if (null === $path) {
            throw new NotFoundHttpException('Pas d’aperçu pour cet élément.');
        }
        $response = new BinaryFileResponse($path, headers: ['Content-Type' => 'image/webp']);
        $response->setPrivate();
        $response->setMaxAge(3600);

        return $response;
    }

    #[Route('/import/{id}/cancel', name: 'app_import_cancel', requirements: ['id' => Requirement::UID_BASE58], methods: ['POST'])]
    public function cancel(string $id, Request $request, ArchiveUploads $uploads): RedirectResponse
    {
        $import = $this->import($id);
        if (!$this->isCsrfTokenValid('import-cancel-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide. Rechargez la page et réessayez.');
        }
        $uploads->cancel($import);
        $this->addFlash('success', 'Import abandonné. Les publications déjà importées restent sur votre profil.');

        return $this->redirectToRoute('app_import', status: Response::HTTP_SEE_OTHER);
    }

    /**
     * Détail d'un import fini : chaque élément, avec la publication ou la story créée (null si supprimée depuis).
     *
     * @return array{elements: list<ImportItem>, targets: array<string, Post|Story>}
     */
    private function report(InstagramImport $import, ImportItemRepository $items): array
    {
        if ($import->getStatus()->isActive()) {
            return ['elements' => [], 'targets' => []];
        }
        $elements = $items->allOf($import);
        $ids = array_values(array_filter(array_map(static fn (ImportItem $i): ?Uuid => $i->getTargetId(), $elements)));
        $targets = [];
        if ([] !== $ids) {
            foreach ([...$this->posts->findBy(['id' => $ids]), ...$this->stories->findBy(['id' => $ids])] as $target) {
                $targets[$target->getId()->toRfc4122()] = $target;
            }
        }

        return ['elements' => $elements, 'targets' => $targets];
    }

    /**
     * @return array<string, mixed>
     */
    private function uploadState(InstagramImport $import): array
    {
        $id = $import->getPublicId();

        return [
            'id' => $id,
            'status' => $import->getStatus()->value,
            'show_url' => $this->generateUrl('app_import_show', ['id' => $id]),
            'parts' => array_map(fn (array $part, int $index): array => [
                'name' => $part['name'],
                'size' => $part['size'],
                'received' => $part['received'],
                'url' => $this->generateUrl('app_import_chunk', ['id' => $id, 'index' => $index]),
            ], $import->getParts(), array_keys($import->getParts())),
        ];
    }

    private function import(string $id): InstagramImport
    {
        $import = $this->imports->findByPublicId($id);
        if (!$import instanceof InstagramImport || !$this->isGranted(ImportVoter::MANAGE, $import)) {
            throw new NotFoundHttpException('Cet import n’existe pas.');
        }

        return $import;
    }

    private function checkUploadToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::UPLOAD_TOKEN, (string) $request->headers->get('X-CSRF-Token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide. Rechargez la page et réessayez.');
        }
    }
}
