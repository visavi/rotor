import * as bootstrap from 'bootstrap'
import { __ } from './translate.js'
import { ajax } from './ajax.js'
import { confirm, hideDialog, showDialog } from './dialogs.js'
import { copyPool, pastedFiles, placeMedia, renderFile, uploadFiles } from './attachments.js'
import { notyf, fancybox, fancyCarousel, fancyCarouselPlugins } from './globals.js'
import './tiptap-editor.js'
import './sortable-list.js'

// Уведомления зовут из разметки: inline-скрипты шаблонов и модулей делают
// notyf.error(...) прямо на странице. Остальные библиотеки нужны только здесь
window.notyf = notyf

// Высота липкой шапки — на неё сдвигается скролл к якорю, иначе цель уходит под шапку
function getNavbarHeight() {
    let max = 0
    document.querySelectorAll('.app-header, .app-topnav').forEach(el => {
        max = Math.max(max, el.getBoundingClientRect().bottom)
    })
    if (!max) {
        // Сторонняя тема без классов ядра: шапкой считается широкий fixed-блок,
        // прижатый к верху; условия отсекают кнопку «наверх», сайдбар и модалки
        document.querySelectorAll('body > *, body > * > *').forEach(el => {
            if (window.getComputedStyle(el).position === 'fixed') {
                const rect = el.getBoundingClientRect()
                if (rect.top >= 0 && rect.top < 5 && rect.bottom > 0
                    && rect.bottom < window.innerHeight * 0.5
                    && rect.width > window.innerWidth * 0.5) {
                    max = Math.max(max, rect.bottom)
                }
            }
        })
    }
    return max
}

// Прокрутка к элементу с поправкой на липкую шапку. Свой scroll-margin-top цель
// задаёт, когда над ней есть что показать — например переключатель вкладок
function scrollToElement(el, behavior = 'smooth') {
    const margin = parseFloat(getComputedStyle(el).scrollMarginTop) || 0
    const offset = Math.max(getNavbarHeight(), margin)

    window.scrollTo({ top: el.getBoundingClientRect().top + window.scrollY - offset, behavior })
}

// Длинные тексты сворачиваются до --short-view-max, но кнопка нужна только когда
// скрыто заметно много. Высота блока меняется после разметки (картинки, шрифты,
// поворот экрана), поэтому решение пересматривает ResizeObserver, а не таймер
const shortViewObserver = new ResizeObserver(entries => {
    entries.forEach(entry => queueShortView(entry.target))
})

const shortViewQueue = new Set()
let shortViewFrame = null

// Пачка картинок догружается лавиной — пересчитываем одним проходом.
// Таймер, а не requestAnimationFrame: в фоновой вкладке кадры не идут,
// и пост оставался бы обрезанным без кнопки до переключения на вкладку
function queueShortView(el) {
    shortViewQueue.add(el)
    if (shortViewFrame) {
        return
    }

    shortViewFrame = setTimeout(() => {
        shortViewFrame = null
        const queue = [...shortViewQueue]
        shortViewQueue.clear()
        updateShortViews(queue)
    }, 50)
}

function createShortViewButton(el) {
    const btn = document.createElement('button')
    btn.type = 'button'
    btn.className = 'btn btn-sm btn-adaptive mt-2 short-view-toggle'
    btn.textContent = __('buttons.show_full')
    btn.addEventListener('click', function () {
        el.classList.add('expanded')
        el.classList.remove('clamped')
        shortViewObserver.unobserve(el)
        btn.remove()
    })

    return btn
}

// Сначала замеряем все блоки, потом меняем DOM: замер после правки
// заставляет браузер пересчитывать вёрстку заново на каждый пост
function updateShortViews(elements) {
    const measured = elements
        .filter(el => el.isConnected && !el.classList.contains('expanded'))
        .map(el => {
            // scrollHeight отдаёт полную высоту содержимого и в свёрнутом виде
            const maxHeight = parseFloat(getComputedStyle(el).getPropertyValue('--short-view-max')) || 0

            return { el, isLong: maxHeight > 0 && el.scrollHeight - maxHeight > 100 }
        })

    measured.forEach(({ el, isLong }) => {
        const btn = el.nextElementSibling?.classList.contains('short-view-toggle') ? el.nextElementSibling : null

        if (isLong) {
            el.classList.add('clamped')
            if (!btn) {
                el.after(createShortViewButton(el))
            }
        } else {
            el.classList.remove('clamped')
            btn?.remove()
        }
    })
}

function initShortView(container = document) {
    const elements = [...container.querySelectorAll('.section-content.short-view:not(.expanded)')]
        .filter(el => !el.dataset.shortView)

    updateShortViews(elements)

    elements.forEach(el => {
        el.dataset.shortView = '1'
        shortViewObserver.observe(el)
    })
}

