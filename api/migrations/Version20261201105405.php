<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201105405 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Reusable ticket categories (with color) per organizer; ticket types get a category and a kind (seated / general admission)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE ticket_categories (id UUID NOT NULL, name VARCHAR(40) NOT NULL, color VARCHAR(7) NOT NULL, description VARCHAR(300) DEFAULT NULL, position INT NOT NULL, archived BOOLEAN NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, organizer_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_ticket_category_organizer_name ON ticket_categories (organizer_id, name)');
        $this->addSql('CREATE INDEX IDX_AC60D43C876C4DDA ON ticket_categories (organizer_id)');
        $this->addSql('ALTER TABLE ticket_categories ADD CONSTRAINT FK_AC60D43C876C4DDA FOREIGN KEY (organizer_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE');

        // Existing ticket types were all general admission.
        $this->addSql("ALTER TABLE ticket_types ADD kind VARCHAR(10) NOT NULL DEFAULT 'general'");
        $this->addSql('ALTER TABLE ticket_types ALTER kind DROP DEFAULT');

        // Data: one category per (organizer, existing ticket type name), then link.
        $this->addSql('ALTER TABLE ticket_types ADD category_id UUID DEFAULT NULL');
        $this->addSql(<<<'SQL'
            INSERT INTO ticket_categories (id, organizer_id, name, color, position, archived, created_at, updated_at)
            SELECT gen_random_uuid(), names.organizer_id, names.name,
                   CASE names.name
                       WHEN 'VVIP' THEN '#a855f7' WHEN 'VIP' THEN '#f59e0b' WHEN 'Or' THEN '#eab308'
                       WHEN 'Argent' THEN '#94a3b8' WHEN 'Bronze' THEN '#c2410c' WHEN 'Fan zone' THEN '#22c55e'
                       ELSE '#' || substr(md5(names.name), 1, 6)
                   END,
                   0, false, NOW(), NOW()
            FROM (
                SELECT DISTINCT e.organizer_id, left(tt.name, 40) AS name
                FROM ticket_types tt JOIN events e ON e.id = tt.event_id
            ) names
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE ticket_types tt SET category_id = c.id
            FROM events e, ticket_categories c
            WHERE e.id = tt.event_id AND c.organizer_id = e.organizer_id AND c.name = left(tt.name, 40)
            SQL);
        $this->addSql('ALTER TABLE ticket_types ALTER category_id SET NOT NULL');
        $this->addSql('ALTER TABLE ticket_types ADD CONSTRAINT FK_7100EABB12469DE2 FOREIGN KEY (category_id) REFERENCES ticket_categories (id) NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_7100EABB12469DE2 ON ticket_types (category_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ticket_types DROP CONSTRAINT FK_7100EABB12469DE2');
        $this->addSql('DROP INDEX IDX_7100EABB12469DE2');
        $this->addSql('ALTER TABLE ticket_types DROP kind');
        $this->addSql('ALTER TABLE ticket_types DROP category_id');
        $this->addSql('ALTER TABLE ticket_categories DROP CONSTRAINT FK_AC60D43C876C4DDA');
        $this->addSql('DROP TABLE ticket_categories');
    }
}
