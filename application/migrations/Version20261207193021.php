<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * OAuth für den MCP-Zugang: angemeldete Programme (etwa Claude als
 * Konnektor) und die Freigaben, die Admins ihnen erteilt haben.
 */
final class Version20261207193021 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'OAuth: Programme und Freigaben für den MCP-Zugang';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE oauth_client (id INT AUTO_INCREMENT NOT NULL, client_id VARCHAR(64) NOT NULL, secret_hash VARCHAR(64) DEFAULT NULL, name VARCHAR(120) NOT NULL, redirect_uris JSON NOT NULL, created_at DATETIME NOT NULL, UNIQUE INDEX UNIQ_AD73274D19EB6921 (client_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE oauth_grant (id INT AUTO_INCREMENT NOT NULL, code_hash VARCHAR(64) DEFAULT NULL, code_expires_at DATETIME DEFAULT NULL, redirect_uri VARCHAR(500) NOT NULL, code_challenge VARCHAR(128) NOT NULL, access_hash VARCHAR(64) DEFAULT NULL, access_expires_at DATETIME DEFAULT NULL, refresh_hash VARCHAR(64) DEFAULT NULL, refresh_expires_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, last_used_at DATETIME DEFAULT NULL, user_id INT NOT NULL, client_id INT NOT NULL, UNIQUE INDEX UNIQ_4E068C5DE7530879 (code_hash), UNIQUE INDEX UNIQ_4E068C5D276104BE (access_hash), UNIQUE INDEX UNIQ_4E068C5D7B1870FA (refresh_hash), INDEX IDX_4E068C5DA76ED395 (user_id), INDEX IDX_4E068C5D19EB6921 (client_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE oauth_grant ADD CONSTRAINT FK_4E068C5DA76ED395 FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE oauth_grant ADD CONSTRAINT FK_4E068C5D19EB6921 FOREIGN KEY (client_id) REFERENCES oauth_client (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE oauth_grant DROP FOREIGN KEY FK_4E068C5DA76ED395');
        $this->addSql('ALTER TABLE oauth_grant DROP FOREIGN KEY FK_4E068C5D19EB6921');
        $this->addSql('DROP TABLE oauth_client');
        $this->addSql('DROP TABLE oauth_grant');
    }
}
