<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Liens secrets vers une publication, avec expiration, pour la montrer à des personnes sans compte. Écrite avec l'API
 * Schema pour rester portable entre SQLite et MySQL / MariaDB.
 */
final class Version20261216100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Liens de partage de publication';
    }

    public function up(Schema $schema): void
    {
        $links = $schema->createTable('post_links');
        $links->addColumn('id', 'uuid');
        $links->setPrimaryKey(['id']);
        $links->addColumn('post_id', 'uuid');
        $links->addColumn('access_key', Types::STRING, ['length' => 32]);
        $links->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $links->addColumn('expires_at', Types::DATETIME_IMMUTABLE);
        $links->addColumn('views', Types::INTEGER);
        $links->addColumn('last_viewed_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $links->addIndex(['post_id'], 'IDX_46992DF74B89032C');
        $links->addIndex(['post_id', 'expires_at'], 'idx_post_links_post_expires');
        $links->addIndex(['expires_at'], 'idx_post_links_expires');
        $links->addUniqueIndex(['access_key'], 'uniq_post_links_key');
        $links->addForeignKeyConstraint('posts', ['post_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_46992DF74B89032C');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('post_links');
    }
}
