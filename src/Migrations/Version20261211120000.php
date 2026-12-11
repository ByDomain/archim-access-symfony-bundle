<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Migrations;

use ArchIM\Access\Infrastructure\AccessAssembly;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Access: accounts, roles, catalogues and the parties it knows';
    }

    public function up(Schema $schema): void
    {
        foreach (new AccessAssembly()->schemaSql() as $statement) {
            $this->addSql($statement);
        }
    }
}
