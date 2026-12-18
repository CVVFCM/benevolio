<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sessions in PostgreSQL rather than on the pod's disk, and beside them the Keycloak
 * sessions a back-channel logout ended (#65): both survive a deployment, together.
 *
 * Both tables are Symfony's own shapes — PdoSessionHandler and DoctrineDbalAdapter — and
 * Doctrine's schema listeners describe them, so the schema stays in sync with this.
 *
 * Everyone is logged out once, at the deployment that runs this: the sessions on disk are
 * not carried over.
 */
final class Version20261218151557 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the sessions, and the SSO sessions ended by Keycloak, in the database';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE sessions (sess_id VARCHAR(128) NOT NULL, sess_data BYTEA NOT NULL, sess_lifetime INT NOT NULL, sess_time INT NOT NULL, PRIMARY KEY (sess_id))');
        $this->addSql('CREATE INDEX sess_lifetime_idx ON sessions (sess_lifetime)');
        $this->addSql('CREATE TABLE cache_items (item_id VARCHAR(255) NOT NULL, item_data BYTEA NOT NULL, item_lifetime INT DEFAULT NULL, item_time INT NOT NULL, PRIMARY KEY (item_id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE cache_items');
        $this->addSql('DROP TABLE sessions');
    }
}
