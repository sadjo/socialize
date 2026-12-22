<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Thème du profil public de chaque compte, vu par les visiteurs non connectés (« auto » : celui de leur appareil).
 * Écrite avec l'API Schema pour rester portable entre SQLite et MySQL / MariaDB.
 */
final class Version20261222100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Thème du profil public des comptes';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('accounts')->addColumn('public_theme', Types::STRING, ['length' => 16, 'default' => 'auto']);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('accounts')->dropColumn('public_theme');
    }
}
