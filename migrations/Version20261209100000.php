<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Notification sur les appareils d'un diaporama partagé (activée par défaut). Écrite avec l'API Schema pour rester
 * portable entre SQLite et MySQL / MariaDB.
 */
final class Version20261209100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Notification push des diaporamas partagés';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('notification_preferences')->addColumn('slideshows', Types::BOOLEAN, ['default' => true]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('notification_preferences')->dropColumn('slideshows');
    }
}
