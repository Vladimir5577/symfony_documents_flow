<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261228071521 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE rest_bastion_campaign (completed_level SMALLINT DEFAULT 0 NOT NULL, stars JSONB NOT NULL, updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, user_id INT NOT NULL, PRIMARY KEY (user_id))');
        $this->addSql('CREATE TABLE rest_bastion_match (code VARCHAR(8) NOT NULL, mode VARCHAR(16) NOT NULL, topology VARCHAR(16) NOT NULL, arrangement VARCHAR(16) NOT NULL, biome_id VARCHAR(32) NOT NULL, campaign_level SMALLINT DEFAULT NULL, status VARCHAR(16) NOT NULL, seed BIGINT NOT NULL, slots JSONB NOT NULL, state JSONB NOT NULL, version INT NOT NULL, updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, host_id INT NOT NULL, PRIMARY KEY (code))');
        $this->addSql('CREATE INDEX IDX_1E428431FB8D185 ON rest_bastion_match (host_id)');
        $this->addSql('CREATE INDEX rest_bastion_match_queue_idx ON rest_bastion_match (mode, status, updated_at)');
        $this->addSql('CREATE INDEX rest_bastion_match_host_idx ON rest_bastion_match (host_id, updated_at)');
        $this->addSql('ALTER TABLE rest_bastion_campaign ADD CONSTRAINT FK_DB0CC068A76ED395 FOREIGN KEY (user_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE rest_bastion_match ADD CONSTRAINT FK_1E428431FB8D185 FOREIGN KEY (host_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE rest_bastion_campaign DROP CONSTRAINT FK_DB0CC068A76ED395');
        $this->addSql('ALTER TABLE rest_bastion_match DROP CONSTRAINT FK_1E428431FB8D185');
        $this->addSql('DROP TABLE rest_bastion_campaign');
        $this->addSql('DROP TABLE rest_bastion_match');
    }
}
