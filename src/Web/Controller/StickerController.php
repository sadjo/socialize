<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Domain\Account\User;
use App\Media\Application\Story\StickerFile;
use App\Media\Application\Story\StickerLibrary;
use App\Media\Application\Story\StickerUnavailable;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Stickers des bibliothèques libres (OpenMoji, Openverse) pour l'éditeur de stories : recherche et images relayées
 * par le serveur, le navigateur ne contacte jamais ces services.
 */
#[IsGranted(User::ROLE_PUBLISHER)]
final class StickerController extends AbstractController
{
    private const string SOURCE = 'openmoji|openverse';
    private const string REF = '[0-9A-Za-z-]{1,64}';

    #[Route('/stories/stickers/recherche', name: 'app_sticker_search', methods: ['GET'])]
    public function search(StickerLibrary $library, TranslatorInterface $translator, #[MapQueryParameter] string $source = 'openmoji', #[MapQueryParameter] string $q = ''): JsonResponse
    {
        if (!\in_array($source, ['openmoji', 'openverse', 'gif'], true)) {
            return $this->json(['error' => $translator->trans('Bibliothèque inconnue.')], Response::HTTP_BAD_REQUEST);
        }
        try {
            $results = $library->search($source, mb_substr($q, 0, 100));
        } catch (StickerUnavailable $e) {
            return $this->json(['results' => [], 'error' => $translator->trans($e->getMessage())]);
        }

        // src : aperçu léger du sélecteur ; file : le sticker lui-même, posé sur la story.
        return $this->json(['results' => array_map(fn (array $r): array => $r + [
            'src' => $this->generateUrl('app_sticker_preview', ['source' => $r['source'], 'ref' => $r['ref']]),
            'file' => $this->generateUrl('app_sticker_file', ['source' => $r['source'], 'ref' => $r['ref']]),
        ], $results)]);
    }

    #[Route('/stories/stickers/{source}/{ref}', name: 'app_sticker_file', requirements: ['source' => self::SOURCE, 'ref' => self::REF], methods: ['GET'])]
    public function image(string $source, string $ref, Request $request, StickerLibrary $library): Response
    {
        return $this->serve(static fn (): StickerFile => $library->file($source, $ref), $request);
    }

    #[Route('/stories/stickers/{source}/{ref}/apercu', name: 'app_sticker_preview', requirements: ['source' => self::SOURCE, 'ref' => self::REF], methods: ['GET'])]
    public function preview(string $source, string $ref, Request $request, StickerLibrary $library): Response
    {
        return $this->serve(static fn (): StickerFile => $library->preview($source, $ref), $request);
    }

    /**
     * @param callable(): StickerFile $load
     */
    private function serve(callable $load, Request $request): Response
    {
        // Session relâchée : les aperçus se chargent en parallèle.
        if ($request->hasSession()) {
            $request->getSession()->save();
        }
        try {
            $file = $load();
        } catch (StickerUnavailable) {
            throw $this->createNotFoundException('Sticker introuvable.');
        }
        $response = new Response($file->bytes, headers: ['Content-Type' => $file->mimeType(), 'X-Content-Type-Options' => 'nosniff']);
        $response->setPrivate();
        $response->setMaxAge(86400);

        return $response;
    }
}