function initTags(Tags) {
    // Свободный ввод с подсказками: адрес поиска и лимит задаются через data-server и data-max
    Tags.init('.input-tag', {
        allowNew: true,
        liveServer: true,
        clearEnd: true,
        allowClear: true,
        suggestionsThreshold: 2,
        separator: [','],
        addOnBlur: true,
    })

    // Выбор пользователей, адрес поиска задается через data-server
    Tags.init('.input-user', {
        allowNew: false,
        liveServer: true,
        clearEnd: true,
        allowClear: true,
        suggestionsThreshold: 2,
        max: 10,
        // Ищем и по логину, и по имени, иначе список фильтруется только по логину
        searchFields: ['login', 'name'],
        // В подсказках показываем «логин — имя», как в упоминаниях tiptap
        onRenderItem: (item, label, inst) => {
            const text = item.name && item.name !== item.login ? `${item.login} — ${item.name}` : item.login

            return inst.config('sanitizer')(text)
        },
    })
}

function applyMask(el, mask) {
    el.addEventListener('input', function () {
        const digits = el.value.replace(/\D/g, '')
        let result = ''
        let di = 0
        for (let i = 0; i < mask.length && di < digits.length; i++) {
            result += mask[i] === '0' ? digits[di++] : mask[i]
        }
        el.value = result
    })
}

