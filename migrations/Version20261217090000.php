<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Textes posés sur une story dans l'éditeur (police, fond, couleur, position), en JSON. Écrite avec l'API Schema pour
 * rester portable entre SQLite et MySQL / MariaDB.
 */
final class Version20261217090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Textes stylés des stories';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('stories')->addColumn('layers', Types::JSON, ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('stories')->dropColumn('layers');
    }
}
