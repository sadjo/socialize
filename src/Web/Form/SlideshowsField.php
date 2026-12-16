<?php

declare(strict_types=1);

namespace App\Web\Form;

use App\Core\Domain\Slideshow\Slideshow;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Cases « Diaporamas » des écrans de création et de modification d'une publication : les diaporamas du compte où
 * la publication figure (PostSlideshows). Pas de champ sans diaporama, ni pour une publication texte.
 */
final class SlideshowsField
{
    public const string NAME = 'slideshows';

    /**
     * @template TData
     *
     * @param FormBuilderInterface<TData> $builder
     * @param list<Slideshow>             $slideshows diaporamas du compte
     * @param list<Slideshow>             $checked    diaporamas qui contiennent déjà la publication
     */
    public static function addTo(FormBuilderInterface $builder, array $slideshows, array $checked = []): void
    {
        if ([] === $slideshows) {
            return;
        }
        $builder->add(self::NAME, ChoiceType::class, [
            'label' => 'Diaporamas',
            'help' => 'La publication figure dans les diaporamas cochés ; décochez pour l’en retirer.',
            'choices' => $slideshows,
            'choice_value' => static fn (?Slideshow $slideshow): string => $slideshow?->getPublicId() ?? '',
            'choice_label' => static fn (Slideshow $slideshow): string => $slideshow->getTitle(),
            'multiple' => true,
            'expanded' => true,
            'required' => false,
            'mapped' => false,
            'data' => $checked,
        ]);
    }

    /**
     * Diaporamas cochés à l'envoi.
     *
     * @template TData
     *
     * @param FormInterface<TData> $form
     *
     * @return list<Slideshow>
     */
    public static function chosen(FormInterface $form): array
    {
        $data = $form->get(self::NAME)->getData();

        return array_values(array_filter(\is_array($data) ? $data : [], static fn (mixed $slideshow): bool => $slideshow instanceof Slideshow));
    }

    public static function configure(OptionsResolver $resolver): void
    {
        // Diaporamas du compte, et ceux qui contiennent déjà la publication (modification).
        $resolver->setDefaults(['slideshows' => [], 'slideshows_checked' => []]);
        $resolver->setAllowedTypes('slideshows', 'array');
        $resolver->setAllowedTypes('slideshows_checked', 'array');
    }
}
