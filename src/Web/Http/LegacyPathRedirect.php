<?php

declare(strict_types=1);

namespace App\Web\Http;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

/**
 * Anciennes adresses françaises des pages (avant la v0.9.105, où les chemins sont passés en anglais) : redirigées vers
 * les nouvelles, pour les liens déjà partagés (e-mails d'invitation, liens de partage, notifications reçues, favoris).
 * 301 pour une page (GET, HEAD), 308 pour un envoi de formulaire (la méthode et le contenu sont gardés). Les adresses
 * de la fédération et les retours OAuth n'ont pas changé.
 */
final class LegacyPathRedirect
{
    /** Ancien chemin → nouveau chemin (mêmes paramètres entre accolades). */
    public const array PATHS = [
        '/@{username}/a-la-une/{id}' => '/@{username}/highlights/{id}',
        '/@{username}/abonnements' => '/@{username}/following',
        '/@{username}/abonnes' => '/@{username}/followers',
        '/@{username}/accepter-l-abonnement' => '/@{username}/accept-follow',
        '/@{username}/archives' => '/@{username}/archive',
        '/@{username}/diaporama' => '/@{username}/slideshow',
        '/@{username}/en-preparation' => '/@{username}/pending',
        '/@{username}/ne-plus-suivre' => '/@{username}/unfollow',
        '/@{username}/publications' => '/@{username}/posts',
        '/@{username}/retirer-des-abonnes' => '/@{username}/remove-follower',
        '/@{username}/suivre' => '/@{username}/follow',
        '/@{username}/textes' => '/@{username}/texts',
        '/a-la-une/{id}/modifier' => '/highlights/{id}/edit',
        '/a-la-une/{id}/supprimer' => '/highlights/{id}/delete',
        '/abonnes/demandes' => '/followers/requests',
        '/admin/comptes' => '/admin/accounts',
        '/admin/comptes-mastodon/{id}/import-instagram' => '/admin/mastodon-accounts/{id}/instagram-import',
        '/admin/comptes-mastodon/{id}/supprimer' => '/admin/mastodon-accounts/{id}/delete',
        '/admin/comptes/{id}/droits/{right}' => '/admin/accounts/{id}/rights/{right}',
        '/admin/comptes/{id}/images' => '/admin/accounts/{id}/images',
        '/admin/comptes/{id}/mot-de-passe' => '/admin/accounts/{id}/password',
        '/admin/comptes/{id}/supprimer' => '/admin/accounts/{id}/delete',
        '/admin/instance/apercu' => '/admin/instance/preview',
        '/admin/invitations/{id}/revoquer' => '/admin/invitations/{id}/revoke',
        '/admin/invitations/{id}/supprimer' => '/admin/invitations/{id}/delete',
        '/aide' => '/help',
        '/aide/{slug}' => '/help/{slug}',
        '/c/{id}/supprimer' => '/c/{id}/delete',
        '/comptes/{key}/basculer' => '/accounts/{key}/switch',
        '/comptes/{key}/retirer' => '/accounts/{key}/remove',
        '/connexion' => '/login',
        '/connexion/mastodon' => '/login/mastodon',
        '/deconnexion' => '/logout',
        '/diaporama-video/{token}/{index}.m3u8' => '/slideshow-video/{token}/{index}.m3u8',
        '/diaporamas' => '/slideshows',
        '/diaporamas/nouveau' => '/slideshows/new',
        '/diaporamas/publications' => '/slideshows/posts',
        '/diaporamas/video' => '/slideshows/video',
        '/diaporamas/video/{token}' => '/slideshows/video/{token}',
        '/diaporamas/video/{token}/{mode}' => '/slideshows/video/{token}/{mode}',
        '/diaporamas/{id}' => '/slideshows/{id}',
        '/diaporamas/{id}/lecture' => '/slideshows/{id}/play',
        '/diaporamas/{id}/partage' => '/slideshows/{id}/share',
        '/diaporamas/{id}/partage/{share}/retirer' => '/slideshows/{id}/share/{share}/remove',
        '/diaporamas/{id}/publications' => '/slideshows/{id}/posts',
        '/diaporamas/{id}/retirer' => '/slideshows/{id}/leave',
        '/diaporamas/{id}/supprimer' => '/slideshows/{id}/delete',
        '/federe' => '/federated',
        '/immich/apercu/{asset}' => '/immich/preview/{asset}',
        '/immich/grand/{asset}' => '/immich/large/{asset}',
        '/immich/phototheque' => '/immich/library',
        '/import/envoi' => '/import/upload',
        '/import/{id}/abandonner' => '/import/{id}/cancel',
        '/import/{id}/apercu/{item}' => '/import/{id}/preview/{item}',
        '/import/{id}/etat' => '/import/{id}/status',
        '/import/{id}/parties/{index}' => '/import/{id}/parts/{index}',
        '/import/{id}/progression' => '/import/{id}/progress',
        '/inscription' => '/signup',
        '/inscription/mastodon' => '/signup/mastodon',
        '/inscription/mastodon/confirmation' => '/signup/mastodon/confirm',
        '/instagram/envois/{id}/reessayer' => '/instagram/crossposts/{id}/retry',
        '/installer' => '/install',
        '/lien/{key}' => '/link/{key}',
        '/lien/{key}/apercu.jpg' => '/link/{key}/preview.jpg',
        '/lien/{key}/original/{position}' => '/link/{key}/original/{position}',
        '/mot-de-passe-oublie' => '/forgot-password',
        '/mot-de-passe/nouveau' => '/reset-password',
        '/musique/ecouter/{openverseId}' => '/music/listen/{openverseId}',
        '/musique/favoris' => '/music/favorites',
        '/musique/favoris/{openverseId}' => '/music/favorites/{openverseId}',
        '/musique/recherche' => '/music/search',
        '/musique/vignette/{openverseId}' => '/music/thumbnail/{openverseId}',
        '/notifications/appareils' => '/notifications/devices',
        '/notifications/appareils/retirer' => '/notifications/devices/remove',
        '/notifications/tout-lu' => '/notifications/read-all',
        '/notifications/tout-supprimer' => '/notifications/delete-all',
        '/notifications/{id}/lue' => '/notifications/{id}/read',
        '/notifications/{id}/ouvrir' => '/notifications/{id}/open',
        '/notifications/{id}/supprimer' => '/notifications/{id}/delete',
        '/p/{id}/aimer' => '/p/{id}/like',
        '/p/{id}/archiver' => '/p/{id}/archive',
        '/p/{id}/commentaires' => '/p/{id}/comments',
        '/p/{id}/desarchiver' => '/p/{id}/unarchive',
        '/p/{id}/jaime' => '/p/{id}/likes',
        '/p/{id}/liens' => '/p/{id}/links',
        '/p/{id}/liens/{link}/revoquer' => '/p/{id}/links/{link}/revoke',
        '/p/{id}/modifier' => '/p/{id}/edit',
        '/p/{id}/partage/{position}' => '/p/{id}/share/{position}',
        '/p/{id}/supprimer' => '/p/{id}/delete',
        '/publier' => '/compose',
        '/publier/mastodon' => '/compose/mastodon',
        '/recherche' => '/search',
        '/reglages' => '/settings',
        '/reglages/apparence' => '/settings/appearance',
        '/reglages/groupes' => '/settings/groups',
        '/reglages/groupes/{id}' => '/settings/groups/{id}',
        '/reglages/groupes/{id}/supprimer' => '/settings/groups/{id}/delete',
        '/reglages/immich' => '/settings/immich',
        '/reglages/immich/deconnecter' => '/settings/immich/disconnect',
        '/reglages/instagram' => '/settings/instagram',
        '/reglages/instagram/application/retirer' => '/settings/instagram/app/remove',
        '/reglages/instagram/connexion' => '/settings/instagram/connect',
        '/reglages/instagram/deconnecter' => '/settings/instagram/disconnect',
        '/reglages/mot-de-passe' => '/settings/password',
        '/reglages/synology-photos' => '/settings/synology-photos',
        '/reglages/synology-photos/deconnecter' => '/settings/synology-photos/disconnect',
        '/stories/a-la-une' => '/stories/highlights',
        '/stories/archives/{id}' => '/stories/archive/{id}',
        '/stories/mes-stories' => '/stories/mine',
        '/stories/nouvelle' => '/stories/new',
        '/stories/{id}/partage' => '/stories/{id}/share',
        '/stories/{id}/retirer-de-la-une' => '/stories/{id}/unpin',
        '/stories/{id}/supprimer' => '/stories/{id}/delete',
        '/stories/{id}/vue' => '/stories/{id}/seen',
        '/synology-photos/apercu/{space}/{cacheKey}' => '/synology-photos/preview/{space}/{cacheKey}',
        '/synology-photos/grand/{space}/{cacheKey}' => '/synology-photos/large/{space}/{cacheKey}',
        '/synology-photos/phototheque' => '/synology-photos/library',
    ];

