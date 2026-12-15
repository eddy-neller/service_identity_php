<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rename the inbox processed_domain_event to processed_event, as in the other services.';
    }

    public function up(Schema $schema): void
    {
        // Meme nom dans les trois services : le registre dit qu'un handler a traite un evenement,
        // quelle qu'en soit l'origine. Renommee, ses lignes restent.
        $this->addSql('ALTER TABLE processed_domain_event RENAME TO processed_event');
        $this->addSql('ALTER INDEX processed_domain_event_pkey RENAME TO processed_event_pkey');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER INDEX processed_event_pkey RENAME TO processed_domain_event_pkey');
        $this->addSql('ALTER TABLE processed_event RENAME TO processed_domain_event');
    }
}
