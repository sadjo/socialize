<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Diaporamas enregistrés, leurs partages avec des comptes d'ici ou du fédivers, et la notification d'un diaporama
 * partagé. Écrite avec l'API Schema pour rester portable entre SQLite et MySQL / MariaDB.
 */
final class Version20261209090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Diaporamas enregistrés et partagés';
    }

    public function up(Schema $schema): void
    {
        $slideshows = $schema->createTable('slideshows');
        $slideshows->addColumn('id', 'uuid');
        $slideshows->setPrimaryKey(['id']);
        $slideshows->addColumn('owner_id', 'uuid');
        $slideshows->addColumn('title', Types::STRING, ['length' => 100]);
        $slideshows->addColumn('settings', Types::JSON);
        $slideshows->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $slideshows->addColumn('updated_at', Types::DATETIME_IMMUTABLE);
        $slideshows->addIndex(['owner_id'], 'idx_slideshows_owner');
        $slideshows->addForeignKeyConstraint('accounts', ['owner_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_6DE6F8B7E3C61F9');

        $shares = $schema->createTable('slideshow_shares');
        $shares->addColumn('id', 'uuid');
        $shares->setPrimaryKey(['id']);
        $shares->addColumn('slideshow_id', 'uuid');
        $shares->addColumn('recipient_id', 'uuid');
        $shares->addColumn('access_key', Types::STRING, ['length' => 32]);
        $shares->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $shares->addIndex(['slideshow_id'], 'IDX_3551940B8B14E343');
        $shares->addIndex(['recipient_id'], 'idx_slideshow_shares_recipient');
        $shares->addUniqueIndex(['slideshow_id', 'recipient_id'], 'uniq_slideshow_shares_recipient');
        $shares->addUniqueIndex(['access_key'], 'uniq_slideshow_shares_key');
        $shares->addForeignKeyConstraint('slideshows', ['slideshow_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_3551940B8B14E343');
        $shares->addForeignKeyConstraint('accounts', ['recipient_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_3551940BE92F8F78');

        $notifications = $schema->getTable('notifications');
        $notifications->addColumn('slideshow_id', 'uuid', ['notnull' => false]);
        $notifications->addIndex(['slideshow_id'], 'IDX_6000B0D38B14E343');
        $notifications->addForeignKeyConstraint('slideshows', ['slideshow_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_6000B0D38B14E343');
    }

    public function down(Schema $schema): void
    {
        $notifications = $schema->getTable('notifications');
        $notifications->removeForeignKey('FK_6000B0D38B14E343');
        $notifications->dropIndex('IDX_6000B0D38B14E343');
        $notifications->dropColumn('slideshow_id');
        $schema->dropTable('slideshow_shares');
        $schema->dropTable('slideshows');
    }
}
