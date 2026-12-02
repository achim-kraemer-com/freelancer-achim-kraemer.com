<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Anzeigename des Benutzers für die Begrüßung auf dem Dashboard. Leer heißt:
 * es erscheint der Teil der E-Mail-Adresse vor dem @.
 */
final class Version20261202194335 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Anzeigename für Benutzer';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` ADD display_name VARCHAR(120) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` DROP display_name');
    }
}
