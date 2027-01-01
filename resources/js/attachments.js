// Список прикреплённых файлов под формой: шаблон разметки лежит во вьюхе
// (_upload_file / _upload_media), здесь загрузка и подстановка данных

import { ajax } from './ajax.js'
import { notyf } from './globals.js'
import { __ } from './translate.js'

/* Одна очередь на все загрузки страницы: повтор и лимит сервер сверяет с уже
   сохранёнными файлами, и несколько быстрых вставок прошли бы проверку вместе */
let lastUpload = Promise.resolve()

/* Загрузка файлов во вложения формы scope. target — тип и id записи.
   У каждого файла своя заглушка со спиннером, пока он ждёт и грузится.
   Одинаковая ошибка (лимит у всех оставшихся файлов) показывается один раз.
   onUploaded получает каждый загруженный файл — редактор ставит его в текст */
export function uploadFiles(scope, target, files, onUploaded) {
    // Копия: модалка правки переключает id поля, а файл ещё может ждать очереди
    const { type, id } = target
    const container = scope.querySelector('.js-files')
    const shown = new Set()
    const fail = message => {
        if (!shown.has(message)) notyf.error(message)
        shown.add(message)
    }

    const upload = async (file, pending) => {
        const form = new FormData()
        form.append('file', file, await uploadName(file))
        form.append('id', id)
        form.append('type', type)

        const failed = message => {
            pending?.remove()
            fail(message)
        }

        return new Promise(resolve => ajax({
            data: form, type: 'post', dataType: 'json', url: '/ajax/file/upload',
            success: data => {
                if (! data.success) return failed(data.message)

                renderFile(scope, container, data, pending)
                renderFileInPool(scope, data)
                onUploaded?.(data)
            },
            error: (_, textStatus) => failed(__('file_upload_failed') + ' ' + textStatus),
            complete: resolve,
        }))
    }

    takeAllowed(scope, files, fail).forEach(file => {
        const pending = renderPending(container, file.name)
        const task = () => upload(file, pending)

        lastUpload = lastUpload.then(task, task)
    })
}

/* Скриншот в буфере всегда зовётся image.png, а повтор сервер узнаёт по имени.
   Поэтому имя берётся из содержимого: другой скриншот загрузится, тот же — нет.
   FNV-1a, а не crypto.subtle: того нет на сайтах без https */
async function uploadName(file) {
    if (! /^image\.\w+$/i.test(file.name)) {
        return file.name
    }

    let hash = 0x811c9dc5
    for (const byte of new Uint8Array(await file.arrayBuffer())) {
        hash = Math.imul(hash ^ byte, 0x01000193)
    }

    return file.name.replace('.', `-${(hash >>> 0).toString(16)}-${file.size}.`)
}

/* Файлы из буфера или переноса. Word и Excel кладут рядом с текстом его снимок —
   это вставка текста, а не файла */
export function pastedFiles(clipboardData) {
    const html = clipboardData?.getData('text/html')

    if (html && new DOMParser().parseFromString(html, 'text/html').body.textContent.trim()) {
        return []
    }

    return [...(clipboardData?.files ?? [])]
}

/* Сколько из выбранных файлов ещё влезает в лимит. Лимиты и тексты ошибок несёт
   поле загрузки формы (data-max, data-max-size и их -message). Сервер проверяет сам,
   здесь — чтобы не рисовать заглушки и не слать запросы, которые он всё равно отклонит.
   Тяжёлый файл без проверки уходил целиком, и nginx отвечал страницей 413 */
export function takeAllowed(scope, files, fail) {
    const input = scope?.querySelector('input[type="file"][data-max]')

    if (! input) {
        return files
    }

    const maxSize = Number(input.dataset.maxSize) || 0
    const fitting = maxSize ? files.filter(file => file.size <= maxSize) : files

    if (fitting.length < files.length) {
        fail(input.dataset.maxSizeMessage)
    }

    files = fitting

    // Ещё грузящиеся тоже займут место: вставить следующий скриншот можно, не дожидаясь прошлого
    const used = scope.querySelectorAll('.js-files .js-file, .js-files .js-file-pending').length
    const allowed = Math.max(0, Number(input.dataset.max) - used)

    if (files.length > allowed) {
        fail(input.dataset.maxMessage)
    }

    return files.slice(0, allowed)
}

/* Остальные списки того же набора файлов: формы с тем же типом и id в поле загрузки.
   Файлы новой записи (id = 0) у пользователя общие — их заберёт любая из её форм,
   поэтому основная форма комментария и формы ответа показывают один набор.
   id берётся из поля, а не из разметки: модалка правки переключает его на свой комментарий */
