<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201110146 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sequential ticket number per event (tickets.number, events.last_ticket_number), existing tickets numbered by issue date';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE events ADD last_ticket_number INT DEFAULT 0 NOT NULL');

        // Data: number existing tickets per event in issue order, then move each counter past them.
        $this->addSql('ALTER TABLE tickets ADD number INT DEFAULT NULL');
        $this->addSql(<<<'SQL'
            UPDATE tickets t SET number = numbered.n
            FROM (SELECT id, ROW_NUMBER() OVER (PARTITION BY event_id ORDER BY issued_at, id) AS n FROM tickets) numbered
            WHERE numbered.id = t.id
            SQL);
        $this->addSql('UPDATE events e SET last_ticket_number = COALESCE((SELECT MAX(number) FROM tickets t WHERE t.event_id = e.id), 0)');
        $this->addSql('ALTER TABLE tickets ALTER number SET NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_ticket_event_number ON tickets (event_id, number)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_ticket_event_number');
        $this->addSql('ALTER TABLE tickets DROP number');
        $this->addSql('ALTER TABLE events DROP last_ticket_number');
    }
}
