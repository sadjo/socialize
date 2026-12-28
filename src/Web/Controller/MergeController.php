<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Application\Post\SameDayGroup;
use App\Core\Application\Post\SameDayPosts;
use App\Core\Domain\Account\User;
use App\Core\Domain\Post\Post;
use App\Core\Domain\PublicId;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Media\Application\MediaProcessingException;
use App\Media\Application\MergePosts;
use App\Media\Application\PostMerger;
use App\Web\Form\MergePostsType;
use App\Web\Security\CurrentAccount;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Regrouper en un carrousel des publications déjà parues le même jour (après un import Facebook, par exemple).
 */
#[IsGranted(User::ROLE_PUBLISHER, message: 'Votre compte n’a pas le droit de publier.')]
final class MergeController extends AbstractController
{
    public function __construct(
        private readonly CurrentAccount $currentAccount,
        private readonly PostRepository $posts,
        private readonly SameDayPosts $sameDay,
    ) {
    }

    #[Route('/regrouper', name: 'app_merge', methods: ['GET'])]
    public function index(): Response
    {
        $groups = $this->sameDay->groupsOf($this->currentAccount->require());
        $ids = array_merge(...array_map(static fn (SameDayGroup $g): array => $g->posts, $groups));
        $byId = [];
        foreach ([] === $ids ? [] : $this->posts->findBy(['id' => $ids]) as $post) {
            $byId[$post->getId()->toRfc4122()] = $post;
        }

        return $this->render('merge/index.html.twig', [
            'groups' => array_map(static fn (SameDayGroup $g): array => [
                'group' => $g,
                'posts' => array_values(array_filter(array_map(static fn (Uuid $id): ?Post => $byId[$id->toRfc4122()] ?? null, $g->posts))),
            ], $groups),
        ]);
    }

    /**
     * Tous les jours proposés d'un coup, légendes mises bout à bout (en tâche de fond : il peut y en avoir des centaines).
     */
    #[Route('/regrouper/tout', name: 'app_merge_all', methods: ['POST'])]
    public function all(Request $request, MessageBusInterface $bus): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('merge-all', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide. Rechargez la page et réessayez.');
        }
        $account = $this->currentAccount->require();
        $groups = array_values(array_filter($this->sameDay->groupsOf($account), static fn (SameDayGroup $g): bool => $g->fits()));
        foreach ($groups as $group) {
            $bus->dispatch(new MergePosts($account->getId()->toRfc4122(), array_map(static fn (Uuid $id): string => $id->toRfc4122(), $group->posts)));
        }
        $this->addFlash('success', \sprintf('Regroupement de %d jours lancé : les carrousels apparaissent au fil de l’eau sur votre profil.', \count($groups)));

        return $this->redirectToRoute('app_merge', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/regrouper/jour', name: 'app_merge_day', methods: ['GET', 'POST'])]
    public function day(Request $request, PostMerger $merger): Response
    {
        $account = $this->currentAccount->require();
        $posts = $this->proposed($request->query->getString('p'));
        $ids = array_map(static fn (Post $p): string => $p->getPublicId(), $posts);
        $form = $this->createForm(MergePostsType::class, [
            'posts' => $ids,
            'caption' => SameDayPosts::joinCaptions(array_map(static fn (Post $p): string => $p->getCaption(), $posts)),
        ], ['ids' => $ids]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{posts: list<string>, caption: ?string} $data */
            $data = $form->getData();
            $chosen = array_values(array_filter($posts, static fn (Post $p): bool => \in_array($p->getPublicId(), $data['posts'], true)));
            try {
                $merged = $merger->merge($account, $chosen, (string) $data['caption']);
                $this->addFlash('success', \sprintf('%d publications regroupées en un carrousel.', \count($chosen)));

                return $this->redirectToRoute('app_post_show', ['id' => $merged->getPublicId()], Response::HTTP_SEE_OTHER);
            } catch (MediaProcessingException $e) {
                $form->addError(new \Symfony\Component\Form\FormError($e->getMessage()));
            }
        }

        return $this->render('merge/day.html.twig', [
            'posts' => $posts,
            'form' => $form,
            'max_media' => Post::MAX_MEDIA,
        ]);
    }

    /**
     * Publications proposées au regroupement : celles du compte, regroupables, toutes du même jour et de même sorte.
     *
     * @return list<Post>
     */
    private function proposed(string $list): array
    {
        $account = $this->currentAccount->require();
        $ids = array_values(array_filter(array_map(PublicId::decode(...), \array_slice(explode(',', $list), 0, 50))));
        $posts = [] === $ids ? [] : $this->posts->findBy(['id' => $ids]);
        $key = null;
        foreach ($posts as $post) {
            $key ??= SameDayPosts::keyOf($post);
            if (!$post->isOwnedBy($account) || !SameDayPosts::isMergeable($post) || SameDayPosts::keyOf($post) !== $key) {
                throw new NotFoundHttpException('Ces publications ne peuvent pas être regroupées.');
            }
        }
        if (\count($posts) < 2) {
            throw new NotFoundHttpException('Ces publications ne peuvent pas être regroupées.');
        }
        usort($posts, static fn (Post $a, Post $b): int => [$a->getOriginalCreatedAt() ?? $a->getPublishedAt(), $a->getId()->toRfc4122()] <=> [$b->getOriginalCreatedAt() ?? $b->getPublishedAt(), $b->getId()->toRfc4122()]);

        return $posts;
    }
}
