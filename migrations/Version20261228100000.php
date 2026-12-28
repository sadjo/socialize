<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Regroupement, à l'étape 3 d'un import, des publications d'un même jour en un carrousel : chaque membre désigne la
 * publication de tête, qui porte la légende choisie.
 * Écrite avec l'API Schema pour rester portable entre SQLite et MySQL / MariaDB.
 */
final class Version20261228100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Import : regroupement des publications du même jour';
    }

    public function up(Schema $schema): void
    {
        $items = $schema->getTable('instagram_import_items');
        $items->addColumn('group_lead', 'uuid', ['notnull' => false]);
        $items->addColumn('group_caption', Types::TEXT, ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $items = $schema->getTable('instagram_import_items');
        $items->dropColumn('group_lead');
        $items->dropColumn('group_caption');
    }
}
