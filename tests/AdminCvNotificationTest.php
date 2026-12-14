<?php
declare(strict_types=1);
namespace App\Tests;

use App\Command\SendAdminCvNotificationsCommand;
use App\Entity\{AdminCvNotification,LocalWorkRequest,ResumeDraft,User};
use App\Service\{AdminCvNotificationSender,LocalWork};
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Psr\Log\NullLogger;
use Twig\Environment;

final class AdminCvNotificationTest extends WebTestCase
{
    private $client;
    private EntityManagerInterface $em;
    private User $admin;
    private User $member;
    protected function setUp(): void
    {
        $_SERVER['LOCAL_BATCH_ENABLED']=$_ENV['LOCAL_BATCH_ENABLED']='1';
        $this->client=self::createClient();$this->em=self::getContainer()->get(EntityManagerInterface::class);
        self::assertStringContainsString('worklook_test',$this->em->getConnection()->getParams()['path']);
        $this->em->getConfiguration()->setUseSchemaEditorApi(true);
        $schema=new SchemaTool($this->em);$metadata=$this->em->getMetadataFactory()->getAllMetadata();$schema->dropSchema($metadata);$schema->createSchema($metadata);
        $this->em->getConnection()->executeStatement('PRAGMA foreign_keys=ON');
        $this->admin=$this->account(User::ADMIN_EMAIL,User::ADMIN_KEY);$this->member=$this->account('member-notifications@test.local');
    }
    protected function tearDown(): void { parent::tearDown();$_SERVER['LOCAL_BATCH_ENABLED']=$_ENV['LOCAL_BATCH_ENABLED']='0'; }
    private function account(string $email,?string $marker=null): User
    {
        $user=new User();$user->email=$email;$user->adminKey=$marker;$user->isVerified=true;$user->password='private-test-hash';
        $this->em->persist($user);$this->em->flush();return $user;
    }
    private function draft(?User $owner=null): ResumeDraft
    {
        $draft=new ResumeDraft($owner??$this->member);$draft->filename='private-cv.pdf';$draft->text='PRIVATE CV CONTENT that must never appear in admin email.';
        $draft->pdfData='%PDF-1.4 synthetic private original';$draft->contentHash=hash('sha256',$draft->pdfData);$draft->requestText='PHP remote';
        $draft->privacyAcknowledgedAt=new \DateTimeImmutable();$draft->privacyVersion=LocalWork::PRIVACY_VERSION;
        $this->em->persist($draft);$this->em->flush();return $draft;
    }
    private function submit(?ResumeDraft $draft=null): LocalWorkRequest { return self::getContainer()->get(LocalWork::class)->start($draft??$this->draft(),'pl'); }
    private function row(): array { return $this->em->getConnection()->fetchAssociative('SELECT * FROM admin_cv_notification'); }
    private function sender(MailerInterface $mailer,string $origin='https://worklook.test'): AdminCvNotificationSender
    {
        return new AdminCvNotificationSender($this->em->getConnection(),$mailer,self::getContainer()->get(Environment::class),self::getContainer()->get(TranslatorInterface::class),
            self::getContainer()->get(LockFactory::class),new NullLogger(),'noreply@worklook.test',$origin);
    }
    public function testLanguageSwitchKeepsTheCurrentAdminPage(): void
    {
        $job=$this->submit();$this->client->loginUser($this->admin);
        foreach (['/admin/notifications','/admin/requests/'.$job->id] as $path) {
            $page=$this->client->request('GET',$path);
            $this->client->submit($page->filter('form[action="/language/pl"]')->form());
            self::assertResponseRedirects($path,303);
            $this->client->followRedirect();self::assertResponseIsSuccessful();self::assertSelectorExists('html[lang="pl"]');
        }
    }
    public function testSubmissionCreatesExactlyOneTransactionalEventWithoutSynchronousEmail(): void
    {
        $draft=$this->draft();self::assertSame(0,(int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM admin_cv_notification'));
        $first=$this->submit($draft);$second=$this->submit($draft);self::assertSame($first->id,$second->id);
        self::assertSame(1,(int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM admin_cv_notification'));
        self::assertSame($first->id,$this->row()['request_id']);self::assertSame(0,(int)$this->row()['email_attempts']);self::assertNull($this->row()['read_at']);
        self::assertSame(0,(int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM messenger_messages'));self::assertEmailCount(0);
    }
    public function testMissingOutboxRollsBackRequestInsteadOfLosingNotification(): void
    {
        $draft=$this->draft();$db=$this->em->getConnection();$db->executeStatement('DROP TABLE admin_cv_notification');
        try { $this->submit($draft);self::fail('Request and notification must be atomic.'); }
        catch (\Doctrine\DBAL\Exception) { self::assertSame(0,(int)$db->fetchOne('SELECT COUNT(*) FROM local_work_request')); }
        self::assertSame(1,(int)$db->fetchOne('SELECT COUNT(*) FROM resume_draft'));
    }
    public function testCommandDryRunAndDeliveryUseOnlyVerifiedSingletonAndBrandedPrivateLink(): void
    {
        $job=$this->submit();$sender=self::getContainer()->get(AdminCvNotificationSender::class);
        $tester=new CommandTester(new SendAdminCvNotificationsCommand($sender));self::assertSame(0,$tester->execute(['--dry-run'=>true]));
        self::assertStringContainsString('"due":1',$tester->getDisplay());self::assertSame(0,(int)$this->row()['email_attempts']);self::assertEmailCount(0);
        self::assertSame(0,$tester->execute([]));self::assertEmailCount(1);$email=self::getMailerMessage();
        self::assertEmailAddressContains($email,'To',User::ADMIN_EMAIL);self::assertStringContainsString('нове CV',$email->getSubject());
        self::assertStringContainsString('https://worklook.test/admin/notifications#notification-',$email->getTextBody());
        self::assertStringContainsString('Zakon Text',$email->getHtmlBody());self::assertCount(0,$email->getAttachments());
        foreach (['PRIVATE CV CONTENT',$this->member->email,'private-cv.pdf',$job->id] as $private) { self::assertStringNotContainsString($private,$email->getHtmlBody().$email->getTextBody()); }
        self::assertNotNull($this->row()['email_sent_at']);self::assertSame(1,(int)$this->row()['email_attempts']);
        self::assertNull($this->em->getConnection()->fetchOne('SELECT notification_sent_at FROM local_work_request WHERE id=?',[$job->id]));
        self::assertSame(0,$sender->deliver()['sent']);self::assertSame(1,(int)$this->row()['email_attempts']);
    }
    public function testDeliveryFailureBacksOffAndCanBeRetriedWithoutLosingInbox(): void
    {
        $this->submit();$mailer=$this->createMock(MailerInterface::class);$mailer->expects(self::once())->method('send')->willThrowException(new TransportException('fixture failure'));
        $sender=$this->sender($mailer);$result=$sender->deliver();self::assertSame(1,$result['failed']);self::assertNull($this->row()['email_sent_at']);
        self::assertGreaterThan(gmdate('Y-m-d H:i:s'),$this->row()['next_email_attempt_at']);self::assertSame(0,$sender->deliver()['due']);
        $this->em->getConnection()->executeStatement('UPDATE admin_cv_notification SET next_email_attempt_at=?',['2020-01-01 00:00:00']);
        $result=self::getContainer()->get(AdminCvNotificationSender::class)->deliver();self::assertSame(1,$result['sent']);self::assertSame(2,(int)$this->row()['email_attempts']);
    }
    public function testRevokedAdministratorOrUntrustedOriginNeverSends(): void
    {
        $this->submit();$mailer=$this->createMock(MailerInterface::class);$mailer->expects(self::never())->method('send');
        self::assertSame(1,$this->sender($mailer,'https://attacker.test/path')->deliver()['failed']);
        $this->em->getConnection()->executeStatement('UPDATE admin_cv_notification SET next_email_attempt_at=?',['2020-01-01 00:00:00']);
        $this->em->getConnection()->executeStatement('UPDATE app_user SET admin_key=NULL WHERE id=?',[$this->admin->id]);
        self::assertSame(1,$this->sender($mailer)->deliver()['failed']);
    }
    public function testGuestAndOrdinaryUsersCannotReadInboxCounterOrOriginalCv(): void
    {
        $job=$this->submit();$this->client->request('GET','/admin/notifications');self::assertResponseRedirects('/login');
        $this->client->loginUser($this->member);
        foreach (['/admin/notifications','/admin/requests/'.$job->id,'/admin/requests/'.$job->id.'/original.pdf'] as $path) { $this->client->request('GET',$path);self::assertResponseStatusCodeSame(403); }
        $this->client->request('GET','/');self::assertSelectorNotExists('.notification-link');
        $this->client->request('POST','/admin/notifications/'.$this->row()['id'].'/read');self::assertResponseStatusCodeSame(403);self::assertNull($this->row()['read_at']);
    }
    public function testAdminCounterReadActionsAndRequestDownloadAreCsrfProtected(): void
    {
        $job=$this->submit();$id=$this->row()['id'];$this->client->loginUser($this->admin);
        foreach (['uk'=>'Сповіщення','pl'=>'Powiadomienia','en'=>'Notifications'] as $locale=>$label) {
            $this->client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie('worklook_locale',$locale));
            $this->client->request('GET','/admin/notifications');self::assertResponseIsSuccessful();self::assertSelectorTextContains('h1',$label);
            self::assertSelectorTextContains('.notification-count','1');self::assertStringNotContainsString('admin_notifications.',$this->client->getResponse()->getContent());
        }
        self::assertNull($this->row()['read_at']);
        $this->client->request('POST','/admin/notifications/'.$id.'/read',['_token'=>'bad']);self::assertResponseStatusCodeSame(403);self::assertNull($this->row()['read_at']);
        $page=$this->client->request('GET','/admin/notifications');$this->client->submit($page->filter('form[action$="/'.$id.'/open"]')->form());
        self::assertResponseRedirects('/admin/requests/'.$job->id,303);$this->client->followRedirect();self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.notification-count:not([hidden])');self::assertSelectorTextContains('h2',$this->member->email);self::assertNotNull($this->row()['read_at']);
        $this->client->request('GET','/admin/requests/'.$job->id.'/original.pdf');self::assertResponseIsSuccessful();self::assertSame('%PDF-1.4 synthetic private original',$this->client->getResponse()->getContent());
        self::assertStringContainsString('attachment;',$this->client->getResponse()->headers->get('Content-Disposition'));self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame(1,(int)$this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM activity_event WHERE kind='admin_action'"));
    }
    public function testUserDeletionRemovesBothInboxAndPendingMail(): void
    {
        $job=$this->submit();$this->client->loginUser($this->member);$page=$this->client->request('GET','/requests/'.$job->id);
        $this->client->submit($page->filter('form[action$="/remove"]')->form());self::assertResponseRedirects('/requests',303);
        self::assertSame(0,(int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM admin_cv_notification'));
        self::assertSame(0,self::getContainer()->get(AdminCvNotificationSender::class)->deliver()['sent']);
    }
    public function testCounterIsReadOnlyAndPollingDoesNotInflateActivity(): void
    {
        $this->submit();$this->client->loginUser($this->admin);
        $this->client->request('GET','/admin/notifications/count',server:['HTTP_TURBO_FRAME'=>'admin-notifications']);
        self::assertResponseIsSuccessful();self::assertSame(['unread'=>1],json_decode($this->client->getResponse()->getContent(),true));
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));self::assertNull($this->row()['read_at']);
        self::assertSame(0,(int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM activity_event'));
        $this->client->loginUser($this->member);$this->client->request('GET','/admin/notifications/count');self::assertResponseStatusCodeSame(403);
    }
    public function testReadAllAndManualRetryDoNotSendEmailFromTheBrowser(): void
    {
        $this->submit();$other=$this->account('second-notification@test.local');$this->submit($this->draft($other));$id=$this->row()['id'];
        $this->em->getConnection()->executeStatement('UPDATE admin_cv_notification SET email_attempts=1,next_email_attempt_at=? WHERE id=?',['2099-01-01 00:00:00',$id]);
        $this->client->loginUser($this->admin);
        $this->client->request('POST','/admin/notifications/'.$id.'/retry-email',['_token'=>'bad']);self::assertResponseStatusCodeSame(403);
        self::assertSame('2099-01-01 00:00:00',$this->row()['next_email_attempt_at']);
        $page=$this->client->request('GET','/admin/notifications?unread=1');self::assertSelectorCount(2,'.notification-item.is-unread');
        $this->client->submit($page->filter('form[action$="/'.$id.'/retry-email"]')->form());self::assertResponseRedirects('/admin/notifications',303);
        self::assertLessThanOrEqual(gmdate('Y-m-d H:i:s'),$this->row()['next_email_attempt_at']);self::assertEmailCount(0);
        $page=$this->client->followRedirect();$this->client->submit($page->filter('form[action="/admin/notifications/read-all"]')->form());
        self::assertResponseRedirects('/admin/notifications',303);$this->client->request('GET','/admin/notifications?unread=1');
        self::assertSelectorNotExists('.notification-item');self::assertSame(0,(int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM admin_cv_notification WHERE read_at IS NULL'));
    }
    public function testOverlappingDeliveryCommandCannotClaimOrSendTheSameOutbox(): void
    {
        $this->submit();$lock=self::getContainer()->get(LockFactory::class)->createLock('admin_cv_notification_delivery',300);self::assertTrue($lock->acquire());
        try {
            $mailer=$this->createMock(MailerInterface::class);$mailer->expects(self::never())->method('send');
            $result=$this->sender($mailer)->deliver();self::assertTrue($result['locked']);self::assertSame(0,(int)$this->row()['email_attempts']);
        } finally { $lock->release(); }
    }
    public function testReadStateRollsBackWhenAdministratorAuditIsUnavailable(): void
    {
        $this->submit();$id=$this->row()['id'];$this->client->loginUser($this->admin);$this->client->disableReboot();
        $page=$this->client->request('GET','/admin/notifications');$form=$page->filter('form[action$="/'.$id.'/read"]')->form();
        $this->em->getConnection()->executeStatement('DROP TABLE activity_event');$this->client->catchExceptions(false);
        try { $this->client->submit($form);self::fail('Audit failure must roll back read state.'); }
        catch (\RuntimeException $error) { self::assertSame('Administrator action audit unavailable.',$error->getMessage()); }
        self::assertNull($this->row()['read_at']);
    }
}
