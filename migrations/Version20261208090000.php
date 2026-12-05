<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Son propre d'une vidéo (le diaporama efface sa musique pendant une vidéo qui en a). Null : inconnu, rempli pour les
 * vidéos déjà publiées par app:media:detect-audio. Écrite avec l'API Schema pour rester portable entre SQLite et
 * MySQL / MariaDB.
 */
final class Version20261208090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Son propre des vidéos';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('media_attachments')->addColumn('has_audio', Types::BOOLEAN, ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('media_attachments')->dropColumn('has_audio');
    }
}
