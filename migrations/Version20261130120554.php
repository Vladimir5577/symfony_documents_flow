<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130120554 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE rest_block_blast_campaign (completed_level SMALLINT NOT NULL, user_id INT NOT NULL, PRIMARY KEY (user_id))');
        $this->addSql('CREATE TABLE rest_narde_match (code VARCHAR(8) NOT NULL, mode VARCHAR(10) NOT NULL, status VARCHAR(10) NOT NULL, state JSONB NOT NULL, version INT NOT NULL, updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL, host_id INT NOT NULL, guest_id INT DEFAULT NULL, PRIMARY KEY (code))');
        $this->addSql('CREATE INDEX IDX_49341FAC1FB8D185 ON rest_narde_match (host_id)');
        $this->addSql('CREATE INDEX IDX_49341FAC9A4AA658 ON rest_narde_match (guest_id)');
        $this->addSql('CREATE INDEX rest_narde_match_queue_idx ON rest_narde_match (mode, status, updated_at)');
        $this->addSql('CREATE INDEX rest_narde_match_host_idx ON rest_narde_match (host_id, updated_at)');
        $this->addSql('CREATE INDEX rest_narde_match_guest_idx ON rest_narde_match (guest_id, updated_at)');
        $this->addSql('ALTER TABLE rest_block_blast_campaign ADD CONSTRAINT FK_CDC78029A76ED395 FOREIGN KEY (user_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE rest_narde_match ADD CONSTRAINT FK_49341FAC1FB8D185 FOREIGN KEY (host_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE rest_narde_match ADD CONSTRAINT FK_49341FAC9A4AA658 FOREIGN KEY (guest_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE rest_block_blast_campaign DROP CONSTRAINT FK_CDC78029A76ED395');
        $this->addSql('ALTER TABLE rest_narde_match DROP CONSTRAINT FK_49341FAC1FB8D185');
        $this->addSql('ALTER TABLE rest_narde_match DROP CONSTRAINT FK_49341FAC9A4AA658');
        $this->addSql('DROP TABLE rest_block_blast_campaign');
        $this->addSql('DROP TABLE rest_narde_match');
    }
}
