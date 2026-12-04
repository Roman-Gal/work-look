<?php
declare(strict_types=1);
namespace App\Controller;

use App\Entity\LocalWorkRequest;
use App\Service\{ActivityRecorder,AdminCvInbox,LocalSearchSettings};
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request,Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class AdminNotificationController extends AbstractController
{
    public function __construct(private AdminCvInbox $inbox,private Connection $db,private ActivityRecorder $activity) {}
    #[Route('/admin/notifications',name:'app_admin_notifications',methods:['GET'])]
    public function index(Request $request): Response
    {
        return $this->render('admin/notifications.html.twig',$this->inbox->listing(max(1,min(10000,$request->query->getInt('page',1))),$request->query->getBoolean('unread')));
    }
    #[Route('/admin/notifications/count',name:'app_admin_notifications_count',methods:['GET'])]
    public function count(): Response { return $this->json(['unread'=>$this->inbox->unread()]); }
    #[Route('/admin/notifications/read-all',name:'app_admin_notifications_read_all',methods:['POST'])]
    public function readAll(Request $request): Response
    {
        $this->csrf($request,'admin_notifications_read_all');
        $this->audit($request,'notifications_read_all',[],fn()=>$this->inbox->markRead());
        return $this->redirectToRoute('app_admin_notifications',status:303);
    }
    #[Route('/admin/notifications/{id}/read',name:'app_admin_notification_read',requirements:['id'=>'\d+'],methods:['POST'])]
    public function read(int $id,Request $request): Response
    {
        $this->csrf($request,'admin_notification_read_'.$id);$this->notification($id);
        $this->audit($request,'notification_read',['notification_id'=>$id],fn()=>$this->inbox->markRead($id));
        return $this->redirectToRoute('app_admin_notifications',status:303);
    }
    #[Route('/admin/notifications/{id}/open',name:'app_admin_notification_open',requirements:['id'=>'\d+'],methods:['POST'])]
    public function open(int $id,Request $request): Response
    {
        $this->csrf($request,'admin_notification_open_'.$id);$notification=$this->notification($id);
        $this->audit($request,'notification_read',['notification_id'=>$id],fn()=>$this->inbox->markRead($id));
        return $this->redirectToRoute('app_admin_request',['id'=>$notification['request_id']],303);
    }
    #[Route('/admin/notifications/{id}/retry-email',name:'app_admin_notification_retry',requirements:['id'=>'\d+'],methods:['POST'])]
    public function retry(int $id,Request $request): Response
    {
        $this->csrf($request,'admin_notification_retry_'.$id);$notification=$this->notification($id);
        if ($notification['email_sent_at']===null) {
            $this->audit($request,'notification_email_retry',['notification_id'=>$id],fn()=>$this->inbox->retry($id));
            $this->addFlash('success','admin_notifications.retry_queued');
        }
        return $this->redirectToRoute('app_admin_notifications',status:303);
    }
    #[Route('/admin/requests/{id}',name:'app_admin_request',requirements:['id'=>'[a-f0-9]{32}'],methods:['GET'])]
    public function request(string $id,EntityManagerInterface $em): Response
    {
        $job=$em->find(LocalWorkRequest::class,$id)??throw $this->createNotFoundException();
        return $this->render('admin/request.html.twig',['job'=>$job,'sourceCatalog'=>LocalSearchSettings::SOURCES]);
    }
    #[Route('/admin/requests/{id}/original.pdf',name:'app_admin_request_pdf',requirements:['id'=>'[a-f0-9]{32}'],methods:['GET'])]
    public function pdf(string $id,EntityManagerInterface $em): Response
    {
        $job=$em->find(LocalWorkRequest::class,$id)??throw $this->createNotFoundException();
        return new Response($job->pdfBytes(),200,['Content-Type'=>'application/pdf','Content-Disposition'=>'attachment; filename="worklook-original.pdf"']);
    }
    private function notification(int $id): array { return $this->inbox->find($id)??throw $this->createNotFoundException(); }
    private function csrf(Request $request,string $id): void
    {
        if (!$this->isCsrfTokenValid($id,$request->request->getString('_token'))) { throw $this->createAccessDeniedException(); }
    }
    private function audit(Request $request,string $action,array $context,callable $operation): void
    {
        $this->db->transactional(function () use ($request,$action,$context,$operation): void {
            $operation();
            if (!$this->activity->record($request,'admin_action',303,$this->getUser(),['action'=>$action]+$context)) {
                throw new \RuntimeException('Administrator action audit unavailable.');
            }
        });
    }
}
