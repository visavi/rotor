<?php

namespace App\Console\Commands;

use App\Services\ModuleCheckService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

class ModuleCheck extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'module:check {name : Имя модуля, например Notes}';

    /**
     * The console command description.
     */
    protected $description = 'Check a module for typical mistakes before enabling it';

    /**
     * Execute the console command.
     */
    public function handle(ModuleCheckService $checker): int
    {
        /** @var string $name */
        $name = $this->argument('name');

        $issues = $checker->check($name);
        $errors = array_filter($issues, static fn (array $issue): bool => $issue['error']);

        // Простые строки без рамок: вывод копируют в чат и читают агенты
        foreach ([...$errors, ...array_diff_key($issues, $errors)] as $issue) {
            $this->output->writeln($issue['error'] ? '<fg=red>ОШИБКА</>' : '<fg=yellow>ВНИМАНИЕ</>');
            $this->line('  ' . $issue['place']);
            $this->line('  ' . $issue['message']);
        }

        if ($errors) {
            $this->line(sprintf('Ошибок: %d, предупреждений: %d. Исправьте ошибки и запустите проверку снова', count($errors), count($issues) - count($errors)));

            return SymfonyCommand::FAILURE;
        }

        $this->line($issues
            ? sprintf('Ошибок нет, предупреждений: %d', count($issues))
            : sprintf('Модуль %s: замечаний нет', $name));

        return SymfonyCommand::SUCCESS;
    }
}