document.addEventListener('DOMContentLoaded', function () {
    // Флеш-сообщения сервера: гаснут сами, как ответы ajax — поля с ошибками
    // и так подписаны в форме
    const flashTypes = { success: 'success', info: 'info', warning: 'warning', danger: 'error' }

    // «Назад/вперёд» достаёт страницу из кеша браузера вместе со старым флешем,
    // а сообщение уже было показано. Свежий ответ сервера флеш второй раз не отдаёт
    const fromHistory = performance.getEntriesByType('navigation')[0]?.type === 'back_forward'

    document.querySelectorAll('.js-flash').forEach(el => {
        if (fromHistory) {
            el.remove()

            return
        }

        Object.entries(JSON.parse(el.textContent)).forEach(([status, messages]) => {
            // Экранирует сам notyf (globals.js): перенос строки станет <br>
            notyf.open({ type: flashTypes[status] ?? 'info', message: messages.join('\n') })
        })

        el.remove()
    })

    document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => {
        // Иконке без текста Bootstrap ставит aria-label из подсказки,
        // а у span без роли этот атрибут запрещён: читалка его пропустит
        if (el.matches('span, i, div') && !el.hasAttribute('role') && !el.textContent.trim()) {
            el.setAttribute('role', 'img')
        }

        new bootstrap.Tooltip(el)
    })

    // Вкладки переживают перезагрузку: форма с ошибкой уводит на ту же страницу,
    // и без этого пользователь оказался бы на первой вкладке, не увидев, где ошибка
    const tabs = document.querySelectorAll('[data-tabs] [data-bs-toggle="tab"]')

    if (tabs.length) {
        const showTab = target => {
            const trigger = [...tabs].find(tab => tab.dataset.bsTarget === target)

            if (trigger) bootstrap.Tab.getOrCreateInstance(trigger).show()
        }

        // Ошибка валидации важнее сохранённой вкладки: открываем ту, где она случилась
        const invalid = document.querySelector('[data-tabs] .tab-pane .is-invalid')

        if (invalid) {
            showTab('#' + invalid.closest('.tab-pane').id)
        } else if (location.hash) {
            showTab(location.hash)
        }

        // Адрес с вкладкой можно сохранить и переслать, история браузера не засоряется
        tabs.forEach(tab => {
            tab.addEventListener('shown.bs.tab', () => history.replaceState(null, '', tab.dataset.bsTarget))
        })
    }

    // Полоса вкладок на мобиле листается вбок: выбранная не должна остаться за краем.
    // scrollIntoView не годится — он двигает и саму страницу
    const revealTab = tab => {
        const strip = tab.closest('.nav-tabs')
        strip.scrollLeft = tab.offsetLeft - (strip.clientWidth - tab.offsetWidth) / 2
    }

    document.querySelectorAll('.nav-tabs .nav-link.active').forEach(revealTab)
    document.querySelectorAll('.nav-tabs [data-bs-toggle="tab"]').forEach(tab => {
        tab.addEventListener('shown.bs.tab', () => revealTab(tab))
    })

    const colorpicker = document.querySelector('.colorpicker')
    const colorpickerAddon = document.querySelector('.colorpicker-addon')
    if (colorpicker && colorpickerAddon) {
        colorpicker.addEventListener('input', () => colorpickerAddon.value = colorpicker.value)
        colorpickerAddon.addEventListener('input', () => colorpicker.value = colorpickerAddon.value)
    }

    document.querySelectorAll('.phone').forEach(el => applyMask(el, '+0 000 000-00-00-00'))
    document.querySelectorAll('.birthday').forEach(el => applyMask(el, '00.00.0000'))

    const scrollupBtn = document.querySelector('.scrollup')
    if (scrollupBtn) {
        window.addEventListener('scroll', function () {
            const visible = window.scrollY > 200
            scrollupBtn.style.opacity = visible ? '1' : '0'
            scrollupBtn.style.pointerEvents = visible ? 'auto' : 'none'
        })
        scrollupBtn.addEventListener('click', function () {
            window.scrollTo({ top: 0, behavior: 'smooth' })
            return false
        })
    }

    document.querySelector('.js-messages-block')?.addEventListener('show.bs.dropdown', function () {
        getNewMessages()
    })

    // Для сторонних тем с одной иконкой #theme-icon-active. Темы ядра выводят
    // солнце и луну сразу, а видимую выбирает CSS по data-bs-theme — без мигания.
    // Меняются только классы солнца и луны: размер иконки у каждой темы свой
    function syncThemeIcon() {
        const isDark = document.documentElement.getAttribute('data-bs-theme') === 'dark'
        const themeIcon = document.getElementById('theme-icon-active')
        themeIcon?.classList.toggle('fa-moon', isDark)
        themeIcon?.classList.toggle('fa-sun', !isDark)
    }

    function setTheme(theme) {
        document.documentElement.setAttribute('data-bs-theme', theme)
        syncThemeIcon()
        ajax({ type: 'POST', url: '/ajax/set-theme', data: { theme } })
    }

    // Без выбранной темы сервер рисует солнце, а системную тему выставил скрипт в head
    syncThemeIcon()

    document.querySelectorAll('[data-bs-theme-toggle]').forEach(el => {
        el.addEventListener('click', event => {
            event.preventDefault()
            const current = document.documentElement.getAttribute('data-bs-theme')
            setTheme(current === 'dark' ? 'light' : 'dark')
        })
    })

    // Выбор конкретной темы — для сторонних тем с выпадающим меню
    document.querySelectorAll('[data-bs-theme-value]').forEach(el => {
        el.addEventListener('click', event => {
            event.preventDefault()
            setTheme(el.dataset.bsThemeValue)
        })
    })

    // Подсветка цели якоря включается классом (main.css): при открытии страницы —
    // только после прокрутки к цели, дальше переходы по якорям подсвечиваются сразу
    const enableAnchorHighlight = () => document.documentElement.classList.add('anchor-ready')

    if (window.location.hash) {
        const initialHash = window.location.hash
        if (initialHash === '#comments') {
            history.replaceState(null, '', location.pathname + location.search)
        }
        setTimeout(function () {
            const target = document.querySelector(initialHash)
            if (target) scrollToElement(target, 'instant')
            enableAnchorHighlight()
        }, 100)
    } else {
        enableAnchorHighlight()

        const commentsEl = new URLSearchParams(location.search).has('page') && document.querySelector('#comments')
        if (commentsEl) {
            setTimeout(() => scrollToElement(commentsEl, 'instant'), 100)
        }
    }

    initShortView()

    // Подсветка кода и поля с подсказками нужны немногим страницам: библиотеки
    // грузятся отдельными чанками, только когда на странице есть что обрабатывать
    if (document.querySelector('pre.code, code.code')) {
        import('./prettify.js').then(() => window.prettyPrint())
    }

    const photoForm = document.querySelector('[data-photo-form]')
    if (photoForm) {
        import('./avatar-crop.js').then(({ initAvatarCrop }) => initAvatarCrop(photoForm))
    }

    if (document.querySelector('.input-tag, .input-user')) {
        import('bootstrap5-tags').then(({ default: Tags }) => initTags(Tags))
    }

    fancybox.bind('[data-fancybox]:not(.fancybox-exclude)', {})

    const isRtl = document.documentElement.dir === 'rtl'
    let hoveredCarousel = null
    document.querySelectorAll('.f-carousel').forEach(el => {
        const carousel = fancyCarousel(el, { infinite: true, adaptiveHeight: true, rtl: isRtl }, fancyCarouselPlugins)
        carousel.init()

        el.addEventListener('mouseenter', () => hoveredCarousel = carousel)
        el.addEventListener('mouseleave', () => { if (hoveredCarousel === carousel) hoveredCarousel = null })
    })

    document.addEventListener('keydown', e => {
        if (!hoveredCarousel) return
        if (e.key === (isRtl ? 'ArrowRight' : 'ArrowLeft')) {
            e.preventDefault()
            hoveredCarousel.prev()
        } else if (e.key === (isRtl ? 'ArrowLeft' : 'ArrowRight')) {
            e.preventDefault()
            hoveredCarousel.next()
        }
    })

    document.querySelectorAll('.slide-thumb-link[data-type="html5video"]').forEach(link => {
        const video = link.querySelector('video')
        if (!video) return

        const setThumb = () => {
            const canvas = document.createElement('canvas')
            canvas.width = video.videoWidth || 160
            canvas.height = video.videoHeight || 90
            canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height)
            link.dataset.thumb = canvas.toDataURL('image/jpeg', 0.8)
        }

        video.readyState >= 2 ? setThumb() : video.addEventListener('loadeddata', setThumb, { once: true })
    })
})

/* Карточка целиком ведёт по адресу: data-href на блоке.
 * Ссылки и кнопки внутри работают как обычно */
document.addEventListener('click', function (e) {
    const block = e.target.closest('[data-href]')

    if (block && ! e.target.closest('a, button, input, label')) {
        window.location = block.dataset.href
    }
})

/* Подсветка найденного: data-highlight на блоке — слова через пробел.
 * Меняются только текстовые узлы: пересборка innerHTML превращала бы
 * содержимое атрибутов в разметку */
