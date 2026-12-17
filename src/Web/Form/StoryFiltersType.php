<?php

declare(strict_types=1);

namespace App\Web\Form;

use App\Core\Domain\Story\Story;
use App\Core\Domain\Story\StoryFilter;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Filtre de chaque story, choisi dans l'éditeur : champ caché, valeurs séparées par des virgules dans l'ordre des
 * médias (« warm,original,mono »). Donne une liste de StoryFilter.
 *
 * @extends AbstractType<list<StoryFilter>>
 */
final class StoryFiltersType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addModelTransformer(new CallbackTransformer(
            static fn (?array $filters): string => implode(',', array_map(static fn (mixed $f): string => $f instanceof StoryFilter ? $f->value : '', $filters ?? [])),
            static function (?string $value): array {
                if (null === $value || '' === trim($value)) {
                    return [];
                }
                $parts = explode(',', $value);
                if (\count($parts) > Story::MAX_PER_UPLOAD) {
                    throw new TransformationFailedException('Filtres illisibles.');
                }

                return array_map(static fn (string $part): StoryFilter => StoryFilter::tryFrom(trim($part)) ?? throw new TransformationFailedException('Filtre inconnu.'), $parts);
            },
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['required' => false, 'invalid_message' => 'Les filtres des stories sont illisibles : réessayez.']);
    }

    public function getParent(): string
    {
        return HiddenType::class;
    }
}
