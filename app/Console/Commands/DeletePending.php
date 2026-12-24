<?php

namespace App\Console\Commands;

use App\Models\Banhist;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

class DeletePending extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'delete:pending';

    /**
     * The console command description.
     */
    protected $description = 'Delete pending user';

    /**
     * Удаляет не активированные аккаунты
     */
    public function handle(): int
    {
        if (UserService::isEmailConfirm()) {
            $users = User::query()
                ->where('level', User::PENDED)
                ->where('created_at', '<', now()->subDay())
                // Побывавших в бане не трогаем: сутки с регистрации прошли, пока ссылка из письма не работала.
                // Удалить их можно вручную в списке ожидающих
                ->whereNotIn('id', Banhist::query()->select('user_id'))
                ->get();

            foreach ($users as $user) {
                $user->delete();
            }
        } else {
            User::query()
                ->where('level', User::PENDED)
                ->update([
                    'level'         => User::USER,
                    'confirm_token' => null,
                ]);
        }

        $this->info('Pending user successfully deleted.');

        return SymfonyCommand::SUCCESS;
    }
}
