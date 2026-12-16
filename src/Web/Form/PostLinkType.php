<?php

declare(strict_types=1);

namespace App\Web\Form;

use App\Core\Domain\Post\PostLink;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Nouveau lien de partage d'une publication : durée de validité, parmi celles proposées (PostLink::DURATIONS).
 *
 * @extends AbstractType<array{days: int}>
 */
final class PostLinkType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $choices = [];
        foreach (PostLink::DURATIONS as $days) {
            $choices[1 === $days ? '1 jour' : \sprintf('%d jours', $days)] = $days;
        }
        $builder->add('days', ChoiceType::class, [
            'label' => 'Valable',
            'choices' => $choices,
            'data' => PostLink::DEFAULT_DURATION,
            'constraints' => [new Assert\NotNull(message: 'Choisissez la durée du lien.'), new Assert\Choice(choices: PostLink::DURATIONS)],
        ]);
    }
}
