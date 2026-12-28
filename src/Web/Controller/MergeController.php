<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Application\Post\SameDayPosts;
use App\Core\Domain\Account\User;
use App\Core\Domain\Post\Post;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Media\Application\MediaProcessingException;
use App\Media\Application\PostMerger;
use App\Web\Form\MergePostsType;
use App\Web\Security\CurrentAccount;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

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

    /**
     * Ouvert depuis le menu « … » d'une publication : elle et les autres publications regroupables du même jour.
     */
    #[Route('/p/{id}/regrouper', name: 'app_merge_post', requirements: ['id' => Requirement::UID_BASE58], methods: ['GET', 'POST'])]
    public function post(string $id, Request $request, PostMerger $merger): Response
    {
        $account = $this->currentAccount->require();
        $post = $this->posts->findByPublicId($id);
        if (!$post instanceof Post || !$post->isOwnedBy($account)) {
            throw new NotFoundHttpException('Cette publication n’existe pas.');
        }
        $posts = $this->proposed($post);
        if (null === $posts) {
            $this->addFlash('error', 'Aucune autre publication de ce jour ne peut rejoindre celle-ci (même visibilité, sans J’aime ni commentaire, jamais envoyée sur Instagram).');

            return $this->redirectToRoute('app_post_show', ['id' => $id], Response::HTTP_SEE_OTHER);
        }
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
            'post' => $post,
            'posts' => $posts,
            'form' => $form,
            'max_media' => Post::MAX_MEDIA,
        ]);
    }

    /**
     * Publications proposées : celles du jour de la publication, de même visibilité et de même état, regroupables.
     *
     * @return list<Post>|null
     */
    private function proposed(Post $post): ?array
    {
        $group = $this->sameDay->groupWith($post);
        if (!$group instanceof \App\Core\Application\Post\SameDayGroup) {
            return null;
        }
        $posts = $this->posts->findBy(['id' => $group->posts]);
        usort($posts, static fn (Post $a, Post $b): int => [$a->getOriginalCreatedAt() ?? $a->getPublishedAt(), $a->getId()->toRfc4122()] <=> [$b->getOriginalCreatedAt() ?? $b->getPublishedAt(), $b->getId()->toRfc4122()]);

        return \count($posts) < 2 ? null : $posts;
    }
}
