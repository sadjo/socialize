<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Application\Post\PostAccess;
use App\Core\Application\Post\PostLinks;
use App\Core\Domain\Account\Account;
use App\Core\Domain\Media\MediaAttachment;
use App\Core\Domain\Post\Post;
use App\Core\Domain\Post\PostLink;
use App\Core\Domain\PublicId;
use App\Core\Infrastructure\Doctrine\PostLinkRepository;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Media\Application\MediaProcessingException;
use App\Media\Infrastructure\VipsImageProcessor;
use App\Web\Form\PostLinkType;
use App\Web\Http\LinkPreviewBots;
use App\Web\Security\CurrentAccount;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

/**
 * Partage d'une publication par lien secret, avec expiration : son autrice ou son auteur crée les liens (1 à 90 jours),
 * les voit avec leur nombre de visites et les révoque ; une personne sans compte ouvre le lien sur une page en
 * lecture seule (photos, vidéos, légende) et télécharge les originaux, jusqu'à l'expiration.
 */
final class PostLinkController extends AbstractController
{
    private const string KEY = '[0-9a-f]{32}';

    public function __construct(
        private readonly PostLinks $links,
        private readonly PostRepository $posts,
        private readonly CurrentAccount $currentAccount,
    ) {
    }

    #[Route('/p/{id}/liens', name: 'app_post_links', requirements: ['id' => Requirement::UID_BASE58], methods: ['GET', 'POST'])]
    public function index(string $id, Request $request): Response
    {
        $post = $this->ownPost($id);
        $form = $this->createForm(PostLinkType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{days: int} $data */
            $data = $form->getData();
            try {
                $link = $this->links->create($post, $this->author(), $data['days']);
                $this->addFlash('success', \sprintf('Lien créé, valable jusqu’au %s : copiez-le pour l’envoyer.', $link->getExpiresAt()->format('d/m/Y')));

                return $this->redirectToRoute('app_post_links', ['id' => $post->getPublicId()], Response::HTTP_SEE_OTHER);
            } catch (\DomainException $e) {
                $form->addError(new FormError($e->getMessage()));
            }
        }

        return $this->render('post/links.html.twig', [
            'post' => $post,
            'form' => $form,
            'links' => $this->links->activeFor($post),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/p/{id}/liens/{link}/revoquer', name: 'app_post_link_revoke', requirements: ['id' => Requirement::UID_BASE58, 'link' => Requirement::UID_BASE58], methods: ['POST'])]
    public function revoke(string $id, string $link, Request $request, PostLinkRepository $repository): RedirectResponse
    {
        $post = $this->ownPost($id);
        if (!$this->isCsrfTokenValid('post-link-revoke-'.$link, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide. Rechargez la page et réessayez.');
        }
        $linkId = PublicId::decode($link);
        $found = $linkId instanceof Uuid ? $repository->find($linkId) : null;
        if (!$found instanceof PostLink || !$found->getPost()->getId()->equals($post->getId())) {
            throw $this->createNotFoundException('Lien introuvable.');
        }
        $this->links->revoke($found);
        $this->addFlash('success', 'Lien révoqué : il ne s’ouvre plus.');

        return $this->redirectToRoute('app_post_links', ['id' => $post->getPublicId()], Response::HTTP_SEE_OTHER);
    }

    /**
     * Page de la publication ouverte par son lien, sans se connecter. « Voir dans Socialize » mène à la publication
     * dans l'application (écran de connexion d'abord, s'il le faut) ; pour un compte connecté, seulement s'il peut la
     * voir.
     */
    #[Route('/lien/{key}', name: 'app_post_link_show', requirements: ['key' => self::KEY], methods: ['GET'])]
    public function show(string $key, Request $request, PostAccess $access): Response
    {
        $link = $this->open($key);
        $viewer = $this->currentAccount->get();
        // Aperçu fabriqué par une messagerie (WhatsApp…) : pas une visite.
        if (!LinkPreviewBots::matches($request)) {
            $this->links->visit($link, $viewer);
        }
        $post = $link->getPost();

        $response = $this->render('post/shared_link.html.twig', [
            'link' => $link,
            'post' => $post,
            'preview_url' => null !== $this->previewPath($post) ? $this->generateUrl('app_post_link_preview', ['key' => $key], UrlGeneratorInterface::ABSOLUTE_URL) : null,
            'app_url' => !$viewer instanceof Account || $access->canView($post, $viewer) ? $this->generateUrl('app_post_show', ['id' => $post->getPublicId()]) : null,
        ]);

        return $this->private($response);
    }

    /**
     * Image d'aperçu du lien pour les messageries (WhatsApp, iMessage, Telegram…) : vignette 4:5 de 480 px (sous la
     * limite de poids de WhatsApp) de la première photo, ou de l'affiche de la première vidéo, en JPEG (format lu
     * partout), tant que le lien est valable.
     */
    #[Route('/lien/{key}/apercu.jpg', name: 'app_post_link_preview', requirements: ['key' => self::KEY], methods: ['GET'])]
    public function preview(string $key, FilesystemOperator $derivativesStorage, VipsImageProcessor $images): Response
    {
        $path = $this->previewPath($this->open($key)->getPost()) ?? throw new NotFoundHttpException('Pas d’aperçu.');
        try {
            $jpeg = $images->jpeg($derivativesStorage->read($path));
        } catch (FilesystemException|MediaProcessingException $e) {
            throw new NotFoundHttpException('Pas d’aperçu.', $e);
        }

        return $this->private(new Response($jpeg, headers: ['Content-Type' => 'image/jpeg']));
    }

    /**
     * Fichier d'origine d'un média de la publication, en téléchargement.
     */
    #[Route('/lien/{key}/original/{position}', name: 'app_post_link_original', requirements: ['key' => self::KEY, 'position' => '\d{1,2}'], methods: ['GET'])]
    public function original(string $key, int $position, FilesystemOperator $originalsStorage): Response
    {
        $post = $this->open($key)->getPost();
        $media = array_values($post->getMedia()->toArray())[$position] ?? null;
        if (!$media instanceof MediaAttachment || $media->isRemote() || !$media->isReady()) {
            throw new NotFoundHttpException('Média introuvable.');
        }
        $path = $media->getOriginalPath();
        try {
            $size = $originalsStorage->fileSize($path);
            $stream = $originalsStorage->readStream($path);
        } catch (FilesystemException $e) {
            throw new NotFoundHttpException('Média introuvable.', $e);
        }
        $response = new StreamedResponse(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, headers: ['Content-Type' => $media->getMimeType(), 'Content-Length' => (string) $size]);
        $extension = strtolower(pathinfo($path, \PATHINFO_EXTENSION));
        $name = \sprintf('socialize-%s-%d%s', $post->getPublicId(), $position + 1, '' !== $extension ? '.'.$extension : '');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $name));

        return $this->private($response);
    }

    /**
     * Copie locale qui sert d'aperçu : la vignette (480 px) du premier média prêt (null : aucune).
     */
    private function previewPath(Post $post): ?string
    {
        foreach ($post->getMedia() as $media) {
            if (!$media->isReady() || $media->isRemote()) {
                continue;
            }
            foreach ([MediaAttachment::DERIVATIVE_THUMB, 'thumb_720', MediaAttachment::DERIVATIVE_POSTER, MediaAttachment::DERIVATIVE_LARGE] as $name) {
                $path = $media->getDerivative($name);
                if (null !== $path) {
                    return $path;
                }
            }

            return null;
        }

        return null;
    }

    private function open(string $key): PostLink
    {
        return $this->links->find($key) ?? throw new NotFoundHttpException('Ce lien a expiré ou n’existe plus.');
    }

    /**
     * Ni cache partagé, ni indexation, ni adresse transmise aux sites liés : la clé reste secrète.
     */
    private function private(Response $response): Response
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /**
     * Publication de l'autrice ou de l'auteur connecté qui peut se partager par lien ; sinon, rien ici.
     */
    private function ownPost(string $id): Post
    {
        $account = $this->author();
        $post = $this->posts->findByPublicId($id);
        if (!$post instanceof Post || !$this->links->canShare($post, $account)) {
            throw $this->createNotFoundException('Cette publication n’existe pas, ou ne peut pas être partagée par lien.');
        }

        return $post;
    }

    private function author(): Account
    {
        return $this->currentAccount->require();
    }
}
