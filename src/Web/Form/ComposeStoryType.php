<?php

declare(strict_types=1);

namespace App\Web\Form;

use App\Core\Domain\Post\Visibility;
use App\Core\Domain\Story\Highlight;
use App\Core\Domain\Story\Story;
use App\Media\Application\MediaRules;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class ComposeStoryType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<Highlight> $highlights */
        $highlights = $options['highlights'];
        $choices = ['Ne pas mettre à la une' => ''];
        foreach ($highlights as $highlight) {
            $choices[$highlight->getTitle()] = $highlight->getPublicId();
        }

        $builder
            // Ordre des médias : « n-<i> » pour le i-ème fichier de l'appareil, « i-<id> » pour un média Immich, « s-<espace>-<id> » pour Synology Photos.
            ->add('order', HiddenType::class, [
                'required' => false,
                'attr' => ['data-compose-target' => 'order'],
                'constraints' => [new Assert\Length(max: 2000)],
            ])
            ->add('media', FileType::class, [
                'label' => 'Photos et vidéos',
                'multiple' => true,
                'required' => false,
                // Champ masqué : on clique sur la zone de dépôt, qui est son label.
                'attr' => ['accept' => implode(',', MediaRules::acceptedMimeTypes()), 'data-compose-target' => 'input', 'class' => 'sr-only'],
                'help' => \sprintf('Chaque fichier devient une story, dans l’ordre choisi (%d au plus).', Story::MAX_PER_UPLOAD),
                'constraints' => [
                    new Assert\Count(max: Story::MAX_PER_UPLOAD, maxMessage: 'Vous pouvez publier {{ limit }} stories à la fois au plus.'),
                    new Assert\All([new Assert\File(maxSize: MediaRules::MAX_VIDEO_SIZE, mimeTypes: MediaRules::acceptedMimeTypes(), mimeTypesMessage: 'Ce format n’est pas accepté.')]),
                ],
            ])
            // Textes posés sur chaque story par l'éditeur (story-editor), en JSON.
            ->add('layers', StoryLayersType::class, ['attr' => ['data-story-editor-target' => 'field']])
            ->add('filters', StoryFiltersType::class, ['attr' => ['data-story-editor-target' => 'filters']])
            // Les mêmes textes rastérisés par le navigateur (PNG 1080×1920, « overlay-<position>.png »), pour le rendu
            // de la story à partager (textes et musique incrustés).
            ->add('overlays', FileType::class, [
                'multiple' => true,
                'required' => false,
                'label' => false,
                'attr' => ['accept' => 'image/png', 'hidden' => true, 'data-story-editor-target' => 'overlays'],
                'constraints' => [
                    new Assert\Count(max: Story::MAX_PER_UPLOAD),
                    new Assert\All([new Assert\File(maxSize: '8M', mimeTypes: ['image/png'])]),
                ],
            ])
            ->add('audience', ChoiceType::class, [
                'label' => 'Visible par',
                'expanded' => true,
                'choices' => ['Tout le monde' => Visibility::Public->value, 'Mes abonnés' => Visibility::Followers->value, 'Mes groupes' => Visibility::Groups->value],
                'data' => Visibility::Public->value,
            ])
            ->add('highlight', ChoiceType::class, [
                'label' => 'Mettre à la une',
                'required' => false,
                'choices' => $choices + ['Nouvelle story à la une…' => '__new__'],
                'placeholder' => false,
            ])
            ->add('highlightTitle', TextType::class, [
                'label' => 'Titre de la nouvelle story à la une',
                'required' => false,
                'attr' => ['maxlength' => Highlight::MAX_TITLE_LENGTH, 'placeholder' => 'Montagne'],
                'constraints' => [new Assert\Length(max: Highlight::MAX_TITLE_LENGTH)],
            ])
            ->add('music', MusicChoiceType::class)
            ->add('videoVolume', ChoiceType::class, [
                'label' => 'Son des vidéos sous la musique',
                'expanded' => true,
                'choices' => ['Coupé' => 0, 'En fond' => 30, 'Plein' => 100],
                'data' => 0,
                'help' => 'Pour une story vidéo avec une musique.',
            ]);
        /** @var list<\App\Core\Domain\Social\AudienceGroup> $groups */
        $groups = $options['groups'];
        AudienceGroupChoiceType::addTo($builder, 'audience', $groups);
        /** @var ?\App\Crosspost\Meta\Domain\InstagramConnection $instagram */
        $instagram = $options['instagram'];
        CrosspostField::addTo($builder, $instagram, story: true);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['highlights' => [], 'groups' => []]);
        $resolver->setAllowedTypes('highlights', 'array');
        $resolver->setAllowedTypes('groups', 'array');
        CrosspostField::configure($resolver);
    }
}
