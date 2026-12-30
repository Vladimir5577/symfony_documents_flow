<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist GUP DNR HATE multiplayer rooms and matches.';
    }

    public function up(Schema $schema): void
    {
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
        $this->addSql('CREATE INDEX rest_hate_match_queue_idx ON rest_hate_match (mode, status, updated_at)');
        $this->addSql('CREATE INDEX rest_hate_match_host_idx ON rest_hate_match (host_id, updated_at)');
        $this->addSql('CREATE INDEX rest_hate_match_slots_gin_idx ON rest_hate_match USING GIN (slots jsonb_path_ops)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE rest_hate_match');
    }
}
