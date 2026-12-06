<?php

declare(strict_types=1);

namespace App\Web\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Partage d'un diaporama : adresse du compte, d'ici (@nom) ou du fédivers (@nom@serveur).
 *
 * @extends AbstractType<array{account: string}>
 */
final class SlideshowShareType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('account', TextType::class, [
            'label' => 'Compte',
            'attr' => ['placeholder' => '@nom ou @nom@serveur', 'list' => 'slideshow-share-suggestions', 'autocomplete' => 'off', 'autocapitalize' => 'none', 'spellcheck' => 'false'],
            'constraints' => [new Assert\NotBlank(message: 'Indiquez le compte avec qui partager le diaporama.'), new Assert\Length(max: 300)],
        ]);
    }
}