export function poolLists(form) {
    const input = form?.matches?.('form') && form.querySelector('input[type="file"][data-type]')

    if (! input) {
        return []
    }

    return [...document.querySelectorAll('input[type="file"][data-type]')]
        .filter(other => other.dataset.type === input.dataset.type && other.dataset.id === input.dataset.id)
        .map(other => other.closest('form'))
        .filter(other => other && other !== form)
        .map(other => [other, other.querySelector('.js-files')])
        .filter(([, list]) => list)
}

/* Загруженный файл появляется и в остальных списках набора.
   Свёрнутая форма разворачивается — как на сервере: с файлами она открыта,
   иначе пришедший файл прятался бы до клика в поле */
export function renderFileInPool(form, file) {
    for (const [other, list] of poolLists(form)) {
        if (! list.querySelector(`.js-file[data-key="${file.id}"]`)) {
            renderFile(other, list, file)
            other.removeAttribute('data-compact')
        }
    }
}

/* Список формы — копия видимого списка набора. Скрытые формы (другие ответы,
   модалка правки) могли не получить файлы, загруженные с сервера */
export function copyPool(form) {
    const list = form?.querySelector('.js-files')
    // offsetParent, а не checkVisibility: того нет в старых Safari
    const source = poolLists(form).find(([other]) => other.offsetParent !== null)?.[1]

    if (list && source) {
        list.replaceChildren(...[...source.querySelectorAll(':scope > .js-file')].map(file => file.cloneNode(true)))
    }
}

/* Ставит прикреплённую картинку или видео в текст редактора. Уже вставленная
   переезжает на новое место, а не копируется: один файл — одно место в тексте.
   Одна транзакция — Ctrl+Z возвращает картинку назад целиком */
export function placeMedia(editor, media, pos = null) {
    const pathOf = src => { try { return new URL(src, location.href).pathname } catch { return src } }
    const path = pathOf(media.attrs.src)

    editor.chain().focus().command(({ tr, commands }) => {
        const found = []

        tr.doc.descendants((node, at) => {
            if (['image', 'video'].includes(node.type.name) && pathOf(node.attrs.src) === path) {
                found.push([at, node.nodeSize])
            }
        })

        found.reverse().forEach(([at, size]) => tr.delete(at, at + size))

        return commands.insertContentAt(tr.mapping.map(pos ?? tr.selection.from), media)
    }).run()
}

/* Заглушка файла, пока он грузится: рамка миниатюры со спиннером.
   Загруженный файл встаёт на её место, поэтому порядок в списке — порядок выбора */
export function renderPending(container, name) {
    if (! container) {
        return null
    }

    const pending = document.createElement('span')
    pending.className = 'js-file-pending thumbnail-wrap me-1'
    pending.title = name
    pending.innerHTML = '<span class="thumbnail d-inline-flex align-items-center justify-content-center text-muted">'
        + '<i class="fas fa-spinner fa-spin fa-2x"></i></span>'

    container.append(pending)

    return pending
}

/* file: { path, name, size, id, type } — type: image, video или file.
   pending — заглушка из renderPending, которую файл заменит */
export function renderFile(scope, container, file, pending = null) {
    const isMedia = file.type === 'image' || file.type === 'video'
    const template = scope?.querySelector(isMedia ? '.js-image-template' : '.js-file-template')?.cloneNode(true)

    if (! template || ! container) {
        pending?.remove()
        return
    }

    const img = template.querySelector('img')

    if (file.type === 'image') {
        img?.setAttribute('src', file.path)
    } else if (file.type === 'video' && img) {
        // В шаблоне картинка: для видео подменяем её плеером и рисуем значок проигрывания
        const video = Object.assign(document.createElement('video'), {
            src: file.path, className: img.className, preload: 'metadata',
        })
        const wrap = img.parentElement

        img.replaceWith(video)
        wrap?.insertAdjacentHTML('beforeend', '<span class="slide-play-icon">▶</span>')
    } else if (! isMedia) {
        const link = template.querySelector('.js-file-link')
        if (link) {
            link.href = file.path
            link.textContent = file.name
        }

        const size = template.querySelector('.js-file-size')
        if (size) {
            size.textContent = file.size
        }
    }

    template.querySelector('.js-file-delete')?.setAttribute('data-id', file.id)
    // Ключ для перетаскивания: по нему собирается порядок файлов
    template.querySelector('.js-file')?.setAttribute('data-key', file.id)

    if (pending) {
        pending.insertAdjacentHTML('beforebegin', template.innerHTML)
        pending.remove()
    } else {
        container.insertAdjacentHTML('beforeend', template.innerHTML)
    }
}
