<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Models\ModuleRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ModuleRegistryController extends AdminController
{
    public function index(): View
    {
        $registries = ModuleRegistry::query()->orderByDesc('created_at')->get();

        return view('admin/modules/registries', compact('registries'));
    }

    public function store(Request $request): RedirectResponse
    {
        $url = $request->string('url')->trim()->value();

        if (! ModuleRegistry::isSecureUrl($url)) {
            return redirect()->route('admin.registries.index')
                ->with('danger', __('admin.registries.invalid_url'));
        }

        if (ModuleRegistry::query()->where('url', $url)->exists()) {
            return redirect()->route('admin.registries.index')
                ->with('danger', __('admin.registries.already_exists'));
        }

        $registry = ModuleRegistry::query()->create([
            'url' => $url,
        ]);

        $registry->fetch(force: true);

        return $registry->fetchFailed
            ? redirect()->route('admin.registries.index')
                ->with('danger', __('admin.registries.registry_fetch_failed'))
            : redirect()->route('admin.registries.index')
                ->with('success', __('admin.registries.registry_success_added'));
    }

    public function refresh(int $id): RedirectResponse
    {
        $registry = ModuleRegistry::query()->findOrFail($id);

        if (! ModuleRegistry::isSecureUrl($registry->url)) {
            return redirect()->route('admin.registries.index')
                ->with('danger', __('admin.registries.insecure_url'));
        }

        // С очередью ответ приходит сразу, результат опроса появится на странице
        // после прохода воркера. Без неё реестр опрашивается как прежде
        if ($registry->queueFetch()) {
            return redirect()->route('admin.registries.index')
                ->with('success', __('admin.registries.registry_refresh_queued'));
        }

        $registry->fetch(force: true);

        return $registry->fetchFailed
            ? redirect()->route('admin.registries.index')
                ->with('danger', __('admin.registries.registry_fetch_failed'))
            : redirect()->route('admin.registries.index')
                ->with('success', __('admin.registries.registry_success_refreshed'));
    }

    public function toggle(int $id): RedirectResponse
    {
        $registry = ModuleRegistry::query()->findOrFail($id);
        $registry->update(['active' => ! $registry->active]);

        return redirect()->route('admin.registries.index');
    }

    public function destroy(int $id): RedirectResponse
    {
        ModuleRegistry::query()->findOrFail($id)->delete();

        return redirect()->route('admin.registries.index')
            ->with('success', __('admin.registries.registry_success_deleted'));
    }
}
