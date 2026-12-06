<?php

declare(strict_types=1);

namespace App\Web\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Partage d'un diaporama : adresse du compte, d'ici (@nom) ou du fédivers (@nom@serveur).
 *
 * @extends AbstractType<array{account: string}>
 */
final class SlideshowShareType extends AbstractType
{
    public function __construct(
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('account', TextType::class, [
            'label' => 'Compte',
            // Suggestions de comptes (d'ici et du fédivers) dès « @ », comme pour les mentions, sans Instagram.
            'attr' => ['placeholder' => '@nom ou @nom@serveur', 'autocomplete' => 'off', 'autocapitalize' => 'none', 'spellcheck' => 'false', 'data-controller' => 'mention', 'data-mention-instagram-value' => 'false', 'data-mention-url-value' => $this->urls->generate('app_mention_suggestions')],
            'constraints' => [new Assert\NotBlank(message: 'Indiquez le compte avec qui partager le diaporama.'), new Assert\Length(max: 300)],
        ]);
    }
}