document.querySelectorAll('[data-highlight]').forEach(function (block) {
    const words = block.dataset.highlight.split(' ').filter(Boolean)
        // База не различает е и ё: «еще» находит «ещё»
        .map(word => word.replace(/[.*+?^$()|[\]{}\\]/g, '\\$&').replace(/[её]/gi, '[её]'))

    if (! words.length) return

    const regex = new RegExp('(' + words.join('|') + ')', 'gi')
    const walker = document.createTreeWalker(block, NodeFilter.SHOW_TEXT)
    const nodes = []

    while (walker.nextNode()) {
        nodes.push(walker.currentNode)
    }

    nodes.forEach(function (node) {
        const parts = node.data.split(regex)

        if (parts.length === 1 || node.parentElement.closest('script, style, textarea')) {
            return
        }

        // Нечётные части — найденные слова
        node.replaceWith(...parts.map(function (part, index) {
            if (index % 2 === 0) return part

            const mark = document.createElement('mark')
            mark.textContent = part

            return mark
        }))
    })
})

/* Раскрытие скрытого блока по ссылке: data-reveal — что показать,
 * data-reveal-hide — что убрать (обычно саму ссылку с обёрткой) */
document.addEventListener('click', function (e) {
    const el = e.target.closest('[data-reveal]')
    if (!el) return

    e.preventDefault()

    const target = document.querySelector(el.dataset.reveal)
    if (target) target.style.display = 'block'

    const hide = el.dataset.revealHide ? document.querySelector(el.dataset.revealHide) : null
    if (hide) hide.style.display = 'none'
})

/* Свёрнутая форма: data-compact показывает одно поле ввода,
 * первый фокус в форме раскрывает её насовсем. data-expanded запускает
 * анимацию раскрытия — у формы, открытой с сервера, её нет */
// Прокрутка над числовым полем в фокусе меняла бы число вместо страницы:
// цена в настройках незаметно сохранялась другой
document.addEventListener('wheel', function (e) {
    if (e.target === document.activeElement && e.target.matches('input[type="number"]')) {
        e.target.blur()
    }
}, { passive: true, capture: true })

document.addEventListener('focusin', function (e) {
    const form = e.target.closest('[data-compact]')
    if (!form) return

    form.removeAttribute('data-compact')
    form.setAttribute('data-expanded', '')
})

/* Переход к форме ввода */
window.postJump = function () {
    const form = document.querySelector('.section-form')
    if (form) scrollToElement(form)
}

/* Сворачивание/разворачивание */
function toggleComment(id) {
    const body = document.getElementById('comment-body-' + id)
    const expandLabel = document.getElementById('comment-expand-' + id)
    const ctrl = document.getElementById('comment-ctrl-' + id)
    if (!body) return

    const isHidden = body.classList.toggle('d-none')

    if (expandLabel) expandLabel.classList.toggle('d-none', !isHidden)

    if (ctrl) {
        const icon = ctrl.querySelector('i')
        if (icon) icon.className = isHidden ? 'fa fa-plus' : 'fa fa-minus'
        const line = ctrl.querySelector('.comment-thread-line')
        if (line) line.classList.toggle('d-none', isHidden)
    }
}

/* Редактор для поля, созданного после загрузки страницы: tiptap подключается
 * чанком по требованию, повторный вызов отдаёт уже готовый экземпляр */
async function ensureEditor(textarea) {
    const id = textarea?.id
    if (!id) return null

    if (!window._tiptapEditors?.[id]) {
        textarea.classList.add('tiptap')
        const { initEditors } = await import('./tiptap.js')
        initEditors([textarea])
    }

    return window._tiptapEditors?.[id] ?? null
}

/* Открыть форму ответа под комментарием */
function openReplyForm(id, callback) {
    document.querySelectorAll('.reply-form').forEach(function (f) {
        f.classList.add('d-none')
    })
    const form = document.getElementById('reply-form-' + id)
    if (!form) return false

    // Ответ заберёт все файлы, ждущие комментария, — показываем их до отправки
    copyPool(form.querySelector('form'))
    form.classList.remove('d-none')

    ensureEditor(form.querySelector('textarea')).then(editor => {
        editor?.commands.focus()
        callback?.(editor)
    })

    return false
}

/* Закрыть форму ответа */
function closeReplyForm(id) {
    document.getElementById('reply-form-' + id)?.classList.add('d-none')
}

/* AJAX отправка формы ответа на комментарий */
document.addEventListener('submit', function (e) {
    const form = e.target.closest('.reply-form form')
    if (!form) return

    e.preventDefault()

    const errorEl = form.querySelector('.reply-error')
    if (errorEl) errorEl.textContent = ''

    const submitBtn = form.querySelector('button[type="submit"], button:not([type="button"])')
    if (submitBtn) submitBtn.disabled = true

    ajax({
        url: form.action, type: 'POST', data: new FormData(form),
        // Успех приходит адресом записи; страница та же, поэтому хеш и перезагрузка
        success: function (data) {
            if (data.success && data.redirect) {
                window.location.hash = data.redirect.includes('#') ? data.redirect.split('#')[1] : ''
                window.location.reload()

                return
            }

            if (errorEl) errorEl.textContent = data.message || ''
            if (submitBtn) submitBtn.disabled = false
        },
        // Текст причины передаёт ajax(): «слишком большой запрос», код ответа
        error: function (_, message) {
            if (errorEl) errorEl.textContent = message || __('request_failed')
            if (submitBtn) submitBtn.disabled = false
        },
    })
})

