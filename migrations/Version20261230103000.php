<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230103000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop temporary Bastion and Hate tables while games are removed from portal.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS rest_hate_match');
        $this->addSql('DROP TABLE IF EXISTS rest_bastion_match');
        $this->addSql('DROP TABLE IF EXISTS rest_bastion_campaign');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("CREATE TABLE rest_bastion_campaign (
            user_id INT NOT NULL PRIMARY KEY REFERENCES \"user\" (id) ON DELETE CASCADE,
            completed_level SMALLINT NOT NULL DEFAULT 0,
            stars JSONB NOT NULL DEFAULT '{}'::jsonb,
            updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $this->addSql('CREATE TABLE rest_bastion_match (
            code VARCHAR(8) NOT NULL PRIMARY KEY,
            host_id INT NOT NULL REFERENCES "user" (id) ON DELETE CASCADE,
            mode VARCHAR(16) NOT NULL,
            topology VARCHAR(16) NOT NULL,
            arrangement VARCHAR(16) NOT NULL,
            biome_id VARCHAR(32) NOT NULL,
            campaign_level SMALLINT DEFAULT NULL,
            status VARCHAR(16) NOT NULL,
            seed BIGINT NOT NULL,
            slots JSONB NOT NULL,
            state JSONB NOT NULL,
            version INT NOT NULL,
            updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL
        )');
        $this->addSql('CREATE TABLE rest_hate_match (
            code VARCHAR(8) NOT NULL PRIMARY KEY,
            host_id INT NOT NULL REFERENCES "user" (id) ON DELETE CASCADE,
            mode VARCHAR(16) NOT NULL,
            map_id VARCHAR(32) NOT NULL,
            scheme_id VARCHAR(32) NOT NULL,
            status VARCHAR(16) NOT NULL,
            seed BIGINT NOT NULL,
            slots JSONB NOT NULL,
            state JSONB NOT NULL,
            version INT NOT NULL,
            updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL
        )');
    }
}
