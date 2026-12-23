<?php

declare(strict_types=1);

namespace App\Command\Onec;

use App\Service\Onec\OnecStaffSnapshotService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:onec:fetch-staff',
    description: 'Скачивает выгрузку сотрудников из API 1С:ЗУП и сохраняет JSON-снимок в var/onec_staff/',
)]
final class FetchOnecStaffCommand extends Command
{
    public function __construct(
        private readonly OnecStaffSnapshotService $snapshotService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('check-version', null, InputOption::VALUE_NONE, 'Перед выгрузкой проверить доступность /version')
            ->addOption('keep', null, InputOption::VALUE_REQUIRED, 'Сколько последних архивных снимков хранить (0 — не удалять)', '10');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $keepLast = max(0, (int) $input->getOption('keep'));

        try {
            if ($input->getOption('check-version')) {
                $version = $this->snapshotService->checkVersion();
                $io->info(sprintf('API 1С доступен, версия: %s', $version));
            }

            $io->text('Запрашиваю выгрузку сотрудников из 1С...');
            $startedAt = microtime(true);
            $result = $this->snapshotService->fetchAndSave($keepLast);
            $elapsed = microtime(true) - $startedAt;

            $io->success(sprintf(
                'Снимок сохранён за %.2f сек: %d записей (дата выгрузки %s, %.2f МБ).',
                $elapsed,
                $result['count'],
                $result['date'] ?: 'не указана',
                $result['sizeBytes'] / 1024 / 1024,
            ));

            $io->listing([
                'Архивный файл: ' . $result['path'],
                'Актуальный снимок: ' . $result['latestPath'],
            ]);

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }
}