/* Переключение языка (ajax, без перезагрузки на /language) */
document.addEventListener('click', function (e) {
    const el = e.target.closest('[data-lang]')
    if (!el) return
    e.preventDefault()
    ajax({
        url: '/language/' + el.dataset.lang,
        type: 'POST',
        success: () => location.reload(),
    })
})

/* Ответ на сообщение (для форумов/стен без вложенных комментариев) */
function postReply(el) {
    postJump()

    const authorEl = el.closest('.section')?.querySelector('.section-author')
    const author = authorEl?.dataset.login || authorEl?.textContent.trim()
    if (!author) return false

    const editor = window._tiptapActiveEditor
    if (!editor) return false

    if (authorEl.matches('a')) {
        editor.chain().focus('end', { scrollIntoView: false }).insertContent([
            { type: 'mention', attrs: { id: author, label: author } },
            { type: 'text', text: ' ' },
        ]).run()
    } else {
        editor.chain().focus('end', { scrollIntoView: false }).insertContent({ type: 'text', text: author + ', ' }).run()
    }

    return false
}

/* Цитирование сообщения */
function doInsertQuote (editor, authorEl, author, date, message) {
    if (!message) {
        if (author) {
            editor.chain().focus('end', { scrollIntoView: false }).insertContent([
                { type: 'mention', attrs: { id: author, label: author } },
                { type: 'text', text: ' ' },
            ]).run()
        }
        return
    }

    const quoteContent = [
        {
            type: 'blockquote',
            attrs: { author: author ? (authorEl.matches('a') ? '@' : '') + author + (date ? ' ' + date : '') : (date || null) },
            content: message.split('\n').map(line => ({ type: 'paragraph', content: [{ type: 'text', text: line }] })),
        },
        { type: 'paragraph' },
    ]

    if (editor.isEmpty) {
        editor.chain().focus('end', { scrollIntoView: false }).setContent({ type: 'doc', content: quoteContent }).run()
    } else {
        const doc = editor.state.doc
        const lastChild = doc.lastChild
        const insertPos = (lastChild && lastChild.type.name === 'paragraph' && lastChild.childCount === 0)
            ? doc.content.size - lastChild.nodeSize
            : doc.content.size
        editor.chain().focus('end', { scrollIntoView: false }).insertContentAt(insertPos, quoteContent).run()
    }
}

/* Текст записи по строкам, как он показан на странице. innerText раскладывает
   абзацы, пункты и переносы сам, без разбора тегов — но только у отрисованного
   элемента, поэтому берём живой блок, а вложенные цитаты на время прячем.
   textContent склеивал соседние абзацы редактора (</p><p>) в одну строку */
function quoteText(messageEl) {
    const nested = [...messageEl.querySelectorAll('blockquote')]
    nested.forEach(bq => bq.style.display = 'none')
    const text = messageEl.innerText
    nested.forEach(bq => bq.style.removeProperty('display'))

    return text.split('\n').map(line => line.trim()).filter(Boolean).join('\n')
}

/* Автор, дата и текст записи для цитаты; вложенные цитаты в текст не попадают */
function extractQuote(root) {
    const authorEl  = root?.querySelector('.section-author')
    const dateEl    = root?.querySelector('.section-date')
    const messageEl = root?.querySelector('.section-message')

    return {
        authorEl,
        author:  authorEl?.dataset.login || authorEl?.textContent.trim() || null,
        date:    (dateEl?.dataset.date || dateEl?.textContent || '').trim(),
        message: messageEl ? quoteText(messageEl) : '',
    }
}

function postQuote(el) {
    const commentItem = el.closest('.comment-item')

    if (commentItem) {
        const { authorEl, author, date, message } = extractQuote(el.closest('.comment-right'))

        openReplyForm(commentItem.dataset.id, function (editor) {
            if (editor) doInsertQuote(editor, authorEl, author, date, message)
        })
        return false
    }

    postJump()

    const editor = window._tiptapActiveEditor
    if (!editor) return false

    const { authorEl, author, date, message } = extractQuote(el.closest('.section'))
    doInsertQuote(editor, authorEl, author, date, message)
    return false
}

/* Редактирование комментария в диалоге */
function openEditModal(el) {
    const id       = el.dataset.id
    const baseUrl  = el.dataset.url
    const dialogEl = document.getElementById('editCommentDialog')

    document.getElementById('edit-comment-id').value = id
    dialogEl.dataset.editUrl = baseUrl + '/' + id

    dialogEl.querySelector('input[type="file"]')?.setAttribute('data-id', id)
    const msgEl = document.getElementById('edit-comment-msg')
    if (msgEl) msgEl.dataset.relateId = id

    const filesContainer = dialogEl.querySelector('.js-files')
    if (filesContainer) filesContainer.innerHTML = ''

    const dataPromise = new Promise(resolve => {
        ajax({
            url: baseUrl + '/' + id,
            success: (data) => {
                const scope = dialogEl.querySelector('form')

                data.files?.forEach(file => renderFile(scope, filesContainer, file))

                resolve(data.text || '')
            },
            error: () => resolve(''),
        })
    })

    const fillEditor = async () => {
        const text = await dataPromise
        const created = !window._tiptapEditors?.['edit-comment-msg']
        const editor = await ensureEditor(msgEl)

        // Свежему редактору нужен кадр на вёрстку, иначе setContent не отрисуется
        if (created) await new Promise(resolve => requestAnimationFrame(resolve))

        if (editor) {
            editor.commands.setContent(text, true)
            editor.resetChanged()
        }
    }

    showDialog(dialogEl)
    fillEditor()

    return false
}

