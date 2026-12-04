<?php
declare(strict_types=1);
namespace App\Service;

use Doctrine\DBAL\Connection;

/** Metadata only: listing the inbox never loads PDF blobs or extracted CV text. */
final class AdminCvInbox
{
    public function __construct(private Connection $db) {}
    public function unread(): int { return (int)$this->db->fetchOne('SELECT COUNT(*) FROM admin_cv_notification WHERE read_at IS NULL'); }
    public function listing(int $page,bool $onlyUnread): array
    {
        $where=$onlyUnread?' WHERE n.read_at IS NULL':'';
        $count=(int)$this->db->fetchOne('SELECT COUNT(*) FROM admin_cv_notification n'.$where);
        $page=min(max(1,$page),max(1,(int)ceil($count/50)));
        $sql='SELECT n.id,n.request_id,n.created_at,n.read_at,n.email_sent_at,n.email_attempts,n.next_email_attempt_at,r.status,u.id AS user_id,u.email
            FROM admin_cv_notification n JOIN local_work_request r ON r.id=n.request_id JOIN app_user u ON u.id=r.user_id'.$where.' ORDER BY n.created_at DESC,n.id DESC';
        $rows=$this->db->fetchAllAssociative($this->db->getDatabasePlatform()->modifyLimitQuery($sql,50,($page-1)*50));
        return compact('rows','count','page','onlyUnread');
    }
    public function find(int $id): ?array
    {
        return $this->db->fetchAssociative('SELECT id,request_id,read_at,email_sent_at FROM admin_cv_notification WHERE id=?',[$id])?:null;
    }
    public function markRead(?int $id=null): void
    {
        $sql='UPDATE admin_cv_notification SET read_at=? WHERE read_at IS NULL';$params=[$this->now()];
        if ($id!==null) { $sql.=' AND id=?';$params[]=$id; }
        $this->db->executeStatement($sql,$params);
    }
    public function retry(int $id): void
    {
        $this->db->executeStatement('UPDATE admin_cv_notification SET next_email_attempt_at=? WHERE id=? AND email_sent_at IS NULL',[$this->now(),$id]);
    }
    private function now(): string { return (new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'); }
}
