<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Import d'une archive Facebook : réseau d'origine de chaque import (les imports existants viennent d'Instagram),
 * et publications de l'archive qui semblent déjà présentes sur le compte (repost entre Instagram et Facebook).
 * Écrite avec l'API Schema pour rester portable entre SQLite et MySQL / MariaDB.
 */
final class Version20261227120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Import Facebook : source des imports, doublons probables';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('instagram_imports')->addColumn('source', Types::STRING, ['length' => 20, 'default' => 'instagram']);
        $items = $schema->getTable('instagram_import_items');
        $items->addColumn('probable_duplicate', Types::BOOLEAN, ['default' => false]);
        $items->addColumn('duplicate_of', 'uuid', ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('instagram_imports')->dropColumn('source');
        $items = $schema->getTable('instagram_import_items');
        $items->dropColumn('probable_duplicate');
        $items->dropColumn('duplicate_of');
    }
}
