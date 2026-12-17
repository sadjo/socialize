<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Filtre de couleur des stories. Écrite avec l'API Schema pour rester portable entre SQLite et MySQL / MariaDB.
 */
final class Version20261217110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Filtre des stories';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('stories')->addColumn('filter', Types::STRING, ['length' => 20, 'default' => 'original']);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('stories')->dropColumn('filter');
    }
}
