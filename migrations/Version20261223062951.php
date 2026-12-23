<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261223062951 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE organization ADD onec_guid UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE organization ADD onec_synced_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_organization_onec_guid ON organization (onec_guid)');
        $this->addSql('ALTER TABLE "user" ADD dismissal_date DATE DEFAULT NULL');
        $this->addSql('ALTER TABLE "user" ADD onec_person_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE "user" ADD onec_employee_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE "user" ADD tab_number VARCHAR(32) DEFAULT NULL');
        $this->addSql('ALTER TABLE "user" ADD onec_synced_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_user_onec_employee_id ON "user" (onec_employee_id)');
        $this->addSql('CREATE INDEX idx_user_tab_number ON "user" (tab_number)');
        $this->addSql('CREATE INDEX idx_user_dismissal_date ON "user" (dismissal_date)');
        $this->addSql('CREATE UNIQUE INDEX uniq_user_onec_person_id ON "user" (onec_person_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX uniq_organization_onec_guid');
        $this->addSql('ALTER TABLE organization DROP onec_guid');
        $this->addSql('ALTER TABLE organization DROP onec_synced_at');
        $this->addSql('DROP INDEX idx_user_onec_employee_id');
        $this->addSql('DROP INDEX idx_user_tab_number');
        $this->addSql('DROP INDEX idx_user_dismissal_date');
        $this->addSql('DROP INDEX uniq_user_onec_person_id');
        $this->addSql('ALTER TABLE "user" DROP dismissal_date');
        $this->addSql('ALTER TABLE "user" DROP onec_person_id');
        $this->addSql('ALTER TABLE "user" DROP onec_employee_id');
        $this->addSql('ALTER TABLE "user" DROP tab_number');
        $this->addSql('ALTER TABLE "user" DROP onec_synced_at');
    }
}
