<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Domain\Account\Account;
use App\Core\Infrastructure\Doctrine\AccountRepository;
use App\Core\Infrastructure\Doctrine\AudienceGroupRepository;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Integration\Openverse\Application\MusicLibrary;
use App\Integration\Openverse\Application\OpenverseException;
use App\Web\Form\SlideshowType;
use App\Web\Security\CurrentAccount;
use App\Web\Slideshow\SlideshowData;
use App\Web\Slideshow\SlideshowSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Diaporama des publications de son propre profil : écran de réglage (période, type, ordre, publications cochées,
 * musique), puis lecteur plein écran, pensé pour être projeté sur un téléviseur (HDMI, AirPlay, Cast).
 */
final class SlideshowController extends AbstractController
{
    #[Route('/@{username}/diaporama', name: 'app_slideshow', requirements: ['username' => '[A-Za-z0-9_](?:[A-Za-z0-9_.\-]{0,98}[A-Za-z0-9_])?'], methods: ['GET', 'POST'])]
    public function __invoke(string $username, Request $request, CurrentAccount $currentAccount, AccountRepository $accounts, PostRepository $posts, AudienceGroupRepository $groups, SlideshowData $data, MusicLibrary $music, EntityManagerInterface $em): Response
    {
        $viewer = $currentAccount->require();
        $account = $accounts->findLocal($username);
        // Réservé à l'autrice ou l'auteur : pour tout autre compte, la page n'existe pas.
        if (!$account instanceof Account || !$viewer->getId()->equals($account->getId())) {
            throw new NotFoundHttpException('Cette page n’existe pas.');
        }

        $candidates = $posts->forSlideshow($account, SlideshowType::MAX_POSTS);
        $form = $this->createForm(SlideshowType::class, options: ['groups' => $groups->ownedBy($account)]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{posts: ?string, from: ?\DateTimeImmutable, to: ?\DateTimeImmutable, media: string, order: string, photoDuration: int, allMedia: bool, captions: bool, postMusic: bool, loop: bool, framing: string, visibility: list<string>, music: array{track: ?string, start: ?string}} $values */
            $values = $form->getData();
            $settings = SlideshowSettings::fromForm($values);
            $slides = $data->slides($candidates, $settings);
            // Son des vidéos relevé pendant la préparation (vidéos publiées avant ce relevé) : gardé pour la suite.
            $em->flush();
            if ([] === $slides) {
                $form->addError(new FormError('Aucune photo ni vidéo ne correspond à ces réglages : cochez au moins une publication de la période choisie.'));
            } else {
                try {
                    $choice = $music->choice($values['music']['track'], (int) $values['music']['start']);

                    return $this->render('slideshow/play.html.twig', [
                        'data' => $data->build($slides, $settings, $choice, $this->generateUrl('app_profile', ['username' => $account->getUsername()]), \sprintf('Diaporama de %s', $account->getDisplayName())),
                    ]);
                } catch (OpenverseException $e) {
                    $form->addError(new FormError($e->getMessage()));
                }
            }
        }

        return $this->render('slideshow/settings.html.twig', [
            'account' => $account,
            'form' => $form,
            'posts' => $candidates,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