document.getElementById('editCommentDialog')?.addEventListener('cancel', function (e) {
    const editor = window._tiptapEditors?.['edit-comment-msg']
    if (editor?.getIsChanged()) {
        // Закрытие откладывается: ответ диалога придёт колбэком
        e.preventDefault()

        confirm(__('confirm_discard_changes'), (result) => {
            if (!result) return
            editor.resetChanged()
            hideDialog(this)
        })
    }
})

document.getElementById('editCommentForm')?.addEventListener('submit', function (e) {
    e.preventDefault()
    const dialogEl = document.getElementById('editCommentDialog')
    const id       = document.getElementById('edit-comment-id').value
    const msg      = document.getElementById('edit-comment-msg').value
    const url      = dialogEl?.dataset.editUrl

    ajax({
        data: { msg },
        dataType: 'json', type: 'patch', url,
        success: function (data) {
            if (data.success) {
                hideDialog(dialogEl)
                window.location.hash = '#comment_' + id
                window.location.reload()
            } else {
                notyf.error(data.message)
            }
        },
        error: () => notyf.error(__('request_failed')),
    })
})

/* Копирует текст в буфер обмена */
function copyToClipboard(el) {
    const container = el.closest('.input-group') ?? el.parentElement
    const field = container?.querySelector('input, textarea')
    // Пустой data-copy — копируется поле рядом
    const text = el.dataset.copy || field?.value || ''

    const fallback = () => {
        if (field) { field.select(); document.execCommand('copy'); return }
        if (!text) return

        const ta = document.createElement('textarea')
        ta.value = text
        ta.style.position = 'fixed'
        ta.style.opacity = '0'
        document.body.appendChild(ta)
        ta.select()
        try { document.execCommand('copy') } catch (e) {}
        document.body.removeChild(ta)
    }

    if (navigator.clipboard?.writeText && text) {
        navigator.clipboard.writeText(text).catch(fallback)
    } else {
        fallback()
    }

    // Галочка на иконке триггера
    const icon = el.querySelector('i')
    if (icon && !icon.dataset.copyReset) {
        const prev = icon.className
        icon.dataset.copyReset = '1'
        icon.className = 'fas fa-check'
        setTimeout(() => {
            icon.className = prev
            delete icon.dataset.copyReset
        }, 1500)
    }

    // Подсказка «скопировано»: на .input-group-text либо на самом триггере
    const tooltipEl = container?.querySelector('.input-group-text')
        ?? (el.matches('[data-bs-toggle="tooltip"]') ? el : null)

    if (tooltipEl) {
        const original = tooltipEl.getAttribute('data-bs-original-title') ?? tooltipEl.getAttribute('title')
        const tip = bootstrap.Tooltip.getOrCreateInstance(tooltipEl)
        tooltipEl.setAttribute('data-bs-original-title', __('copied'))
        tip.update()
        tip.show()

        if (original !== null) {
            setTimeout(() => {
                tooltipEl.setAttribute('data-bs-original-title', original)
                tip.update()
            }, 1500)
        }
    }

    return false
}

/* Загрузка выбранных файлов */
function submitFile(el) {
    const files = [...el.files]
    el.value = ''

    uploadFiles(el.closest('form') ?? document, el.dataset, files)
}

/* Вставка из буфера, пока мышь на скрепке или «+»: файлы идут во вложения, где бы
   ни стоял курсор. Фаза захвата — раньше редактора, он вставил бы картинку в текст.
   На тач-экране :hover залипает после нажатия — там вставка остаётся обычной */
document.addEventListener('paste', function (e) {
    if (!window.matchMedia('(hover: hover)').matches) return

    const input = document.querySelector('label[data-paste-files]:hover')?.control
    const files = input ? pastedFiles(e.clipboardData) : []
    if (!files.length) return

    e.preventDefault()
    e.stopPropagation()
    uploadFiles(input.closest('form') ?? document, input.dataset, files)
}, true)

/* Миниатюра вложения, отпущенная над редактором своей формы, вставляется в текст,
   а уже вставленная переезжает на это место.
   Список тянет Sortable в режиме fallback — нативного переноса картинки нет,
   и редактор бросок не видит. Место смотрим по точке, где отпустили кнопку */
