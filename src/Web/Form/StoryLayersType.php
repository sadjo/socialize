<?php

declare(strict_types=1);

namespace App\Web\Form;

use App\Core\Domain\Story\Story;
use App\Core\Domain\Story\StoryLayers;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Textes posés par l'éditeur de stories : champ caché en JSON, une liste de calques par story, dans l'ordre des
 * médias. Donne une liste de StoryLayers.
 *
 * @extends AbstractType<list<StoryLayers>>
 */
final class StoryLayersType extends AbstractType
{
    private const int MAX_BYTES = 200_000;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addModelTransformer(new CallbackTransformer(
            static fn (?array $layers): string => json_encode(array_map(static fn (mixed $l): array => $l instanceof StoryLayers ? $l->toArray() : [], $layers ?? []), \JSON_THROW_ON_ERROR),
            static function (?string $json): array {
                if (null === $json || '' === trim($json)) {
                    return [];
                }
                if (\strlen($json) > self::MAX_BYTES) {
                    throw new TransformationFailedException('Textes trop longs.');
                }
                try {
                    $data = json_decode($json, true, 8, \JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    throw new TransformationFailedException('Textes illisibles.', $e->getCode(), previous: $e);
                }
                if (!\is_array($data) || \count($data) > Story::MAX_PER_UPLOAD) {
                    throw new TransformationFailedException('Textes illisibles.');
                }
                $layers = [];
                foreach (array_values($data) as $story) {
                    try {
                        $layers[] = \is_array($story) ? StoryLayers::fromArray($story) : StoryLayers::none();
                    } catch (\DomainException $e) {
                        throw new TransformationFailedException($e->getMessage(), previous: $e, invalidMessage: $e->getMessage());
                    }
                }

                return $layers;
            },
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['required' => false, 'invalid_message' => 'Les textes des stories sont illisibles : réessayez.']);
    }

    public function getParent(): string
    {
        return HiddenType::class;
    }
}
