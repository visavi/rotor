<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Models\Search;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\View\View;

class SearchController extends AdminController
{
    /**
     * Главная страница
     */
    public function index(): View
    {
        $search = Search::query()
            ->selectRaw('relate_type, count(*) as cnt')
            ->groupBy('relate_type')
            ->get();

        // Не отдельным count(*): InnoDB читал бы ради него весь второй индекс
        $count = $search->sum('cnt');

        return view('admin/search/index', compact('count', 'search'));
    }

    /**
     * Импорт
     */
    public function import(): RedirectResponse
    {
        Artisan::call('search:import');

        return redirect()->route('admin.search.index')
            ->with('success', __('main.records_added_success'));
    }
}
