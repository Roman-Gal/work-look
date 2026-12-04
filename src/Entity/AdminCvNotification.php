<?php
declare(strict_types=1);
namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'admin_cv_notification')]
#[ORM\UniqueConstraint(name: 'admin_cv_notification_request', columns: ['request_id'])]
#[ORM\Index(name: 'admin_cv_notification_unread', columns: ['read_at', 'created_at'])]
#[ORM\Index(name: 'admin_cv_notification_due', columns: ['email_sent_at', 'next_email_attempt_at'])]
class AdminCvNotification
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public LocalWorkRequest $request;
    #[ORM\Column]
    public \DateTimeImmutable $createdAt;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $readAt = null;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $emailSentAt = null;
    #[ORM\Column(options: ['default' => 0])]
    public int $emailAttempts = 0;
    #[ORM\Column]
    public \DateTimeImmutable $nextEmailAttemptAt;

    public function __construct(LocalWorkRequest $request)
    {
        $this->request=$request;
        $this->createdAt=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
        $this->nextEmailAttemptAt=$this->createdAt;
    }
}
