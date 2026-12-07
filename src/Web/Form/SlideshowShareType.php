<?php

declare(strict_types=1);

namespace App\Web\Form;

use App\Core\Domain\Slideshow\Slideshow;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Partage de diaporamas : adresses des comptes, d'ici (@nom) ou du fédivers (@nom@serveur), séparées par des espaces
 * ou des virgules. Avec l'option « slideshows » (écran Diaporamas), les diaporamas à partager se cochent dans la liste.
 *
 * @extends AbstractType<array{account: string, slideshows?: list<Slideshow>}>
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
            'label' => 'Comptes',
            'help' => 'Un ou plusieurs comptes, séparés par des espaces.',
            'attr' => self::accountAttributes($this->urls),
            'constraints' => [new Assert\NotBlank(message: 'Indiquez le compte avec qui partager le diaporama.'), new Assert\Length(max: 2000)],
        ]);
        if (null !== $options['slideshows']) {
            $builder->add('slideshows', ChoiceType::class, [
                'label' => 'Diaporamas',
                'expanded' => true,
                'multiple' => true,
                'choices' => $options['slideshows'],
                'choice_value' => static fn (?Slideshow $slideshow): string => $slideshow?->getPublicId() ?? '',
                'choice_label' => static fn (Slideshow $slideshow): string => $slideshow->getTitle(),
                'constraints' => [new Assert\Count(min: 1, minMessage: 'Cochez au moins un diaporama à partager.')],
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['slideshows' => null]);
        $resolver->setAllowedTypes('slideshows', ['null', Slideshow::class.'[]']);
    }

    /**
     * Suggestions de comptes (d'ici et du fédivers) dès « @ », comme pour les mentions, sans Instagram.
     *
     * @return array<string, string>
     */
    public static function accountAttributes(UrlGeneratorInterface $urls, string $placeholder = '@nom ou @nom@serveur'): array
    {
        return ['placeholder' => $placeholder, 'autocomplete' => 'off', 'autocapitalize' => 'none', 'spellcheck' => 'false', 'data-controller' => 'mention', 'data-mention-instagram-value' => 'false', 'data-mention-url-value' => $urls->generate('app_mention_suggestions')];
    }
}
