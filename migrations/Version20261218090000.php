<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Langue de l'interface choisie par chaque compte (français ou anglais ; vide : celle du navigateur). Écrite avec
 * l'API Schema pour rester portable entre SQLite et MySQL / MariaDB.
 */
final class Version20261218090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Langue de l’interface des comptes';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('accounts')->addColumn('language', Types::STRING, ['length' => 5, 'notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('accounts')->dropColumn('language');
    }
}
