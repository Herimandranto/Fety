<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202184046 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Platform settings (currency chosen by admins)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE platform_settings (id INT NOT NULL, currency VARCHAR(3) DEFAULT \'EUR\' NOT NULL, PRIMARY KEY (id))');
        $this->addSql("INSERT INTO platform_settings (id, currency) VALUES (1, 'EUR')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE platform_settings');
    }
}
