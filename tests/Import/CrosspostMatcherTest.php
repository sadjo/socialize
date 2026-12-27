<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Import\Instagram\Application\CrosspostDuplicates;
use App\Import\Instagram\Application\CrosspostMatcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Règles de rapprochement d'un élément d'archive avec une publication existante.
 */
final class CrosspostMatcherTest extends TestCase
{
    private const int AT = 1_600_000_000;

    public function testSameCaptionCloseInTimeMatchesTheNearestPostOnlyOnce(): void
    {
        $far = Uuid::v7();
        $near = Uuid::v7();
        $matcher = $this->matcher([
            [$far, 'Été à Biarritz', self::AT - 3 * 3600, 1],
            [$near, 'Été à Biarritz', self::AT + 60, 1],
        ]);

        self::assertTrue($near->equals($matcher->find('  ÉTÉ   à Biarritz !', self::AT, 1, false)['id'] ?? null), 'Casse, espaces et ponctuation des bords ignorés ; la plus proche l’emporte.');
        self::assertTrue($far->equals($matcher->find('Été à Biarritz', self::AT, 1, false)['id'] ?? null), 'Une publication existante ne sert qu’une fois.');
        self::assertNull($matcher->find('Été à Biarritz', self::AT, 1, false));
    }

    public function testTheTimeWindowDependsOnTheCrosspostMark(): void
    {
        $matcher = $this->matcher([[Uuid::v7(), 'Vacances', self::AT + 12 * 3600, 1]]);

        self::assertNull($matcher->find('Vacances', self::AT, 1, false), 'Douze heures d’écart : trop loin sans indication de partage.');
        self::assertNotNull($matcher->find('Vacances', self::AT, 1, true), 'Partage signalé par l’archive : jusqu’à 24 heures.');
    }

    public function testALongCaptionIsRecognisedByItsBeginning(): void
    {
        $matcher = $this->matcher([[Uuid::v7(), 'Une longue journée au bord de la mer', self::AT, 2]]);

        self::assertNotNull($matcher->find('Une longue journée au bord de la mer #été #plage', self::AT + 30, 2, false));
        self::assertNull($this->matcher([[Uuid::v7(), 'Mer', self::AT, 1]])->find('Mer et montagne', self::AT, 1, false), 'Légende trop courte pour la reconnaître à son début.');
    }

    public function testUncaptionedPostsNeedTheSameMediaCountWithinMinutes(): void
    {
        $matcher = $this->matcher([[Uuid::v7(), '', self::AT, 3]]);

        self::assertNull($matcher->find('', self::AT + 60, 2, false), 'Nombre de médias différent.');
        self::assertNull($matcher->find('', self::AT + 3600, 3, false), 'Une heure d’écart : trop loin sans légende.');
        self::assertNotNull($matcher->find('', self::AT + 60, 3, false));
        self::assertNull($this->matcher([[Uuid::v7(), 'Neige', self::AT, 1]])->find('', self::AT, 1, false), 'Une légende d’un côté seulement : pas la même publication.');
    }

    /**
     * @param list<array{0: Uuid, 1: string, 2: int, 3: int}> $posts
     */
    private function matcher(array $posts): CrosspostMatcher
    {
        $candidates = array_map(static fn (array $p): array => ['id' => $p[0], 'caption' => CrosspostDuplicates::normalize($p[1]), 'at' => $p[2], 'media' => $p[3]], $posts);
        usort($candidates, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return new CrosspostMatcher($candidates);
    }
}
