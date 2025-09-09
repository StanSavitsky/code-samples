<?php

namespace App\Service;

use App\Entity\PpghoWaybillStatus;
use App\Factory\WaybillEntityFactory;
use App\Repository\EmailAccountRepository;
use Doctrine\ORM\EntityManagerInterface;
use PhpImap\Exceptions\ConnectionException;
use PhpImap\IncomingMail;
use PhpImap\Mailbox;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

class EmailService
{
  private LoggerInterface $logger;
  private WaybillService $waybillService;
  private EmailAccountRepository $emailAccountRepository;
  private EntityManagerInterface $entityManager;

  public function __construct(
    LoggerInterface        $logger,
    WaybillService    $waybillService,
    EmailAccountRepository $emailAccountRepository,
    EntityManagerInterface $entityManager
  )
  {
    $this->logger = $logger;
    $this->waybillService = $waybillService;
    $this->emailAccountRepository = $emailAccountRepository;
    $this->entityManager = $entityManager;
  }

  public function processNewEmails(string $emailLogin): void
  {
    $emailAccount = $this->emailAccountRepository->findOneByLogin($emailLogin);

    if (!$emailAccount) {
      $this->logger->warning(sprintf('Не найден email-аккаунт "%s".', $emailLogin));
      return;
    }

    $host = $emailAccount->getHost();
    $port = $emailAccount->getPort();
    $encryptionType = $emailAccount->getEncryption();
    $username = $emailAccount->getLogin();
    $password = $emailAccount->getPassword();

    // Максимальное количество попыток подключения
    $maxRetries = 3;
    $attempt = 1;
    $mailbox = null;

    do {
      try {
        $encryption = ($encryptionType === 'ssl') ? '/ssl' : (($encryptionType === 'tls') ? '/tls' : '');
        $serverString = '{' . $host . ':' . $port . $encryption . '}INBOX';

        $mailbox = new Mailbox(
          $serverString,
          $username,
          $password,
          __DIR__,
          'UTF-8'
        );

        $this->logger->info(sprintf('Успешное подключение к серверу IMAP: %s', $serverString));
        break;

      } catch (ConnectionException $e) {
        $this->logger->warning(sprintf('Ошибка подключения IMAP (попытка %d/%d): %s', $attempt, $maxRetries, $e->getMessage()));
        sleep(2);
        $attempt++;
      }

    } while ($attempt <= $maxRetries);

    if (!$mailbox) {
      $this->logger->warning(sprintf('Не удалось подключиться к серверу IMAP после %d попыток', $maxRetries));
      return;
    }

    try {
      // Ищем все письма в почте (ALL). Если нужно только непрочитанные, то изменить на UNSEEN
      $messagesIds = $mailbox->searchMailbox('ALL');

      $waybillEntityFactory = new WaybillEntityFactory();
      $loadStatus = $waybillEntityFactory->createEntity($emailAccount->getEntity());

      $existingDates = $this->entityManager
        ->createQueryBuilder()
        ->select('ls.emailDatetime')
        ->from($loadStatus::class, 'ls')
        ->where('ls.deletedAt IS NULL')
        ->getQuery()
        ->getScalarResult();

      foreach ($messagesIds as $messageId) {
        $loadUuid = Uuid::v7();
        $loadStatus->setLoadStart(new \DateTimeImmutable());
        $loadStatus->setCreatedAt(new \DateTimeImmutable());
        $loadStatus->setLoadId($loadUuid);

        /** @var IncomingMail $message */
        $message = $mailbox->getMail($messageId);

        $emailDatetime = (new \DateTimeImmutable($message->date))->setTimezone(new \DateTimeZone('Europe/Moscow'));
        $loadStatus->setEmailDatetime($emailDatetime);

        $existingDatesArray = array_column($existingDates, 'emailDatetime');
        $emailDatetimeString = $emailDatetime->format('Y-m-d H:i:s');

        // Проверка наличия вложений
        if (empty($message->getAttachments())) {
          continue;
        }

        // Проверяем, было ли импортировано ранее письмо с такой датой
        if (in_array($emailDatetimeString, $existingDatesArray)) {
          continue;
        }

        $rowsProcessedTotal = 0;

        $tempDir = sys_get_temp_dir();

        foreach ($message->getAttachments() as $attachment) {
          $this->logger->info(sprintf('Найдено вложение: %s', $attachment->name));
          $originalFileName = $attachment->name;

          if (str_ends_with(strtolower($attachment->name), '.xlsx')) {
            $tempFile = tempnam($tempDir, 'email_import_');
            file_put_contents($tempFile, $attachment->getContents());

            $this->logger->info(sprintf('Сохраняем временный файл в директорию: %s', $tempDir));

            // В зависимости от содержимого поля email_account.entity переключаем парсер
            try {
              switch (true) {
                case $loadStatus instanceof WaybillStatus:
                  $rowsProcessed = $this->waybillService->parseAndSaveData(
                    $tempFile,
                    $emailDatetime,
                    $originalFileName,
                    $loadUuid
                  );
                  break;
                default:
                  $this->logger->warning('Не определено entity.');
                  break;
              }
              $rowsProcessedTotal += $rowsProcessed;
            } finally {
              unlink($tempFile);
              unset($tempFile);
            }
            $rowsProcessedTotal += $rowsProcessed;

            $this->logger->info(sprintf('Успешно обработано и сохранено %s', $attachment->name));
          } else {
            $this->logger->warning(sprintf('Пропускаем вложение %s, т.к. оно имеет формат отличный от XLSX.', $attachment->name));
          }
          unset($attachment);
        }

        $loadStatus->setLoadEnd(new \DateTimeImmutable());
        $loadStatus->setRowsProcessed($rowsProcessedTotal);

        try {
          $this->entityManager->persist($loadStatus);
          $this->entityManager->flush();
          $this->entityManager->clear();
          $this->logger->info(sprintf('Статус загрузки сохранен: %s', $loadStatus->getId()));
        } catch (\Exception $e) {
          $this->logger->warning(
            sprintf(
              'Ошибка сохранения статуса загрузки: %s',
              $e->getMessage()
            ),
            [
              'exception' => $e,
              'loadStatus' => $loadStatus
            ]
          );
        }
        unset($message);
      }
    } catch (ConnectionException $e) {
      $this->logger->warning(
        sprintf(
          'Ошибка подключения IMAP: %s',
          $e->getMessage()
        ),
        [
          'exception' => $e
        ]
      );
    } catch (\Exception $e) {
      $this->logger->warning(
        sprintf(
          'Критическая ошибка обработки писем: %s',
          $e->getMessage()
        ),
        [
          'exception' => $e
        ]
      );
    } finally {
      if ($mailbox) {
        try {
          $mailbox->disconnect();
          $this->logger->info('Успешное отключение от IMAP сервера');
        } catch (\Exception $e) {
          $this->logger->warning(
            sprintf(
              'Ошибка при отключении от IMAP сервера: %s',
              $e->getMessage()
            ),
            [
              'exception' => $e
            ]
          );
        }
      }
    }
  }
}
