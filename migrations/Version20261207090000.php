<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Notification sur les appareils des mentions, dans une légende ou un commentaire (activée par défaut). Écrite avec
 * l'API Schema pour rester portable entre SQLite et MySQL / MariaDB.
 */
final class Version20261207090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Notification push des mentions';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('notification_preferences')->addColumn('mentions', Types::BOOLEAN, ['default' => true]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('notification_preferences')->dropColumn('mentions');
    }
}
