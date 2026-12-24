<?php

declare(strict_types=1);

namespace Devanox\Core\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Attribute\AsCommand;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\warning;

#[AsCommand(name: 'app:clean-up', description: 'Clean up the application logs')]
#[Description('Clean up the application logs')]
#[Signature('app:clean-up {--days=7 : The number of days to retain old logs} {--dry-run : Run the command without actually modifying or deleting any files}')]
final class CleanUp extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        info(__('core::app.commands.clean_up.starting'));

        if ($this->option('dry-run')) {
            warning(__('core::app.commands.clean_up.dry_run'));
        }

        // delete logs
        $status = $this->clearLogs();

        if ($status === Command::SUCCESS) {
            info(__('core::app.commands.clean_up.completed'));
        }

        return $status;
    }

    private function clearLogs(): int
    {
        $logPath = storage_path('logs');
        $logFiles = File::glob($logPath . '/*.log') ?: [];

        if (empty($logFiles)) {
            info(__('core::app.commands.clean_up.no_logs'));

            return Command::SUCCESS;
        }

        $activeLogs = ['laravel.log', 'browser.log'];
        $clearedSuccessfully = true;

        foreach ($activeLogs as $activeLogFile) {
            $logFilePath = storage_path('logs/' . $activeLogFile);

            if (File::exists($logFilePath)) {
                if ($this->option('dry-run')) {
                    note(__('core::app.commands.clean_up.would_clear', ['file' => $activeLogFile]));
                    $status = true;
                } else {
                    $status = spin(
                        fn (): bool => File::put($logFilePath, '') !== false,
                        __('core::app.commands.clean_up.clearing', ['file' => $activeLogFile]),
                    );

                    if ($status) {
                        info(__('core::app.commands.clean_up.cleared', ['file' => $activeLogFile]));
                    } else {
                        error(__('core::app.commands.clean_up.clear_failed', ['file' => $activeLogFile]));
                    }
                }

                $clearedSuccessfully = $clearedSuccessfully && $status;
            }
        }

        $logFiles = array_filter($logFiles, fn (mixed $file): bool => is_string($file) && ! in_array(basename($file), $activeLogs, true));

        if ($logFiles !== []) {
            $deleteStatus = $this->deleteOldLogs(array_values(array_filter(array_map(strval(...), $logFiles))), (int) $this->option('days'));

            return $clearedSuccessfully && $deleteStatus === Command::SUCCESS
                ? Command::SUCCESS
                : Command::FAILURE;
        }

        return $clearedSuccessfully ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @param  array<int, string>  $logFiles
     */
    private function deleteOldLogs(array $logFiles, int $days = 7): int
    {
        $threshold = now()->subDays($days)->timestamp;
        $deletedFiles = [];

        foreach ($logFiles as $file) {
            if (File::lastModified($file) < $threshold) {
                $deletedFiles[] = $file;
            }
        }

        if ($deletedFiles !== []) {
            if ($this->option('dry-run')) {
                note(__('core::app.commands.clean_up.would_delete_old', ['count' => count($deletedFiles), 'days' => $days]));

                foreach ($deletedFiles as $file) {
                    note('  → ' . basename($file));
                }

                return Command::SUCCESS;
            }

            $success = spin(
                fn () => File::delete($deletedFiles),
                __('core::app.commands.clean_up.deleting_old', ['count' => count($deletedFiles), 'days' => $days]),
            );

            if ($success) {
                info(__('core::app.commands.clean_up.deleted_old', ['count' => count($deletedFiles)]));
            } else {
                error(__('core::app.commands.clean_up.delete_old_failed'));
            }

            return $success ? Command::SUCCESS : Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
