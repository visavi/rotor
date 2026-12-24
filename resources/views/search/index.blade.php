@extends('layout')

@section('title', $query ? __('main.search_results', ['query' => $query]) : __('index.search'))
@section('description', $query ? __('main.search_results', ['query' => $query]) : setting('description'))
@section('header')
    <h1>{{ __('index.search') }}</h1>
@stop

@section('breadcrumb')
    <nav>
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="{{ route('home') }}"><i class="fas fa-home"></i></a></li>
            <li class="breadcrumb-item active">{{ __('index.search') }}</li>
        </ol>
    </nav>
@stop

@section('content')
    <div class="section-form mb-3 shadow">
        <form action="{{ route('search') }}" method="get" id="search-form">
            <div class="input-group mb-3">
                <input type="search" class="form-control" id="query" name="query" minlength="3" maxlength="64" placeholder="{{ __('main.search') }}..." value="{{ $query }}" required>
                <button class="btn btn-primary">{{ __('main.search') }}</button>
            </div>

            <!-- Блок фильтров -->
            <div class="row g-2">
                <div class="col-md-6">
                    <label for="type" class="form-label">{{ __('main.where_to_look') }}:</label>
                    <select id="type" class="form-select" name="type" onchange="this.form.submit()">
                        <option value="">{{ __('main.everywhere') }}</option>
                        @foreach($types as $typeKey => $typeName)
                            <option value="{{ $typeKey }}" {{ $type === $typeKey ? 'selected' : '' }}>{{ $typeName }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-6">
                    <label for="sort" class="form-label">{{ __('main.sort') }}:</label>
                    <select id="sort" class="form-select" name="sort" onchange="this.form.submit()">
                        <option value="relevance" {{ $sort === 'relevance' ? 'selected' : '' }}>{{ __('main.relevance') }}</option>
                        <option value="date" {{ $sort === 'date' ? 'selected' : '' }}>{{ __('main.new_first') }}</option>
                        <option value="date_asc" {{ $sort === 'date_asc' ? 'selected' : '' }}>{{ __('main.old_first') }}</option>
                    </select>
                </div>
            </div>
        </form>
    </div>

    @if ($query)
        <h2>{{ __('main.search_results', ['query' => $query]) }}</h2>

        <p>{{ __('main.total_found') }}: {{ $posts->total() }}</p>
    @endif

    @if ($posts->isNotEmpty())
        {{-- Обёртка укорачивает превью найденного: шаблоны результатов приходят и из модулей --}}
        <div class="search-results">
            @foreach($posts as $post)
                @php
                    $post = $post->relate;
                @endphp

                @if ($post)
                    @includeIf(\App\Support\Registry::$search[$post->getMorphClass()]['view'] ?? 'search._' . $post->getMorphClass())
                @endif
            @endforeach
        </div>

        {{ $posts->links() }}
    @endif
@stop

@push('scripts')
    <script type="module">
        const query = new URLSearchParams(window.location.search).get('query');

        if (query) {
            // Спецсимволы ищутся как есть, иначе запрос со скобкой ломал выражение
            const words = [...new Set(query.split(/\s+/).filter(word => word.length >= 3))]
                .map(word => word.replace(/[.*+?^$()|[\]{}\\]/g, '\\$&'));

            if (words.length > 0) {
                const regex = new RegExp('(' + words.join('|') + ')', 'gi');

                document.querySelectorAll('.section').forEach(function (el) {
                    const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
                    const nodes = [];

                    while (walker.nextNode()) {
                        nodes.push(walker.currentNode);
                    }

                    // Меняются только текстовые узлы: пересборка innerHTML превращала
                    // содержимое атрибутов в разметку
                    nodes.forEach(function (node) {
                        const parts = node.data.split(regex);

                        if (parts.length === 1 || node.parentElement.closest('script, style, textarea')) {
                            return;
                        }

                        node.replaceWith(...parts.map(function (part, index) {
                            if (index % 2 === 0) {
                                return part;
                            }

                            const mark = document.createElement('mark');
                            mark.textContent = part;

                            return mark;
                        }));
                    });
                });
            }
        }
    </script>
@endpush