document.addEventListener('sortable:end', function (e) {
    const list = e.target.closest?.('.js-files')
    const media = e.detail.item?.querySelector('img[src], video[src]')
    const point = e.detail.originalEvent?.changedTouches?.[0] ?? e.detail.originalEvent
    if (!list || !media || point?.clientX === undefined) return

    const dom = document.elementFromPoint(point.clientX, point.clientY)?.closest('.ProseMirror')
    const editor = dom?.editor
    if (!editor || dom.closest('form') !== list.closest('form')) return

    const pos = editor.view.posAtCoords({ left: point.clientX, top: point.clientY })?.pos ?? editor.state.selection.from
    placeMedia(editor, {
        type: media.tagName === 'VIDEO' ? 'video' : 'image',
        attrs: { src: media.getAttribute('src') },
    }, pos)
})

/* Удаление медиафайла (изображения или видео) из редактора */
window.cutMedia = function (path) {
    if (!path) return

    const editor = window._tiptapActiveEditor
    if (!editor) return

    const normalize = (src) => { try { return new URL(src).pathname } catch { return src } }
    const normalizedPath = normalize(path)

    const { state, dispatch } = editor.view
    const tr = state.tr
    const positions = []

    state.doc.descendants(function (node, pos) {
        const src = node.attrs.src ?? node.attrs.href
        if (['image', 'video'].includes(node.type.name) && normalize(src) === normalizedPath) {
            positions.push({ pos, size: node.nodeSize })
        }
    })

    positions.reverse().forEach(({ pos, size }) => tr.delete(pos, pos + size))

    // noinspection JSUnresolvedReference
    if (tr.docChanged) dispatch(tr)
}

/* Удаление файла */
function deleteFile(el) {
    confirm(__('confirm_file_delete'), function (result) {
        if (!result) return

        ajax({
            url: '/ajax/file/delete', type: 'POST', dataType: 'json',
            data: { id: el.dataset.id, type: el.dataset.type },
            success: function (data) {
                if (!data.success) { notyf.error(data.message); return }
                if (data.path) cutMedia(data.path)
                // Удаляем, а не прячем: скрытый файл считался бы в лимите
                // и уходил бы в порядок перетаскивания. Копии в других формах набора — тоже
                el.closest('.js-file').remove()
                document.querySelectorAll(`.js-files .js-file[data-key="${el.dataset.id}"]`).forEach(file => file.remove())
            },
            error: (_, textStatus) => notyf.error(__('file_delete_failed') + ' ' + textStatus)
        })
    })

    return false
}

/* Update message count */
window.updateMessageCount = function (newCount) {
    const count = parseInt(newCount) || 0

    document.querySelectorAll('.js-message-count').forEach(el => el.textContent = count || '')
}

/* Get new messages */
let newMessagesLoading = false
window.getNewMessages = function () {
    if (newMessagesLoading) return false
    newMessagesLoading = true

    const messagesList = document.querySelector('.js-messages-block .js-messages')

    ajax({
        dataType: 'json', type: 'GET', url: '/messages/new',
        beforeSend: () => messagesList?.insertAdjacentHTML('beforeend', '<li class="js-message-spin text-center"><i class="fas fa-spinner fa-spin fa-2x my-2"></i></li>'),
        complete: () => {
            newMessagesLoading = false
            messagesList?.querySelectorAll('.js-message-spin').forEach(s => s.remove())
        },
        success(data) {
            if (!data?.success) {
                updateMessageCount(0)
                return
            }

            updateMessageCount(data.countMessages)

            if (messagesList) {
                messagesList.innerHTML = ''
                messagesList.insertAdjacentHTML('beforeend', data.dialogues)
            }
        }
    })

    return false
}

/* Инициализирует главное изображение слайдера */
function initSlideMainImage(el) {
    const mainHref = el.getAttribute('href')
    const slider = el.closest('.media-file')

    slider?.querySelectorAll('.slide-thumb-link').forEach(l => l.classList.remove('fancybox-exclude'))
    slider?.querySelectorAll(`.slide-thumb-link[href="${mainHref}"]`).forEach(l => l.classList.add('fancybox-exclude'))
}

