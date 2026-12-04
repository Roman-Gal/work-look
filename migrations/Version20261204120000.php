<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204120000 extends AbstractMigration
{
    public function getDescription(): string { return 'Transactional administrator CV inbox and retryable email outbox, without backfilling old requests'; }
    public function up(Schema $schema): void
    {
        $target=new Schema();$table=$target->createTable('admin_cv_notification');
        $table->addColumn('id','integer',['autoincrement'=>true]);$table->setPrimaryKey(['id']);
        $table->addColumn('request_id','string',['length'=>32]);
        $table->addForeignKeyConstraint('local_work_request',['request_id'],['id'],['onDelete'=>'CASCADE']);
        $table->addUniqueIndex(['request_id'],'admin_cv_notification_request');
        $table->addColumn('created_at','datetime_immutable');
        $table->addColumn('read_at','datetime_immutable',['notnull'=>false]);
        $table->addColumn('email_sent_at','datetime_immutable',['notnull'=>false]);
        $table->addColumn('email_attempts','integer',['default'=>0]);
        $table->addColumn('next_email_attempt_at','datetime_immutable');
        $table->addIndex(['read_at','created_at'],'admin_cv_notification_unread');
        $table->addIndex(['email_sent_at','next_email_attempt_at'],'admin_cv_notification_due');
        foreach ($this->connection->getDatabasePlatform()->getCreateTableSQL($table) as $sql) { $this->addSql($sql); }
    }
    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Do not silently erase the administrator inbox or pending emails.'); }
}
