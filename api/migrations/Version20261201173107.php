<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261201173107 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Venue sections: color on the seat plan';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE venue_sections ADD color VARCHAR(7) DEFAULT \'#64748b\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE venue_sections DROP color');
    }
}
