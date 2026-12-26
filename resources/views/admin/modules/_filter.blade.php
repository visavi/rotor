@push('scripts')
    <script>
        (function () {
            const list = document.querySelector('[data-module-list]');
            if (! list) {
                return;
            }

            const empty   = document.querySelector('[data-module-empty]');
            const search  = document.querySelector('[data-module-search]');
            const sort    = document.querySelector('[data-module-sort]');
            const buttons = Array.from(document.querySelectorAll('[data-module-filter]'));
            const groups  = Array.from(document.querySelectorAll('[data-module-group]'));
            const cards   = Array.from(list.querySelectorAll('[data-module-card]'));
            // Сортировка по умолчанию — выбранная в разметке, её в адрес не пишем.
            // Не sort.value: Firefox при перезагрузке восстанавливает прошлый выбор
            const defaultSort = sort ? (Array.from(sort.options).find(o => o.defaultSelected) ?? sort.options[0]).value : 'name';
            let statusFilter = 'all';
            let groupFilter = 'modules';

            let clearBtn = null;
            if (search) {
                clearBtn = document.createElement('button');
                clearBtn.type = 'button';
                clearBtn.className = 'btn btn-outline-secondary';
                clearBtn.innerHTML = '<i class="fas fa-times"></i>';
                clearBtn.hidden = true;
                search.parentNode.appendChild(clearBtn);

                clearBtn.addEventListener('click', function () {
                    search.value = '';
                    search.focus();
                    applyFilters();
                    writeHash();
                });
            }

            function setActiveButton(filter) {
                buttons.forEach(b => {
                    const isActive = b.dataset.filter === filter;
                    b.classList.toggle('active', isActive);
                    if (b.dataset.classActive) {
                        b.classList[isActive ? 'add' : 'remove'](...b.dataset.classActive.split(' '));
                    }
                    if (b.dataset.classIdle) {
                        b.classList[isActive ? 'remove' : 'add'](...b.dataset.classIdle.split(' '));
                    }
                });
            }

            // Числа на статусах — внутри выбранного раздела
            function setActiveGroup(group) {
                groupFilter = group;

                groups.forEach(g => g.classList.toggle('active', g.dataset.moduleGroup === group));

                buttons.forEach(b => {
                    b.querySelector('[data-filter-count]').textContent = cards.filter(card => card.dataset.group === group
                        && (b.dataset.filter === 'all' || card.dataset.status === b.dataset.filter)).length;
                });
            }

            function applyFilters() {
                const query = search ? search.value.trim().toLowerCase() : '';
                let visible = 0;

                cards.forEach(card => {
                    const okStatus = statusFilter === 'all' || card.dataset.status === statusFilter;
                    const okSearch = query === '' || (card.dataset.search || '').includes(query);
                    // Поиск идёт по обоим разделам: язык находится и из «Модулей»
                    const okGroup  = query !== '' || card.dataset.group === groupFilter;
                    const show = okStatus && okSearch && okGroup;
                    card.classList.toggle('d-none', !show);
                    if (show) visible++;
                });

                if (empty) {
                    empty.classList.toggle('d-none', visible > 0);
                }

                if (clearBtn) {
                    clearBtn.hidden = query === '';
                }
            }

            function applySort() {
                if (! sort) {
                    return;
                }

                const mode = sort.value;
                const sorted = cards.slice().sort((a, b) => {
                    if (mode === 'released') {
                        // Без даты (релиз до появления поля) — в конец, там по названию
                        const da = a.dataset.released || '';
                        const db = b.dataset.released || '';
                        if (da === '' || db === '') {
                            return da === db
                                ? (a.dataset.name || '').localeCompare(b.dataset.name || '')
                                : (da === '' ? 1 : -1);
                        }
                        return db.localeCompare(da);
                    }
                    if (mode === 'version') {
                        return (b.dataset.version || '').localeCompare(a.dataset.version || '', undefined, { numeric: true });
                    }
                    if (mode === 'status') {
                        const s = (a.dataset.sortStatus || 0) - (b.dataset.sortStatus || 0);
                        return s !== 0 ? s : (a.dataset.name || '').localeCompare(b.dataset.name || '');
                    }
                    return (a.dataset.name || '').localeCompare(b.dataset.name || '');
                });

                sorted.forEach(card => list.appendChild(card));
            }

            function writeHash() {
                const params = new URLSearchParams();
                if (groupFilter !== 'modules') {
                    params.set('g', groupFilter);
                }
                if (statusFilter !== 'all') {
                    params.set('f', statusFilter);
                }
                if (search && search.value.trim()) {
                    params.set('q', search.value.trim());
                }
                if (sort && sort.value !== defaultSort) {
                    params.set('s', sort.value);
                }

                const hash = params.toString();
                history.replaceState(null, '', hash ? '#' + hash : location.pathname + location.search);
            }

            function readHash() {
                const params = new URLSearchParams(location.hash.replace(/^#/, ''));
                if (groups.some(g => g.dataset.moduleGroup === params.get('g'))) {
                    groupFilter = params.get('g');
                }
                if (params.has('f')) {
                    statusFilter = params.get('f');
                }
                if (search && params.has('q')) {
                    search.value = params.get('q');
                }
                if (sort && params.has('s')) {
                    sort.value = params.get('s');
                }
            }

            groups.forEach(btn => {
                btn.addEventListener('click', function () {
                    // Поиск идёт по обоим разделам, с ним выбор раздела ничего бы не менял
                    if (search) {
                        search.value = '';
                    }
                    setActiveGroup(this.dataset.moduleGroup);
                    applyFilters();
                    writeHash();
                });
            });

            buttons.forEach(btn => {
                btn.addEventListener('click', function () {
                    statusFilter = this.dataset.filter;
                    setActiveButton(statusFilter);
                    applyFilters();
                    writeHash();
                });
            });

            if (search) {
                search.addEventListener('input', function () {
                    applyFilters();
                    writeHash();
                });
            }

            if (sort) {
                sort.addEventListener('change', function () {
                    applySort();
                    writeHash();
                });
            }

            readHash();
            setActiveGroup(groupFilter);
            setActiveButton(statusFilter);
            applySort();
            applyFilters();
        })();
    </script>
@endpush
