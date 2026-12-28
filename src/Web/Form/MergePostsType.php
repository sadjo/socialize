<?php

declare(strict_types=1);

namespace App\Web\Form;

use App\Core\Domain\Post\Post;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Regroupement de publications du même jour en un carrousel (publications déjà parues, ou à l'étape 3 d'un import) :
 * celles à réunir, et la légende, composée à partir des leurs puis modifiable.
 *
 * @extends AbstractType<array{posts: list<string>, caption: ?string}>
 */
final class MergePostsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<string> $ids */
        $ids = $options['ids'];
        $builder
            ->add('posts', ChoiceType::class, [
                'label' => 'Publications à regrouper',
                'choices' => array_combine($ids, $ids),
                'multiple' => true,
                'expanded' => true,
                'constraints' => [new Assert\Count(min: 2, minMessage: 'Choisissez au moins deux publications à regrouper.')],
            ])
            ->add('caption', TextareaType::class, [
                'label' => 'Légende du carrousel',
                'help' => 'Cochez les légendes à garder : elles sont mises bout à bout, séparées par une ligne vide. Vous pouvez ensuite modifier le texte.',
                'required' => false,
                'attr' => ['rows' => 8, 'data-merge-captions-target' => 'caption'],
                'constraints' => [new Assert\Length(max: Post::MAX_CAPTION_LENGTH)],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        // Identifiants publics des publications (ou éléments d'import) proposées.
        $resolver->setRequired('ids');
        $resolver->setAllowedTypes('ids', 'array');
    }
}
