<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Volume du son d'origine d'une story vidéo sous sa musique. Écrite avec l'API Schema pour rester portable entre
 * SQLite et MySQL / MariaDB.
 */
final class Version20261217100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Son d’origine des stories vidéo sous la musique';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('stories')->addColumn('video_volume', Types::SMALLINT, ['default' => 0]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('stories')->dropColumn('video_volume');
    }
}
