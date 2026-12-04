<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final class AdminCvNotificationSender
{
    public function __construct(private Connection $db,private MailerInterface $mailer,private Environment $twig,
        private TranslatorInterface $translator,private LockFactory $locks,private LoggerInterface $logger,
        #[Autowire('%env(MAILER_FROM)%')] private string $from,#[Autowire('%env(DEFAULT_URI)%')] private string $origin) {}

    public function deliver(int $limit=20,bool $dryRun=false): array
    {
        $limit=max(1,min(100,$limit));$now=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
        $where='email_sent_at IS NULL AND next_email_attempt_at<=?';$stamp=$now->format('Y-m-d H:i:s');
        $due=(int)$this->db->fetchOne('SELECT COUNT(*) FROM admin_cv_notification WHERE '.$where,[$stamp]);
        $report=['due'=>$due,'sent'=>0,'failed'=>0,'locked'=>false];
        if ($dryRun || !$due) { return $report; }
        $lock=$this->locks->createLock('admin_cv_notification_delivery',300);
        if (!$lock->acquire()) { $report['locked']=true;return $report; }
        try {
            $sql='SELECT id,email_attempts FROM admin_cv_notification WHERE '.$where.' ORDER BY created_at,id';
            $rows=$this->db->fetchAllAssociative($this->db->getDatabasePlatform()->modifyLimitQuery($sql,$limit),[$stamp]);
            foreach ($rows as $row) {
                $lock->refresh();$id=(int)$row['id'];$attempt=(int)$row['email_attempts']+1;
                $minutes=[1,5,15,60,180,360][min($attempt-1,5)];
                $attemptAt=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
                // Persist backoff before SMTP; process failures cannot produce a hot retry loop.
                $claimed=$this->db->executeStatement('UPDATE admin_cv_notification SET email_attempts=?,next_email_attempt_at=? WHERE id=? AND '.$where,
                    [$attempt,$attemptAt->modify('+'.$minutes.' minutes')->format('Y-m-d H:i:s'),$id,$attemptAt->format('Y-m-d H:i:s')]);
                if (!$claimed) { continue; }
                try {
                    $recipient=$this->db->fetchOne('SELECT email FROM app_user WHERE email=? AND admin_key=? AND is_verified=TRUE',[User::ADMIN_EMAIL,User::ADMIN_KEY]);
                    $parts=parse_url($this->origin);
                    if ($recipient!==User::ADMIN_EMAIL || !filter_var($this->from,FILTER_VALIDATE_EMAIL)
                        || !filter_var($this->origin,FILTER_VALIDATE_URL) || ($parts['scheme']??'')!=='https' || empty($parts['host'])
                        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || !in_array($parts['path']??'',['','/'],true)) {
                        throw new \RuntimeException('Verified administrator or trusted email origin unavailable.');
                    }
                    $locale='uk';$link=rtrim($this->origin,'/').'/admin/notifications#notification-'.$id;
                    $subject=$this->translator->trans('admin_notifications.mail_subject',[],null,$locale);
                    $body=$this->translator->trans('admin_notifications.mail_body',[],null,$locale);
                    $button=$this->translator->trans('admin_notifications.mail_button',[],null,$locale);
                    $this->mailer->send((new Email())->from($this->from)->to($recipient)->subject($subject)->text($body."\n\n".$link)
                        ->html($this->twig->render('email/result.html.twig',compact('subject','body','button','link','locale')+['origin'=>rtrim($this->origin,'/')])));
                    $this->db->update('admin_cv_notification',['email_sent_at'=>(new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->format('Y-m-d H:i:s')],['id'=>$id]);
                    $report['sent']++;
                } catch (\Throwable $error) {
                    $report['failed']++;
                    $this->logger->warning('Administrator CV notification delivery pending.',['notification_id'=>$id,'exception_type'=>$error::class]);
                }
            }
        } finally { $lock->release(); }
        return $report;
    }
}
