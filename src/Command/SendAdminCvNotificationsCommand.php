<?php
declare(strict_types=1);
namespace App\Command;

use App\Service\AdminCvNotificationSender;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface,InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name:'app:admin-notifications:send',description:'Deliver pending administrator CV emails with locking, backoff and retry support.')]
final class SendAdminCvNotificationsCommand extends Command
{
    public function __construct(private AdminCvNotificationSender $sender) { parent::__construct(); }
    protected function configure(): void
    {
        $this->addOption('dry-run',null,InputOption::VALUE_NONE)->addOption('limit',null,InputOption::VALUE_REQUIRED,'Maximum emails per batch.','20');
    }
    protected function execute(InputInterface $input,OutputInterface $output): int
    {
        $limit=filter_var($input->getOption('limit'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]]);
        if ($limit===false) { $output->writeln('Limit must be between 1 and 100.');return Command::INVALID; }
        $report=$this->sender->deliver($limit,(bool)$input->getOption('dry-run'));
        $output->writeln(json_encode($report,JSON_THROW_ON_ERROR));
        return $report['failed']?Command::FAILURE:Command::SUCCESS;
    }
}
