<?php
declare(strict_types=1);
namespace App\Controller;

use App\Entity\{LocalWorkRequest, ResumeDraft};
use App\Service\{CvPdfRenderer, LocalSearchSettings, LocalWork};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Routing\Attribute\Route;

final class LocalWorkController extends AbstractController
{
    public function __construct(private EntityManagerInterface $em) {}
    #[Route('/requests', name:'app_local_requests', methods:['GET'])]
    public function index(Request $request): Response
    {
        $page=max(1,min(10000,$request->query->getInt('page',1))); $repository=$this->em->getRepository(LocalWorkRequest::class);
        return $this->render('local_work/index.html.twig',['jobs'=>$repository->findBy(['user'=>$this->getUser()],['createdAt'=>'DESC'],50,($page-1)*50),
            'page'=>$page,'hasMore'=>$repository->count(['user'=>$this->getUser()])>$page*50]);
    }
    #[Route('/requests/new', name:'app_local_start', methods:['POST'])]
    public function start(Request $request, LocalWork $work, LockFactory $locks): Response
    {
        if (!$this->isCsrfTokenValid('local_work_start',$request->request->getString('_token'))) { throw $this->createAccessDeniedException(); }
        if (!$this->getUser()->liveAiEnabled) { $this->addFlash('warning','trial.account_disabled'); return $this->redirectToRoute('app_dashboard',status:303); }
        $draft=$this->em->getRepository(ResumeDraft::class)->findOneBy(['user'=>$this->getUser()]);
        $lock=$locks->createLock('local_work_start_'.$this->getUser()->id,30);
        if (!$lock->acquire()) { return $this->redirectToRoute('app_local_requests'); }
        try {
            if (!$draft) { throw new \InvalidArgumentException('batch.setup'); }
            $options=['selected_sources'=>$request->request->all('sources'),'requested_language'=>$request->request->getString('result_language','auto'),
                'adaptation_mode'=>$request->request->getString('adaptation_mode','enhanced')];
            $job=$work->start($draft,$request->getLocale(),$options);
            return $this->redirectToRoute('app_local_result',['id'=>$job->id],303);
        } catch (\InvalidArgumentException $error) {
            $this->addFlash('warning',$error->getMessage()); return $this->redirectToRoute('app_resume',status:303);
        } finally { $lock->release(); }
    }
    private function owned(string $id): LocalWorkRequest
    {
        return $this->em->getRepository(LocalWorkRequest::class)->findOneBy(['id'=>$id,'user'=>$this->getUser()]) ?? throw $this->createNotFoundException();
    }
    #[Route('/requests/{id}', name:'app_local_result', requirements:['id'=>'[a-f0-9]{32}'], methods:['GET'])]
    public function result(string $id,LocalWork $work): Response
    {
        $job=$this->owned($id);
        return $this->render('local_work/result.html.twig',['job'=>$job,'resultLocale'=>$work->resultLanguage($job),'sourceCatalog'=>LocalSearchSettings::SOURCES]);
    }
    #[Route('/requests/{id}/cv/{index}.pdf', name:'app_local_cv', requirements:['id'=>'[a-f0-9]{32}','index'=>'[0-9]'], methods:['GET'])]
    public function cv(string $id, int $index, CvPdfRenderer $pdf, LocalWork $work): Response
    {
        $job=$this->owned($id); $match=$job->result['matches'][$index]??null;
        if ($job->status!=='completed' || !$match || $match['cv_text']==='') { throw $this->createNotFoundException(); }
        $links=$work->sourceLinks($job);$language=$work->resultLanguage($job);$classified=$job->result['candidate_links']??[];
        $bytes=isset($match['cv_data'])?$pdf->renderStructured($match['cv_data'],$links,$language,$classified):$pdf->renderPrepared($match['cv_text'],$links,$language,$classified);
        return new Response($bytes,200,['Content-Type'=>'application/pdf','Content-Disposition'=>'attachment; filename="worklook-cv-'.($index+1).'.pdf"']);
    }
    #[Route('/requests/{id}/remove', name:'app_local_remove', requirements:['id'=>'[a-f0-9]{32}'], methods:['POST'])]
    public function remove(string $id, Request $request, LockFactory $locks): Response
    {
        $job=$this->owned($id);
        if (!$this->isCsrfTokenValid('local_work_remove_'.$id,$request->request->getString('_token'))) { throw $this->createAccessDeniedException(); }
        $lock=$locks->createLock('local_work_'.$id,60);
        if (!$lock->acquire()) { throw $this->createAccessDeniedException(); }
        try {
            $this->em->wrapInTransaction(function () use ($job): void {
                // Explicit cleanup also covers SQLite connections without FK enforcement.
                $this->em->getConnection()->executeStatement('DELETE FROM admin_cv_notification WHERE request_id=?',[$job->id]);
                $this->em->remove($job);
            });
        } finally { $lock->release(); }
        return $this->redirectToRoute('app_local_requests',status:303);
    }
}
