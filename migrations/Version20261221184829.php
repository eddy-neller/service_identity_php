<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221184829 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store user roles as jsonb, so the admin list can filter by role.';
    }

    public function up(Schema $schema): void
    {
        // `json` n'a aucun operateur de recherche : `jsonb` offre `@>`, que la liste utilise pour
        // filtrer par role. La conversion garde chaque tableau tel quel.
        $this->addSql('ALTER TABLE "user" ALTER roles TYPE JSONB USING roles::jsonb');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ALTER roles TYPE JSON USING roles::json');
    }
}
