{{-- Числа на статусах считает скрипт из _filter по карточкам выбранного раздела --}}
<ul class="nav nav-pills mb-3">
    @foreach (['modules' => ['fa-cubes', __('index.modules')], 'languages' => ['fa-language', __('admin.modules.languages')]] as $group => [$icon, $title])
        <li class="nav-item">
            <button type="button" class="nav-link{{ $loop->first ? ' active' : '' }}" data-module-group="{{ $group }}">
                <i class="fas {{ $icon }}"></i> {{ $title }}
            </button>
        </li>
    @endforeach
</ul>

<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <button class="btn btn-sm btn-primary active" data-module-filter data-filter="all" data-class-active="btn-primary" data-class-idle="btn-outline-primary">{{ __('main.all') }} <span class="badge bg-white text-primary" data-filter-count></span></button>
    <button class="btn btn-sm btn-outline-success" data-module-filter data-filter="installed" data-class-active="btn-success" data-class-idle="btn-outline-success">{{ __('main.installed') }} <span class="badge bg-success" data-filter-count></span></button>
    <button class="btn btn-sm btn-outline-secondary" data-module-filter data-filter="disabled" data-class-active="btn-secondary" data-class-idle="btn-outline-secondary">{{ __('main.disabled') }} <span class="badge bg-warning text-dark" data-filter-count></span></button>
    <button class="btn btn-sm btn-outline-danger" data-module-filter data-filter="not-installed" data-class-active="btn-danger" data-class-idle="btn-outline-danger">{{ __('main.not_installed') }} <span class="badge bg-danger" data-filter-count></span></button>

    @if (request()->routeIs('admin.modules.marketplace'))
        <a href="{{ route('admin.modules.marketplace', ['refresh' => 1]) }}" class="btn btn-sm btn-outline-secondary ms-auto">
            <i class="fas fa-sync-alt"></i> {{ __('main.refresh') }}
        </a>
    @endif
</div>