    /** @var list<array{regex: string, target: string, names: list<string>}>|null */
    private ?array $compiled = null;

    #[AsEventListener(priority: 64)]
    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if (!$exception instanceof NotFoundHttpException || !$exception->getPrevious() instanceof ResourceNotFoundException) {
            return;
        }
        $request = $event->getRequest();
        $target = $this->target($request->getPathInfo());
        if (null === $target) {
            return;
        }
        $query = $request->getQueryString();
        $event->setResponse(new RedirectResponse(
            $request->getBaseUrl().$target.(null !== $query ? '?'.$query : ''),
            \in_array($request->getMethod(), ['GET', 'HEAD'], true) ? Response::HTTP_MOVED_PERMANENTLY : Response::HTTP_PERMANENTLY_REDIRECT,
        ));
    }

    /**
     * Nouveau chemin d'une ancienne adresse, ou null.
     */
    public function target(string $path): ?string
    {
        foreach ($this->compiled() as $rule) {
            if (1 === preg_match($rule['regex'], $path, $m)) {
                $replacements = [];
                foreach ($rule['names'] as $name) {
                    $replacements['{'.$name.'}'] = $m[$name];
                }

                return strtr($rule['target'], $replacements);
            }
        }

        return null;
    }

    /**
     * @return list<array{regex: string, target: string, names: list<string>}>
     */
    private function compiled(): array
    {
        if (null === $this->compiled) {
            $this->compiled = [];
            foreach (self::PATHS as $old => $new) {
                preg_match_all('/\{(\w+)\}/', $old, $names);
                $parts = preg_split('/(\{\w+\})/', $old, -1, \PREG_SPLIT_DELIM_CAPTURE) ?: [];
                $regex = '';
                foreach ($parts as $part) {
                    $regex .= 1 === preg_match('/^\{(\w+)\}$/', $part, $n) ? '(?P<'.$n[1].'>[^/]+?)' : preg_quote($part, '#');
                }
                $this->compiled[] = ['regex' => '#^'.$regex.'$#', 'target' => $new, 'names' => $names[1]];
            }
        }

        return $this->compiled;
    }
}