/* Инициализирует миниатюру слайдера */
function initSlideThumbImage(el) {
    const href = el.getAttribute('href')
    const isVideo = el.dataset.type === 'html5video'
    const fancyboxGroup = el.dataset.fancybox ?? ''
    const slider = el.closest('.media-file')
    const mainInner = slider?.querySelector('.slide-main-inner')

    if (!mainInner) return false

    if (el.querySelector('.slide-thumb-image, .slide-thumb-video')?.classList.contains('active')) return false

    mainInner.querySelector('video')?.pause()

    if (isVideo) {
        mainInner.innerHTML = `<video src="${href}" class="img-fluid rounded" controls preload="metadata"></video>`
    } else {
        const alt = (el.querySelector('img')?.getAttribute('alt') ?? '').replace(/"/g, '&quot;')
        // В кадре — превью, полный размер открывается по клику
        const preview = el.dataset.preview ?? href
        mainInner.innerHTML =
            `<a href="${href}" class="slide-main-link" data-fancybox="${fancyboxGroup}" data-slide-main>` +
            `<img src="${preview}" alt="${alt}" class="img-fluid rounded slide-main-img">` +
            `</a>`
    }

    slider?.querySelectorAll('.slide-thumb-image, .slide-thumb-video').forEach(t => t.classList.remove('active'))
    el.querySelector('.slide-thumb-image, .slide-thumb-video')?.classList.add('active')

    return false
}

let checkTimeout
/* Проверка логина */
function checkLogin(el) {
    const block = el.closest('.mb-3')
    const message = block?.querySelector('.invalid-feedback')
    const login = el.value.trim()

    if (login.length < 3) {
        block?.classList.remove('is-valid', 'is-invalid')
        if (message) message.textContent = ''
        return
    }

    clearTimeout(checkTimeout)

    checkTimeout = setTimeout(function () {
        ajax({
            url: '/check-login', type: 'POST', dataType: 'json',
            data: { login },
            success: (data) => {
                block?.classList.toggle('is-valid', data.success)
                block?.classList.toggle('is-invalid', !data.success)
                if (message) message.textContent = data.success ? '' : data.message
            },
            error: () => {
                block?.classList.remove('is-valid')
                block?.classList.add('is-invalid')
            }
        })
    }, 1000)

    return false
}

/* Действия по атрибуту вместо onclick с глобальной функцией: слушатель на document
 * работает и в подгруженной ленте, и в модалках, а модулю не нужен свой обработчик.
 * Фаза захвата — как у прежнего onclick: обработчик успевает до Fancybox и Bootstrap
 *
 * data-quote           цитировать запись
 * data-reply           ответить автору записи
 * data-reply-form="id" открыть форму ответа под комментарием, data-reply-close="id" — закрыть
 * data-comment-toggle="id" свернуть или развернуть ветку комментария
 * data-comment-edit    править комментарий в модалке (data-id, data-url)
 * data-copy            скопировать значение атрибута, пустой — поле рядом
 * data-file-delete     удалить вложение (data-id, data-type)
 * data-slide-main, data-slide-thumb  главная картинка и миниатюра слайдера
 * data-upload          поле файлов: загрузить выбранное (change)
 * data-check-login     поле логина: проверить занятость при вводе (input)
 */
const clickActions = [
    ['[data-quote]', postQuote],
    ['[data-reply]', postReply],
    ['[data-reply-form]', el => openReplyForm(el.dataset.replyForm)],
    ['[data-reply-close]', el => closeReplyForm(el.dataset.replyClose)],
    ['[data-comment-toggle]', el => toggleComment(el.dataset.commentToggle)],
    ['[data-comment-edit]', openEditModal],
    ['[data-copy]', copyToClipboard],
    ['[data-file-delete]', deleteFile],
    ['[data-slide-thumb]', initSlideThumbImage],
]

document.addEventListener('click', function (e) {
    // Главная картинка слайдера открывается Fancybox: переход не отменяем
    const main = e.target.closest('[data-slide-main]')
    if (main) return initSlideMainImage(main)

    for (const [selector, action] of clickActions) {
        const el = e.target.closest(selector)
        if (!el) continue

        e.preventDefault()
        action(el)

        return
    }
}, true)

document.addEventListener('change', function (e) {
    if (e.target.matches('input[type="file"][data-upload]')) submitFile(e.target)
})

document.addEventListener('input', function (e) {
    if (e.target.matches('[data-check-login]')) checkLogin(e.target)
})

// @deprecated до 15.0: старые шаблоны модулей зовут их из onclick и onchange
Object.assign(window, {
    toggleComment, openReplyForm, closeReplyForm, postReply, postQuote, openEditModal,
    copyToClipboard, submitFile, deleteFile, initSlideMainImage, initSlideThumbImage, checkLogin,
})

// Кнопка "Загрузить ещё" для ленты
const feedContainer = document.getElementById('feed-container')
const feedSentinel  = document.getElementById('feed-sentinel')

if (feedContainer && feedSentinel) {
    let loading = false

    const getNextUrl = () => {
        const items = feedContainer.querySelectorAll('.feed-pagination')
        return items[items.length - 1]?.dataset.next || ''
    }

    const loader = document.createElement('div')
    loader.className = 'feed-loader d-none'
    loader.innerHTML = '<span></span><span></span><span></span><span></span><span></span>'
    feedSentinel.before(loader)

    const createLoadMoreButton = () => {
        const btn = document.createElement('button')
        btn.type = 'button'
        btn.className = 'btn btn-primary d-block mx-auto my-3'
        btn.textContent = __('buttons.load_more')
        btn.addEventListener('click', () => {
            const nextUrl = getNextUrl()
            if (!nextUrl || loading) return

            loading = true
            btn.remove()
            loader.classList.remove('d-none')

            ajax({
                url: nextUrl, dataType: 'text',
                complete: () => {
                    loading = false
                    loader.classList.add('d-none')
                },
                success: (html) => {
                    const temp = document.createElement('div')
                    temp.innerHTML = html

                    // Пустая страница приходит с признаком в пагинации: кнопку не возвращаем
                    if (temp.querySelector('.feed-pagination')?.dataset.empty === '1') {
                        return
                    }

                    feedContainer.append(...temp.children)
                    initShortView(feedContainer)

                    if (getNextUrl()) loader.before(createLoadMoreButton())
                },
            })
        })
        return btn
    }

    if (getNextUrl()) loader.before(createLoadMoreButton())
}
