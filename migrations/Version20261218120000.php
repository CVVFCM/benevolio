<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The CDV Ardennes SSO (#65): back-office accounts lose their password and login-link
 * counter, and gain the date of their last login.
 *
 * « Invitation en attente » used to mean "no password yet"; it now means "never logged in".
 * An account that had chosen a password had been used, so it starts as logged in — it
 * stays « Actif » and keeps receiving the association's alerts.
 *
 * Not reversible: the hashes are gone, and nobody could log in with them anyway.
 */
final class Version20261218120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Replace the back-office password with the date of the last SSO login';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD last_login_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('UPDATE app_user SET last_login_at = NOW() WHERE password IS NOT NULL');
        $this->addSql('ALTER TABLE app_user DROP password');
        $this->addSql('ALTER TABLE app_user DROP login_link_version');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The password hashes were dropped.');
    }
}
