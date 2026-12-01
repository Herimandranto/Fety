<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201111043 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Numbered seat plans: venue blocks (venue_sections), seats, event seats (seat on sale for an event, held by an order line), seat on tickets, venue stage label';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE event_seats (id UUID NOT NULL, event_id UUID NOT NULL, seat_id UUID NOT NULL, ticket_type_id UUID NOT NULL, order_item_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_event_seat_order_item ON event_seats (event_id, order_item_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_event_seat ON event_seats (event_id, seat_id)');
        $this->addSql('CREATE INDEX IDX_FEF9E67C71F7E88B ON event_seats (event_id)');
        $this->addSql('CREATE INDEX IDX_FEF9E67CC1DAFE35 ON event_seats (seat_id)');
        $this->addSql('CREATE INDEX IDX_FEF9E67CC980D5C1 ON event_seats (ticket_type_id)');
        $this->addSql('CREATE INDEX IDX_FEF9E67CE415FB15 ON event_seats (order_item_id)');
        $this->addSql('CREATE TABLE seats (id UUID NOT NULL, row_label VARCHAR(3) NOT NULL, row_index INT NOT NULL, number INT NOT NULL, active BOOLEAN NOT NULL, section_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_seat_section_row_number ON seats (section_id, row_label, number)');
        $this->addSql('CREATE INDEX IDX_BFE25750D823E37A ON seats (section_id)');
        $this->addSql('CREATE TABLE venue_sections (id UUID NOT NULL, name VARCHAR(60) NOT NULL, position INT NOT NULL, origin_x INT NOT NULL, origin_y INT NOT NULL, first_row VARCHAR(3) NOT NULL, row_count INT NOT NULL, seats_per_row INT NOT NULL, venue_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_4A4D74BC40A73EBA ON venue_sections (venue_id)');
        $this->addSql('ALTER TABLE event_seats ADD CONSTRAINT FK_FEF9E67C71F7E88B FOREIGN KEY (event_id) REFERENCES events (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_seats ADD CONSTRAINT FK_FEF9E67CC1DAFE35 FOREIGN KEY (seat_id) REFERENCES seats (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_seats ADD CONSTRAINT FK_FEF9E67CC980D5C1 FOREIGN KEY (ticket_type_id) REFERENCES ticket_types (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_seats ADD CONSTRAINT FK_FEF9E67CE415FB15 FOREIGN KEY (order_item_id) REFERENCES order_items (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE seats ADD CONSTRAINT FK_BFE25750D823E37A FOREIGN KEY (section_id) REFERENCES venue_sections (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE venue_sections ADD CONSTRAINT FK_4A4D74BC40A73EBA FOREIGN KEY (venue_id) REFERENCES venues (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE tickets ADD seat_label VARCHAR(120) DEFAULT NULL');
        $this->addSql('ALTER TABLE tickets ADD seat_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE tickets ADD CONSTRAINT FK_54469DF4C1DAFE35 FOREIGN KEY (seat_id) REFERENCES seats (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_54469DF4C1DAFE35 ON tickets (seat_id)');
        $this->addSql('ALTER TABLE venues ADD stage_label VARCHAR(40) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event_seats DROP CONSTRAINT FK_FEF9E67C71F7E88B');
        $this->addSql('ALTER TABLE event_seats DROP CONSTRAINT FK_FEF9E67CC1DAFE35');
        $this->addSql('ALTER TABLE event_seats DROP CONSTRAINT FK_FEF9E67CC980D5C1');
        $this->addSql('ALTER TABLE event_seats DROP CONSTRAINT FK_FEF9E67CE415FB15');
        $this->addSql('ALTER TABLE seats DROP CONSTRAINT FK_BFE25750D823E37A');
        $this->addSql('ALTER TABLE venue_sections DROP CONSTRAINT FK_4A4D74BC40A73EBA');
        $this->addSql('DROP TABLE event_seats');
        $this->addSql('DROP TABLE seats');
        $this->addSql('DROP TABLE venue_sections');
        $this->addSql('ALTER TABLE tickets DROP CONSTRAINT FK_54469DF4C1DAFE35');
        $this->addSql('DROP INDEX IDX_54469DF4C1DAFE35');
        $this->addSql('ALTER TABLE tickets DROP seat_label');
        $this->addSql('ALTER TABLE tickets DROP seat_id');
        $this->addSql('ALTER TABLE venues DROP stage_label');
    }
}
