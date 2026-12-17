<?php

declare(strict_types=1);

namespace App\Tests\Core\Story;

use App\Core\Domain\Account\Account;
use App\Core\Domain\Story\Story;
use App\Core\Domain\Story\StoryFont;
use App\Core\Domain\Story\StoryLayers;
use App\Core\Domain\Story\StoryText;
use App\Core\Domain\Story\TextBackground;
use PHPUnit\Framework\TestCase;

final class StoryLayersTest extends TestCase
{
    public function testTextsAreCleanedAndKeptInsideTheFrame(): void
    {
        $text = StoryText::create("  Bonjour\r\n\r\n\r\n\tle   monde 👨‍👩‍👧\u{0007} ", StoryFont::Handwriting, '#ABCDEF', TextBackground::Outline, x: -0.2, y: 1.5, size: 0.001, rotation: -190);

        self::assertNotNull($text);
        self::assertSame("Bonjour\n\n le monde 👨‍👩‍👧", $text->content, 'Lignes gardées, espaces et caractères de contrôle retirés, emoji composé intact.');
        self::assertSame('#abcdef', $text->color);
        self::assertSame([0.0, 1.0, StoryText::MIN_SIZE, 170.0], [$text->x, $text->y, $text->size, $text->rotation]);
        self::assertNull(StoryText::create(" \n "), 'Un texte vide n’est pas un calque.');
        self::assertSame('#ffffff', StoryText::fromArray(['content' => 'a', 'color' => 'red'])?->color, 'Couleur invalide : blanc.');
        self::assertSame(StoryText::MAX_LENGTH, mb_strlen((string) StoryText::create(str_repeat('é', 300))?->content));
    }

    public function testLayersRoundTripAndLimit(): void
    {
        $layers = StoryLayers::fromArray([
            ['type' => 'text', 'content' => 'Un', 'font' => 'serif', 'background' => 'translucent'],
            ['type' => 'sticker', 'content' => 'inconnu'],
            'pas un calque',
            ['content' => 'Deux'],
        ]);

        self::assertSame("Un\nDeux", $layers->plainText());
        self::assertEquals($layers, StoryLayers::fromArray($layers->toArray()));

        $this->expectException(\DomainException::class);
        StoryLayers::fromArray(array_fill(0, StoryLayers::MAX + 1, ['content' => 'x']));
    }

    public function testDecoratingAStoryReplacesItsPlainText(): void
    {
        $story = new Story($this->createStub(Account::class), new \DateTimeImmutable(), 'Ancien texte');
        $story->decorate(StoryLayers::fromArray([['content' => str_repeat('a', 150)], ['content' => str_repeat('b', 150)]]));

        self::assertSame(Story::MAX_TEXT_LENGTH, mb_strlen((string) $story->getText()));
        self::assertCount(2, $story->getLayers()->texts);

        $story->decorate(StoryLayers::none());
        self::assertNull($story->getText());
        self::assertTrue($story->getLayers()->isEmpty());
    }
}
