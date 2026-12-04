<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204083000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Личный каталог «Офис»: один на владельца, скрыт из списка общих файлов';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE file_group ADD personal BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_file_group_personal_owner ON file_group (owner_id) WHERE personal');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_file_group_personal_owner');
        $this->addSql('ALTER TABLE file_group DROP personal');
    }
}
