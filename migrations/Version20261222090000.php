<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Publications épinglées en tête du profil (date d'épinglage). Écrite avec l'API Schema pour rester portable entre
 * SQLite et MySQL / MariaDB.
 */
final class Version20261222090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Publications épinglées en tête du profil';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('posts')->addColumn('pinned_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('posts')->dropColumn('pinned_at');
    }
}
