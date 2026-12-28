<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Models\User;
use Illuminate\View\View;

class BanlistController extends AdminController
{
    /**
     * Главная страница
     */
    public function index(): View
    {
        $users = User::query()
            ->where('level', User::BANNED)
            ->where(static fn ($query) => $query->whereNull('timeban')->orWhere('timeban', '>', now()))
            ->orderBy('timeban')
            ->orderBy('id')
            ->with('lastBan')
            ->paginate(setting('reglist'));

        return view('admin/banlists/index', compact('users'));
    }
}
