<?php
declare(strict_types=1);
namespace App\EventSubscriber;

use App\Service\AdminCvInbox;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class AdminCvInboxSubscriber implements EventSubscriberInterface
{
    public function __construct(private AdminCvInbox $inbox,private AuthorizationCheckerInterface $authorization) {}
    public static function getSubscribedEvents(): array { return [KernelEvents::CONTROLLER=>'counter']; }
    public function counter(ControllerEvent $event): void
    {
        if (!$event->isMainRequest() || !str_starts_with((string)$event->getRequest()->attributes->get('_route'),'app_')) { return; }
        if ($event->getRequest()->attributes->get('_route')==='app_admin_notifications_count') { return; }
        if ($this->authorization->isGranted('ROLE_ADMIN')) { $event->getRequest()->attributes->set('_admin_cv_unread',$this->inbox->unread()); }
    }
}
