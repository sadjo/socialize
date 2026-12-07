<?php

declare(strict_types=1);

namespace App\Web\Form;

use App\Core\Domain\Post\Visibility;
use App\Core\Domain\Slideshow\Slideshow;
use App\Core\Domain\Social\AudienceGroup;
use App\Web\Slideshow\SlideshowSettings;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Réglages d'un diaporama : période, type de média, ordre, durée des photos, légendes, musique, et publications
 * cochées dans la grille (identifiants publics, séparés par des virgules, remplis par slideshow-setup). Le titre ne
 * sert qu'à l'enregistrement (bouton « Enregistrer »), pour le retrouver dans Diaporamas, comme les comptes avec qui le
 * partager dès son enregistrement.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class SlideshowType extends AbstractType
{
    /** Nombre maximal de publications proposées et retenues. */
    public const int MAX_POSTS = 500;

    public function __construct(
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<AudienceGroup> $groups */
        $groups = $options['groups'];
        $audiences = $this->audiences($groups);

        $builder
            ->add('title', TextType::class, [
                'label' => 'Titre',
                'required' => false,
                'attr' => ['maxlength' => Slideshow::MAX_TITLE_LENGTH, 'placeholder' => 'Vacances d’été'],
                'constraints' => [new Assert\Length(max: Slideshow::MAX_TITLE_LENGTH)],
            ])
            // Comptes avec qui partager le diaporama à son enregistrement (facultatif).
            ->add('share', TextType::class, [
                'label' => 'Partager avec',
                'required' => false,
                'help' => 'Facultatif : un ou plusieurs comptes, séparés par des espaces. Ils verront toutes les photos et vidéos du diaporama.',
                'attr' => SlideshowShareType::accountAttributes($this->urls, '@nom @nom@serveur'),
                'constraints' => [new Assert\Length(max: 2000)],
            ])
            ->add('save', SubmitType::class, [
                // Bouton principal de la carte « Enregistrer », comme « Lancer le diaporama » dans « Visualiser ».
                'label' => '<svg class="i sm" aria-hidden="true"><use href="#i-check"/></svg>Enregistrer le diaporama',
                'label_html' => true,
                'attr' => ['class' => 'btn pri', 'data-slideshow-setup-target' => 'submit'],
            ])
            ->add('posts', HiddenType::class, [
                'required' => false,
                'attr' => ['data-slideshow-setup-target' => 'selection'],
                'constraints' => [new Assert\Regex('/^[1-9A-HJ-NP-Za-km-z,]*$/', message: 'La sélection n’est pas valide.'), new Assert\Length(max: self::MAX_POSTS * 24)],
            ])
            // Couverture du diaporama choisie dans la grille : identifiant public d'un média (vide : la première
            // publication retenue).
            ->add('cover', HiddenType::class, [
                'required' => false,
                'attr' => ['data-slideshow-setup-target' => 'cover'],
                'constraints' => [new Assert\Regex('/^[1-9A-HJ-NP-Za-km-z]{0,24}$/', message: 'La couverture choisie n’est pas valide.')],
            ])
            ->add('from', DateType::class, [
                'label' => 'Du',
                'required' => false,
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'attr' => ['data-slideshow-setup-target' => 'from', 'data-action' => 'slideshow-setup#filter'],
            ])
            ->add('to', DateType::class, [
                'label' => 'Au',
                'required' => false,
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'attr' => ['data-slideshow-setup-target' => 'to', 'data-action' => 'slideshow-setup#filter'],
            ])
            ->add('visibility', ChoiceType::class, [
                'label' => 'Visibilité',
                'expanded' => true,
                'multiple' => true,
                'choices' => array_keys($audiences),
                'choice_label' => static fn (string $value): string => $audiences[$value]['label'],
                'choice_attr' => static fn (string $value): array => ['title' => $audiences[$value]['description'], 'data-action' => 'slideshow-setup#filter', 'data-slideshow-setup-target' => 'visibility'],
            ])
            ->add('media', ChoiceType::class, [
                'label' => 'Médias',
                'expanded' => true,
                'choices' => ['Photos et vidéos' => SlideshowSettings::MEDIA_ALL, 'Photos' => SlideshowSettings::MEDIA_PHOTOS, 'Vidéos' => SlideshowSettings::MEDIA_VIDEOS],
                'choice_attr' => static fn (): array => ['data-action' => 'slideshow-setup#filter', 'data-slideshow-setup-target' => 'media'],
            ])
            ->add('order', ChoiceType::class, [
                'label' => 'Ordre',
                'choices' => ['Du plus ancien au plus récent' => SlideshowSettings::ORDER_OLDEST, 'Du plus récent au plus ancien' => SlideshowSettings::ORDER_NEWEST, 'Aléatoire' => SlideshowSettings::ORDER_RANDOM],
                'attr' => ['class' => 'inp'],
            ])
            ->add('framing', ChoiceType::class, [
                'label' => 'Cadrage',
                'expanded' => true,
                'choices' => ['Photo entière' => SlideshowSettings::FRAMING_FIT, 'Remplir l’écran' => SlideshowSettings::FRAMING_FILL],
            ])
            ->add('photoDuration', IntegerType::class, [
                'label' => 'Durée d’une photo (secondes)',
                'attr' => ['min' => SlideshowSettings::MIN_PHOTO_DURATION, 'max' => SlideshowSettings::MAX_PHOTO_DURATION, 'data-slideshow-setup-target' => 'duration', 'data-action' => 'slideshow-setup#estimate'],
                'constraints' => [new Assert\NotNull(), new Assert\Range(min: SlideshowSettings::MIN_PHOTO_DURATION, max: SlideshowSettings::MAX_PHOTO_DURATION)],
            ])
            ->add('allMedia', CheckboxType::class, [
                'label' => 'Tous les médias de chaque publication (sinon le premier seulement)',
                'required' => false,
                'attr' => ['data-slideshow-setup-target' => 'allMedia', 'data-action' => 'slideshow-setup#estimate'],
            ])
            ->add('captions', CheckboxType::class, [
                'label' => 'Afficher les légendes et les descriptions',
                'required' => false,
            ])
            ->add('postMusic', CheckboxType::class, [
                'label' => 'Jouer la musique ajoutée aux publications',
                'required' => false,
            ])
            ->add('loop', CheckboxType::class, [
                'label' => 'Recommencer à la fin (en boucle)',
                'required' => false,
            ])
            ->add('music', MusicChoiceType::class)
            // Réglages par défaut, sauf si le formulaire reçoit ceux du dernier lancement (SlideshowMemory).
            ->addEventListener(FormEvents::PRE_SET_DATA, static function (FormEvent $event) use ($audiences): void {
                if (null === $event->getData()) {
                    $event->setData([
                        'visibility' => array_keys($audiences),
                        'media' => SlideshowSettings::MEDIA_ALL,
                        'order' => SlideshowSettings::ORDER_OLDEST,
                        'framing' => SlideshowSettings::FRAMING_FIT,
                        'photoDuration' => SlideshowSettings::DEFAULT_PHOTO_DURATION,
                        'allMedia' => true,
                        'captions' => true,
                        'postMusic' => true,
                        'loop' => false,
                    ]);
                }
            });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['csrf_token_id' => 'slideshow', 'groups' => []]);
        $resolver->setAllowedTypes('groups', AudienceGroup::class.'[]');
    }

    /**
     * Choix du filtre de visibilité, dans l'ordre des visibilités : « Groupes » est remplacé par un choix par groupe
     * du compte (« Groupe : Amis »…), et disparaît s'il n'en a aucun.
     *
     * @param list<AudienceGroup> $groups
     *
     * @return array<string, array{label: string, description: string}>
     */
    private function audiences(array $groups): array
    {
        $audiences = [];
        foreach (Visibility::cases() as $visibility) {
            if (Visibility::Groups !== $visibility) {
                $audiences[$visibility->value] = ['label' => $visibility->label(), 'description' => $visibility->description()];
                continue;
            }
            foreach ($groups as $group) {
                $audiences[SlideshowSettings::GROUP_PREFIX.$group->getPublicId()] = [
                    'label' => \sprintf('Groupe : %s', $group->getName()),
                    'description' => \sprintf('Visible par les membres du groupe « %s », sur cette instance seulement', $group->getName()),
                ];
            }
        }

        return $audiences;
    }
}
