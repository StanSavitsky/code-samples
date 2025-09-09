<?php

namespace App\Command;

use App\Service\EmailService;
use App\Service\TempFileService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:email-process', description: 'Парсинг писем для указанного почтового аккаунта в БД')]
class EmailProcessCommand extends Command
{
  //app:email-process --account=
  private EmailService $emailService;
  private LoggerInterface $logger;
  private TempFileService $tempFileService;
  private const SERVICE_DIR = '/src/Service';

  public function __construct(EmailService $emailService, LoggerInterface $logger, TempFileService $tempFileService)
  {
    parent::__construct();
    $this->emailService = $emailService;
    $this->logger = $logger;
    $this->tempFileService = $tempFileService;
  }

  protected function configure(): void
  {
    $this
      ->setDescription('Обработка писем конкретного аккаунта')
      ->addOption(
        'account',
        null,
        InputArgument::OPTIONAL,
        'Логин почтового аккаунта'
      );
  }

  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $account = $input->getOption('account');

    if (!$account) {
      $this->logger->debug('Нужно указать логин почтового аккаунта через параметр --account={login}.');

      return Command::FAILURE;
    }

    try {
      $this->emailService->processNewEmails($account);
      $this->logger->info(sprintf('Успешно обработаны письма для аккаунта: %s', $account));

      return Command::SUCCESS;
    } catch (\Exception $e) {
      $this->logger->debug(sprintf('Ошибка при обработке писем для аккаунта %s: %s', $account, $e->getMessage()));

      return Command::FAILURE;
    }
  }
}
