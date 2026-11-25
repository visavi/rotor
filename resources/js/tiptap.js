import { Editor, Extension, Node, mergeAttributes } from '@tiptap/core'
import { StarterKit } from '@tiptap/starter-kit'
import { Link } from '@tiptap/extension-link'
import { TextAlign } from '@tiptap/extension-text-align'
import { TextStyle, FontSize } from '@tiptap/extension-text-style'
import { Color } from '@tiptap/extension-color'
import { Image } from '@tiptap/extension-image'
import { Placeholder } from '@tiptap/extension-placeholder'
import { CharacterCount } from '@tiptap/extension-character-count'
import { Mention } from '@tiptap/extension-mention'
import FileHandler from '@tiptap/extension-file-handler'
import { Table, TableRow, TableHeader, TableCell } from '@tiptap/extension-table'
import { Selection, TextSelection } from '@tiptap/pm/state'
import { __ } from './translate.js'
import { notyf } from './globals.js'
import { csrfToken } from './ajax.js'
import { placeMedia, renderFile, renderFileInPool, renderPending, takeAllowed } from './attachments.js'

// Ссылка: inclusive=false чтобы пробел после ссылки не входил в неё
const CustomLink = Link.extend({
    inclusive() { return false },
})

// Перенос строки (Shift-Enter) дефолтным hardBreak не прокручивает контейнер,
// из-за чего курсор уходит за нижнюю границу. Переопределяем со scrollIntoView.
const HardBreakScroll = Extension.create({
    name: 'hardBreakScroll',
    priority: 1000,
    addKeyboardShortcuts() {
        const setHardBreak = () => this.editor.chain().setHardBreak().scrollIntoView().run()
        return {
            'Shift-Enter': setHardBreak,
            'Mod-Enter': setHardBreak,
        }
    },
})

const BackgroundColor = Extension.create({
    name: 'backgroundColor',
    addOptions() { return { types: ['textStyle'] } },
    addGlobalAttributes() {
        return [{
            types: this.options.types,
            attributes: {
                backgroundColor: {
                    default: null,
                    parseHTML: el => el.style.backgroundColor || null,
                    renderHTML: attrs => attrs.backgroundColor
                        ? { style: `background-color: ${attrs.backgroundColor}` }
                        : {},
                },
            },
        }]
    },
    addCommands() {
        return {
            setHighlight: ({ color }) => ({ chain }) =>
                chain().setMark('textStyle', { backgroundColor: color }).run(),
            unsetHighlight: () => ({ chain }) =>
                chain().setMark('textStyle', { backgroundColor: null }).removeEmptyTextStyle().run(),
        }
    },
})
// ─── Blockquote ───────────────────────────────────────────────────────────────

const Blockquote = Node.create({
    name: 'blockquote',
    group: 'block',
    content: 'block+',
    defining: true,
    addAttributes() {
        return { author: { default: null } }
    },
    parseHTML() {
        return [
            {
                tag: 'blockquote',
                getAttrs: el => ({ author: el.querySelector(':scope > footer')?.textContent?.trim() || null }),
                contentElement: el => el.querySelector(':scope > div') || el,
            },
        ]
    },
    renderHTML({ node }) {
        if (node.attrs.author) {
            return ['blockquote', {},
                ['div', {}, 0],
                ['footer', {}, node.attrs.author],
            ]
        }
        return ['blockquote', {}, 0]
    },
    addCommands() {
        return {
            // Не toggleWrap: он сверяет и атрибуты, и цитату с автором считал «другой»
            // цитатой — повторное нажатие вкладывало в неё новую вместо снятия
            toggleBlockquote: (author = null) => ({ editor, commands }) =>
                editor.isActive(this.name)
                    ? commands.command(({ tr }) => unwrapInTr(tr, this.name))
                    : commands.wrapIn(this.name, { author }),
        }
    },
    addKeyboardShortcuts() {
        return { 'Mod-Shift-b': () => this.editor.commands.toggleBlockquote() }
    },
})

// ─── VideoEmbed ───────────────────────────────────────────────────────────────

function getEmbedUrl(url) {
    let m
    m = url.match(/(?:youtube\.com\/(?:watch\?v=|embed\/)|youtu\.be\/)([a-zA-Z0-9_-]{11})/)
    if (m) return `https://www.youtube.com/embed/${m[1]}`
    m = url.match(/vimeo\.com\/(\d+)/)
    if (m) return `https://player.vimeo.com/video/${m[1]}`
    m = url.match(/rutube\.ru\/video\/([a-f0-9]+)/)
    if (m) return `https://rutube.ru/play/embed/${m[1]}/`
    m = url.match(/coub\.com\/view\/([a-zA-Z0-9]+)/)
    if (m) return `https://coub.com/embed/${m[1]}`
    m = url.match(/(?:vk\.com|vkvideo\.ru)\/video(-?\d+_\d+)/)
    if (m) { const [oid, id] = m[1].split('_'); return `https://vk.com/video_ext.php?oid=${oid}&id=${id}&hd=2` }
    m = url.match(/ok\.ru\/video\/(\d+)/)
    if (m) return `https://ok.ru/videoembed/${m[1]}`
    return null
}

function getOriginalUrl(embedUrl) {
    let m
    m = embedUrl.match(/youtube\.com\/embed\/([a-zA-Z0-9_-]{11})/)
    if (m) return `https://www.youtube.com/watch?v=${m[1]}`
    m = embedUrl.match(/player\.vimeo\.com\/video\/(\d+)/)
    if (m) return `https://vimeo.com/${m[1]}`
    m = embedUrl.match(/rutube\.ru\/play\/embed\/([a-f0-9]+)/)
    if (m) return `https://rutube.ru/video/${m[1]}/`
    m = embedUrl.match(/coub\.com\/embed\/([a-zA-Z0-9]+)/)
    if (m) return `https://coub.com/view/${m[1]}`
    m = embedUrl.match(/vk\.com\/video_ext\.php\?oid=(-?\d+)&id=(\d+)/)
    if (m) return `https://vk.com/video${m[1]}_${m[2]}`
    m = embedUrl.match(/ok\.ru\/videoembed\/(\d+)/)
    if (m) return `https://ok.ru/video/${m[1]}`
    return embedUrl
}

const VideoFile = Node.create({
    name: 'video',
    group: 'block',
    atom: true,
    addAttributes() { return { src: { default: null } } },
    parseHTML() { return [{ tag: 'video.video[src]', getAttrs: el => ({ src: el.getAttribute('src') }) }] },
    renderHTML({ node }) {
        return ['video', { class: 'video', src: node.attrs.src, controls: 'true', preload: 'metadata' }]
    },
})

const VideoEmbed = Node.create({
    name: 'videoEmbed',
    group: 'block',
    atom: true,
    addAttributes() { return { src: { default: null } } },
    parseHTML() { return [{ tag: 'div.video', getAttrs: el => ({ src: getOriginalUrl(el.querySelector('iframe')?.src || '') || el.textContent.trim() || '' }) }] },
    renderHTML({ node }) {
        const embedSrc = getEmbedUrl(node.attrs.src)
        if (!embedSrc) return ['div', { class: 'video' }, node.attrs.src || '']
        return ['div', { class: 'video' },
            ['iframe', { src: embedSrc, allowfullscreen: 'true', frameborder: '0', loading: 'lazy' }]]
    },
    addNodeView() {
        return ({ node }) => {
            const dom = document.createElement('div')
            dom.setAttribute('contenteditable', 'false')

            const inner = document.createElement('div')
            inner.className = 'video'

            const embedSrc = getEmbedUrl(node.attrs.src)

            let iframe = null
            if (embedSrc) {
                iframe = document.createElement('iframe')
                iframe.src = embedSrc
                iframe.setAttribute('allowfullscreen', 'true')
                iframe.setAttribute('frameborder', '0')
                iframe.loading = 'lazy'
                inner.appendChild(iframe)
            } else if (node.attrs.src) {
                inner.textContent = node.attrs.src
            }
            dom.appendChild(inner)

            return {
                dom,
                update(updatedNode) {
                    if (updatedNode.type.name !== 'videoEmbed') return false
                    const newSrc = getEmbedUrl(updatedNode.attrs.src)
                    if (iframe && newSrc) {
                        iframe.src = newSrc
                    }
                    return true
                },
            }
        }
    },
    addCommands() {
        return { insertVideo: src => ({ commands }) => commands.insertContent({ type: this.name, attrs: { src } }) }
    },
})

// ─── AudioEmbed ───────────────────────────────────────────────────────────────

const AudioEmbed = Node.create({
    name: 'audioEmbed',
    group: 'block',
    atom: true,
    addAttributes() { return { src: { default: null } } },
    parseHTML() { return [{ tag: 'audio[controls]', getAttrs: el => ({ src: el.getAttribute('src') }) }] },
    renderHTML({ node }) {
        return ['audio', mergeAttributes({ controls: 'true' }, { src: node.attrs.src })]
    },
    addCommands() {
        return { insertAudio: src => ({ commands }) => commands.insertContent({ type: this.name, attrs: { src } }) }
    },
})

// ─── Sticker ──────────────────────────────────────────────────────────────────

const Sticker = Node.create({
    name: 'sticker',
    group: 'inline',
    inline: true,
    atom: true,
    addAttributes() {
        return {
            src: { default: null },
            alt: { default: null },
        }
    },
    parseHTML() {
        return [{ tag: 'img.sticker', priority: 100 }]
    },
    renderHTML({ node }) {
        return ['img', { class: 'sticker', src: node.attrs.src, alt: node.attrs.alt }]
    },
    addCommands() {
        return {
            insertSticker: attrs => ({ commands }) => commands.insertContent({ type: this.name, attrs }),
        }
    },
})

// ─── Spoiler ──────────────────────────────────────────────────────────────────

const Spoiler = Node.create({
    name: 'spoiler',
    group: 'block',
    content: 'block+',
    defining: true,
    addAttributes() {
        return {
            title: { default: 'Spoiler' },
            open:  { default: true },
        }
    },
    parseHTML() {
        return [{
            tag: 'details.spoiler',
            getAttrs: el => ({
                title: el.querySelector(':scope > summary')?.textContent?.trim() || 'Spoiler',
                open: true,
            }),
            contentElement: el => el.querySelector(':scope > div') || el,
        }]
    },
    renderHTML({ node }) {
        // open не сохраняем в HTML — для читателей спойлер закрыт по умолчанию
        return ['details', { class: 'spoiler' },
            ['summary', {}, node.attrs.title],
            ['div', {}, 0]]
    },
    addNodeView() {
        return ({ node: initNode, getPos, editor }) => {
            let attrs = { ...initNode.attrs }

            const dom = document.createElement('details')
            dom.className = 'spoiler'
            dom.open = attrs.open

            const summary = document.createElement('summary')
            summary.setAttribute('contenteditable', 'false')
            summary.textContent = attrs.title || 'Spoiler'

            summary.addEventListener('mousedown', e => {
                e.preventDefault()
                e.stopPropagation()
                const pos = typeof getPos === 'function' ? getPos() : null
                if (pos !== null) {
                    editor.view.dispatch(
                        editor.view.state.tr.setNodeMarkup(pos, null, { ...attrs, open: !attrs.open })
                    )
                }
            })

            const contentDOM = document.createElement('div')
            dom.appendChild(summary)
            dom.appendChild(contentDOM)

            return {
                dom,
                contentDOM,
                update(updatedNode) {
                    if (updatedNode.type !== initNode.type) return false
                    attrs = { ...updatedNode.attrs }
                    summary.textContent = attrs.title || 'Spoiler'
                    dom.open = attrs.open
                    return true
                },
            }
        }
    },
    addCommands() {
        return {
            // Оборачивает строки выделения, без выделения — строку с курсором
            // (на пустой строке это и есть пустой спойлер). Вставка — если обернуть нельзя
            insertSpoiler: title => ({ state, commands }) =>
                commands.wrapIn(this.name, { title, open: true })
                || (state.selection.empty && commands.insertContent({
                    type: this.name, attrs: { title, open: true }, content: [{ type: 'paragraph' }],
                })),
        }
    },
})

// ─── Hide ─────────────────────────────────────────────────────────────────────

const Hide = Node.create({
    name: 'hide',
    group: 'block',
    content: 'block+',
    defining: true,
    parseHTML() { return [{ tag: 'div.hidden' }] },
    renderHTML() { return ['div', { class: 'hidden' }, 0] },
    addCommands() {
        return {
            // Как у спойлера: строки выделения или строка с курсором
            insertHide: () => ({ state, commands }) =>
                commands.wrapIn(this.name)
                || (state.selection.empty && commands.insertContent({ type: this.name, content: [{ type: 'paragraph' }] })),
        }
    },
})

// ─── Utils ────────────────────────────────────────────────────────────────────

function rgbToHex(html) {
    return html.replace(/rgb\((\d+),\s*(\d+),\s*(\d+)\)/g, (_, r, g, b) =>
        '#' + [r, g, b].map(x => parseInt(x).toString(16).padStart(2, '0')).join('')
    )
}

// Когда clearNodes() конвертирует code block в параграф, переносы строк
// становятся буквальными \n внутри <p>, которые браузер схлопывает в пробел.
// Нормализуем их в <br>.
function fixNewlines(html) {
    return html.replace(/(<p\b[^>]*>)([\s\S]*?)(<\/p>)/g, (_, open, content, close) =>
        open + content.replace(/\n/g, '<br>') + close
    )
}

// В скрытую textarea уходит то, что уйдёт в базу. getHTML() отдаёт цвета как rgb(),
// переносы из блоков кода — как \n, а пустые абзацы копятся по краям: onCreate
// добивает ими документ вокруг картинок и видео, иначе некуда поставить курсор.
function serializeToTextarea(editor, textarea) {
    textarea.value = fixNewlines(rgbToHex(editor.getHTML()))
        .replace(/(<p><\/p>)+/g, '<p></p>')
        .replace(/^(<p><\/p>)+|(<p><\/p>)+$/g, '')
}

// Выделение мышью часто задевает край соседней строки: начинается в конце предыдущей
// или кончается в начале следующей. Для блочных кнопок этот край ничего не значит,
// а превращается в пустую строку в коде или в лишний абзац в цитате. Сдвигаем края
// выделения к тексту, которого оно реально касается
function trimBlockSelection(editor) {
    const { state } = editor
    const { empty } = state.selection
    let { from, to } = state.selection

    if (empty) return

    const $from = state.doc.resolve(from)
    if ($from.parent.isTextblock && $from.parentOffset === $from.parent.content.size) {
        const next = Selection.findFrom(state.doc.resolve($from.after()), 1, true)
        if (next && next.from < to) from = next.from
    }

    const $to = state.doc.resolve(to)
    if ($to.parent.isTextblock && $to.parentOffset === 0) {
        const prev = Selection.findFrom(state.doc.resolve($to.before()), -1, true)
        if (prev && prev.to > from) to = prev.to
    }

    if (from !== state.selection.from || to !== state.selection.to) {
        editor.commands.setTextSelection({ from, to })
    }
}

// Цитата, спойлер и скрытый текст — контейнеры: повторное нажатие кнопки снимает
// весь блок, а не выносит из него одну строку с курсором, как делает lift()
function unwrapInTr(tr, typeName) {
    const { $from } = tr.selection

    for (let depth = $from.depth; depth > 0; depth--) {
        const node = $from.node(depth)

        if (node.type.name === typeName) {
            const pos = $from.before(depth)
            const { from, to } = tr.selection
            tr.replaceWith(pos, pos + node.nodeSize, node.content)
            // Замена целиком уводит курсор за блок — возвращаем его на то же место в тексте,
            // сдвинув на снятый открывающий тег
            tr.setSelection(TextSelection.create(tr.doc, from - 1, to - 1))

            return true
        }
    }

    return false
}

// Позиции переносов строк в текстовом блоке: <br> от Shift-Enter и старых сообщений
// или буквальный \n — в блоке кода и в абзаце, оставшемся от него
function lineBreaks(node, pos) {
    const breaks = []
    node.forEach((child, offset) => {
        const at = pos + 1 + offset
        if (child.type.name === 'hardBreak') {
            breaks.push(at)
        } else if (child.isText) {
            for (let i = child.text.indexOf('\n'); i !== -1; i = child.text.indexOf('\n', i + 1)) {
                breaks.push(at + i)
            }
        }
    })
    return breaks
}

// Режет текстовые блоки по переносам: перенос исчезает, строки становятся соседними
// блоками того же типа. Края выделения остаются на тех же символах: на месте разреза
// конец и курсор прижимаются к строке перед ним, начало — к строке после
function cutLines(tr, breaks) {
    if (!breaks.length) return

    const { selection } = tr
    const steps = tr.steps.length

    // С конца, чтобы ранние позиции не съезжали. split() вставляет границу блоков
    // перед переносом, поэтому сам перенос оказывается на две позиции дальше
    ;[...breaks].sort((a, b) => b - a).forEach(at => tr.split(at).delete(at + 2, at + 3))

    // «Выделить всё» не текстовое и переносится как есть
    if (selection instanceof TextSelection) {
        const mapping = tr.mapping.slice(steps)
        tr.setSelection(TextSelection.create(
            tr.doc,
            mapping.map(selection.from, selection.empty ? -1 : 1),
            mapping.map(selection.to, -1),
        ))
    }
}

// Блок кода снимается в абзацы по одному на строку, какими он и собирался.
// toggleCodeBlock и clearNodes() склеили бы их в один абзац, где строки разделены \n:
// выглядит как отдельные строки, а следующая блочная кнопка захватила бы его целиком
function codeBlocksToParagraphs(tr, blocks) {
    const steps = tr.steps.length
    cutLines(tr, blocks.flatMap(({ node, pos }) => lineBreaks(node, pos)))

    const mapping = tr.mapping.slice(steps)
    blocks.forEach(({ node, pos }) => {
        tr.setBlockType(mapping.map(pos), mapping.map(pos + node.nodeSize), tr.doc.type.schema.nodes.paragraph)
    })
}

function unwrapCodeBlock(editor) {
    return editor.chain().focus().command(({ tr }) => {
        const { $from } = tr.selection
        if ($from.parent.type.name !== 'codeBlock') return false

        codeBlocksToParagraphs(tr, [{ node: $from.parent, pos: $from.before() }])

        return true
    }).run()
}

// Ластик снимает задетые выделением блоки кода целиком, а не только строки под выделением
function clearFormat(editor) {
    return editor.chain().focus().command(({ tr }) => {
        const blocks = []
        tr.doc.nodesBetween(tr.selection.from, tr.selection.to, (node, pos) => {
            if (node.type.name === 'codeBlock') blocks.push({ node, pos })
            return node.type.name !== 'codeBlock'
        })
        codeBlocksToParagraphs(tr, blocks)

        return true
    }).unsetAllMarks().clearNodes().run()
}

function unwrapBlock(editor, typeName) {
    return editor.chain().focus().command(({ tr }) => unwrapInTr(tr, typeName)).run()
}

// Абзац с переносами строк — единый блок, поэтому список, код или цитата оборачивают
// его целиком, куда бы ни попало выделение. Перед блочной кнопкой абзац режется по
// переносам вокруг выделенных строк: они становятся отдельными абзацами, а соседние
// невыделенные остаются склеенными, как были
function splitHardBreaks(editor) {
    if (editor.isActive('listItem')) return

    const { state } = editor
    const { from, to, empty } = state.selection

    // Строка выделена, если выделен её текст. Край выделения, задевший только конец
    // или начало строки, её не захватывает — как у trimBlockSelection для абзацев
    const isSelected = (start, end) => empty
        ? start <= from && from <= end
        : end > from && start < to

    const cuts = []
    state.doc.nodesBetween(from, to, (node, pos) => {
        if (node.type.name !== 'paragraph') return true

        const breaks = lineBreaks(node, pos)
        const starts = [pos + 1, ...breaks.map(at => at + 1)]
        const ends = [...breaks, pos + node.nodeSize - 1]

        // Перенос режется, если выделена строка перед ним или после него
        breaks.forEach((at, i) => {
            if (isSelected(starts[i], ends[i]) || isSelected(starts[i + 1], ends[i + 1])) cuts.push(at)
        })

        return false
    })
    if (!cuts.length) return

    const { tr } = state
    cutLines(tr, cuts)
    editor.view.dispatch(tr)
}

// Блочные кнопки (списки, код, цитата, спойлер, скрытый текст) оборачивают целые
// абзацы, которых касается выделение. Сначала выделенные строки вырезаются из абзацев
// с переносами, потом края выделения сдвигаются с соседних абзацев, задетых краем
function prepareBlockSelection(editor) {
    splitHardBreaks(editor)
    trimBlockSelection(editor)
}

// При вставке оставляем только наши классы: по ним опознаются упоминания,
// стикеры, спойлеры, скрытый текст и видео. style снимаем целиком — Chrome
// при копировании переносит в него стили страницы-источника, и простой текст
// приезжал чёрным на белом фоне или выровненным по ширине
const PASTE_CLASSES = {
    a:       ['user'],
    img:     ['sticker'],
    details: ['spoiler'],
    div:     ['hidden', 'video'],
    video:   ['video'],
}

function cleanPastedAttrs(el) {
    const classes = (PASTE_CLASSES[el.tagName.toLowerCase()] || []).filter(name => el.classList.contains(name))

    el.removeAttribute('class')
    el.removeAttribute('style')

    if (classes.length) el.setAttribute('class', classes.join(' '))
}

// Медиа грузится только по http(s), ссылка может вести ещё на почту и телефон
function validateUrl(url) {
    if (!url) return false
    if (!/^https?:\/\//i.test(url)) {
        notyf.error(__('editor.invalid_url'))
        return false
    }
    return true
}

function validateLink(url) {
    if (!url) return false
    if (!/^(https?:\/\/|mailto:|tel:)/i.test(url)) {
        notyf.error(__('editor.invalid_link'))
        return false
    }
    return true
}

const linkMark = href => ({ type: 'link', attrs: { href, target: null } })

/* Новая ссылка: один вопрос — адрес; текстом становится выделение или сам адрес */
async function insertLink(editor) {
    const { from, to } = editor.state.selection
    const selected = editor.state.doc.textBetween(from, to, '')
    const url = await window.askValue(__('editor.url_link') + ':', selected)

    if (url === null || !validateLink(url)) return

    if (selected) {
        editor.chain().focus().setLink(linkMark(url).attrs).run()
    } else {
        editor.chain().focus().insertContent({ type: 'text', text: url, marks: [linkMark(url)] }).run()
    }
}

/* Существующая ссылка: адрес и текст. Пустой адрес снимает ссылку, отмена ничего не меняет */
async function editLink(editor) {
    const href = editor.getAttributes('link').href || ''

    // Выделяем всю ссылку, чтобы взять её текст и потом заменить целиком
    editor.chain().focus().extendMarkRange('link').run()
    const { from, to } = editor.state.selection
    const text = editor.state.doc.textBetween(from, to, '')

    const values = await window.askValues('', [
        { label: __('editor.url_link') + ':', value: href },
        { label: __('editor.link_text') + ':', value: text },
    ])

    if (values === null) return

    const [url, newText] = values

    if (url === '') {
        editor.chain().focus().unsetLink().run()
        return
    }

    if (!validateLink(url)) return

    // Текст не менялся — только адрес, чтобы не потерять форматирование внутри ссылки
    if (!newText || newText === text) {
        editor.chain().focus().setLink(linkMark(url).attrs).run()
    } else {
        editor.chain().focus().insertContent({ type: 'text', text: newText, marks: [linkMark(url)] }).run()
    }
}

function promptLink(editor) {
    return editor.isActive('link') ? editLink(editor) : insertLink(editor)
}

function positionDropdown(btn, menu) {
    const rect = btn.getBoundingClientRect()
    menu.style.top  = (rect.bottom + 4) + 'px'
    menu.style.left = rect.left + 'px'
    requestAnimationFrame(() => {
        const overflow = menu.getBoundingClientRect().right - window.innerWidth + 8
        if (overflow > 0) menu.style.left = Math.max(8, parseFloat(menu.style.left) - overflow) + 'px'
    })
}

// ─── Toolbar ──────────────────────────────────────────────────────────────────

const COLORS    = ['#6b7280', '#f59e0b', '#f97316', '#ef4444', '#3b82f6', '#8b5cf6', '#22c55e', '#ec4899', '#06b6d4']
const BG_COLORS = ['#6b7280', '#ca8a04', '#ea580c', '#dc2626', '#2563eb', '#7c3aed', '#16a34a', '#db2777', '#0891b2']

const SIZES = [
    { get label() { return __('editor.size_xs') }, value: '0.7em'  },
    { get label() { return __('editor.size_sm') }, value: '0.85em' },
    { get label() { return __('editor.size_md') }, value: null      },
    { get label() { return __('editor.size_lg') }, value: '1.3em'  },
    { get label() { return __('editor.size_xl') }, value: '1.6em'  },
]

function closeDropdowns() {
    document.querySelectorAll('.tiptap-dropdown-menu.is-open').forEach(m => m.classList.remove('is-open'))
}

// Кнопка тулбара/меню: mousedown вместо click, чтобы редактор не терял фокус
function iconButton(icon, title, action, className = 'tiptap-btn') {
    const el = document.createElement('button')
    el.type = 'button'
    el.className = className
    el.title = title
    el.innerHTML = `<i class="fas ${icon}"></i>`
    el.addEventListener('mousedown', e => { e.preventDefault(); action() })
    return el
}

function menuItem(icon, title, action) {
    const el = iconButton(icon, title, action, 'tiptap-menu-item')
    el.insertAdjacentText('beforeend', ' ' + title)
    return el
}

document.addEventListener('click', closeDropdowns)

document.addEventListener('scroll', (e) => {
    document.querySelectorAll('.tiptap-dropdown-menu.is-open').forEach(m => {
        if (m.contains(e.target)) return  // скролл внутри самого меню — не трогаем позицию
        if (m._reposition) m._reposition()
        else if (m._anchorBtn) positionDropdown(m._anchorBtn, m)
    })
}, true)

// ─── Sticker picker ───────────────────────────────────────────────────────────

let stickerCache = null

async function getStickerData() {
    if (stickerCache) return stickerCache
    try {
        const resp = await fetch('/ajax/getstickers')
        stickerCache = await resp.json() // [{name: '/uploads/...', code: ':D'}, ...]
    } catch {
        stickerCache = []
    }
    return stickerCache
}

function makeStickerPicker(editor) {
    const panel = document.createElement('div')
    panel.className = 'tiptap-dropdown-menu tiptap-sticker-panel'
    document.body.appendChild(panel)

    let loaded = false

    function renderStickers(stickers, grid) {
        grid.innerHTML = ''
        stickers.forEach(({ name, code }) => {
            const img = document.createElement('img')
            img.src = name
            img.alt = code
            img.title = code
            img.addEventListener('mousedown', e => {
                e.preventDefault()
                e.stopPropagation()
                editor.chain().focus().insertSticker({ src: name, alt: code }).insertContent(' ').run()
                panel.classList.remove('is-open')
            })
            grid.appendChild(img)
        })
    }

    async function openPanel() {
        if (!loaded) {
            panel.innerHTML = '<span class="tiptap-sticker-loading">...</span>'
            panel.classList.add('is-open')
            positionPanel()

            const categories = await getStickerData()
            panel.innerHTML = ''

            if (!categories.length) return

            const tabs = document.createElement('div')
            tabs.className = 'tiptap-sticker-tabs'

            const grid = document.createElement('div')
            grid.className = 'tiptap-sticker-grid'

            categories.forEach((cat, i) => {
                const tab = document.createElement('button')
                tab.type = 'button'
                tab.className = 'tiptap-sticker-tab' + (i === 0 ? ' is-active' : '')
                tab.textContent = cat.name
                tab.addEventListener('mousedown', e => e.preventDefault())
                tab.addEventListener('click', e => {
                    e.stopPropagation()
                    tabs.querySelectorAll('.tiptap-sticker-tab').forEach(t => t.classList.remove('is-active'))
                    tab.classList.add('is-active')
                    renderStickers(cat.stickers, grid)
                })
                tabs.appendChild(tab)
            })

            panel.appendChild(tabs)
            panel.appendChild(grid)
            renderStickers(categories[0].stickers, grid)
            loaded = true
            positionPanel()
        } else {
            positionPanel()
            panel.classList.add('is-open')
        }
    }

    function positionPanel() {
        const vw   = window.innerWidth
        const rect = panel._anchorBtn.getBoundingClientRect()
        // Горизонталь: ограничиваем ширину экраном и прижимаем влево если вылезает
        const panelWidth = Math.min(360, vw - 16)
        panel.style.width = panelWidth + 'px'
        panel.style.left  = Math.max(8, Math.min(rect.left, vw - panelWidth - 8)) + 'px'
        // Вертикаль: вниз или вверх в зависимости от места
        const spaceBelow = window.innerHeight - rect.bottom
        if (spaceBelow < 300 && rect.top > 300) {
            panel.style.top    = 'auto'
            panel.style.bottom = (window.innerHeight - rect.top + 4) + 'px'
        } else {
            panel.style.top    = (rect.bottom + 4) + 'px'
            panel.style.bottom = 'auto'
        }
    }

    // Своё позиционирование: панель шире обычного меню и умеет открываться вверх
    panel._reposition = positionPanel

    return dropdownButton('fa-smile', __('editor.sticker'), panel, openPanel)
}

// Кнопка выпадающего меню: клик закрывает остальные меню и открывает своё,
// повторный — закрывает. open показывает меню, кнопка к этому времени — его якорь
function dropdownButton(icon, title, menu, open) {
    const wrap = document.createElement('div')
    wrap.className = 'tiptap-dropdown'

    const btn = document.createElement('button')
    btn.type = 'button'
    btn.className = 'tiptap-btn'
    btn.title = title
    btn.innerHTML = `<i class="fas ${icon}"></i><i class="fas fa-chevron-down tiptap-dd-arrow"></i>`

    btn.addEventListener('mousedown', e => e.preventDefault())
    btn.addEventListener('click', e => {
        e.stopPropagation()
        const wasOpen = menu.classList.contains('is-open')
        closeDropdowns()
        if (!wasOpen) {
            menu._anchorBtn = btn
            // Меню живёт в body, но в открытом диалоге всё вне его недоступно:
            // там меню переезжает в диалог
            floatingHost(btn).appendChild(menu)
            open()
        }
    })

    wrap.appendChild(btn)
    wrap._dropdownBtn = btn
    return wrap
}

// Куда вешать всплывающее меню редактора: в диалог, если редактор в нём, иначе в body
function floatingHost(el) {
    return el.closest('dialog') ?? document.body
}

function makeDropdown(icon, title, items, extraClass = '') {
    const menu = document.createElement('div')
    menu.className = 'tiptap-dropdown-menu' + (extraClass ? ' ' + extraClass : '')
    items.forEach(item => menu.appendChild(item))
    document.body.appendChild(menu)

    return dropdownButton(icon, title, menu, () => {
        positionDropdown(menu._anchorBtn, menu)
        menu.classList.add('is-open')
    })
}

// ─── Mention suggestion ───────────────────────────────────────────────────────

// Устаревшие ответы плагин отбрасывает сам; signal отменяет и сами запросы,
// а debounce не шлёт их на каждую букву
const suggestion = {
    char: '@',
    minQueryLength: 2,
    debounce: 200,

    items: async ({ query, signal }) => {
        const res = await fetch('/search-users?query=' + encodeURIComponent(query), { signal })
        return res.ok ? await res.json() : []
    },

    render: () => {
        let el, selectedIndex = 0, items = [], command

        function render() {
            el.innerHTML = ''
            el.style.display = items.length ? 'block' : 'none'
            items.forEach((item, i) => {
                const div = document.createElement('div')
                div.className = 'mention-item' + (i === selectedIndex ? ' mention-item-selected' : '')
                div.textContent = '@' + item.login + (item.name && item.name !== item.login ? ' — ' + item.name : '')
                div.addEventListener('mousedown', e => {
                    e.preventDefault()
                    command(item)
                })
                el.appendChild(div)
            })
        }

        function apply(props) {
            command = props.command
            items = props.items
            selectedIndex = 0

            const rect = props.clientRect()
            el.style.top = rect.bottom + 'px'
            el.style.left = rect.left + 'px'

            render()
        }

        return {
            onStart(props) {
                el = document.createElement('div')
                el.className = 'mention-dropdown'
                el.style.display = 'none'
                el.style.position = 'fixed'
                floatingHost(props.editor.view.dom).appendChild(el)

                apply(props)
            },

            onUpdate: apply,

            onKeyDown(props) {
                if (props.event.key === 'ArrowDown') {
                    selectedIndex = (selectedIndex + 1) % items.length
                    render()
                    return true
                }
                if (props.event.key === 'ArrowUp') {
                    selectedIndex = (selectedIndex - 1 + items.length) % items.length
                    render()
                    return true
                }
                if (props.event.key === 'Enter') {
                    if (items[selectedIndex]) command(items[selectedIndex])
                    return true
                }
                return false
            },

            onExit() {
                el?.remove()
            },
        }
    },

    command({ editor, range, props }) {
        editor.chain().focus().deleteRange(range).insertContent({
            type: 'mention',
            attrs: { id: props.login, label: props.login },
        }).insertContent(' ').run()
    },
}

function buildToolbar(editor, textarea, uploadImagesFn) {
    const bar = document.createElement('div')
    bar.className = 'tiptap-toolbar'

    const activeButtons = []

    function btn(icon, title, action, getActive = null) {
        const el = iconButton(icon, title, action)
        if (getActive) activeButtons.push({ el, getActive })
        bar.appendChild(el)
        return el
    }

    function sep() {
        const el = document.createElement('span')
        el.className = 'tiptap-sep'
        bar.appendChild(el)
    }

    function dropdown(el) { bar.appendChild(el) }

    btn('fa-bold',          __('editor.bold'),      () => editor.chain().focus().toggleBold().run(),      () => editor.isActive('bold'))
    btn('fa-italic',        __('editor.italic'),    () => editor.chain().focus().toggleItalic().run(),    () => editor.isActive('italic'))
    btn('fa-underline',     __('editor.underline'), () => editor.chain().focus().toggleUnderline().run(), () => editor.isActive('underline'))
    btn('fa-strikethrough', __('editor.strike'),    () => editor.chain().focus().toggleStrike().run(),   () => editor.isActive('strike'))
    sep()

    // Палитра: свотчи, свой цвет и сброс. set/unset — команды редактора, attr — что подсвечивать
    function colorDropdown({ icon, title, colors, customTitle, resetTitle, set, unset, attr }) {
        const swatches = colors.map(color => {
            const el = document.createElement('button')
            el.type = 'button'
            el.className = 'tiptap-color-swatch'
            el.title = color
            el.style.background = color
            el.addEventListener('mousedown', e => { e.preventDefault(); set(color) })
            return el
        })

        const custom = document.createElement('input')
        custom.type = 'color'
        custom.title = customTitle
        custom.className = 'tiptap-color-custom'
        custom.addEventListener('input', () => set(custom.value))

        const reset = document.createElement('button')
        reset.type = 'button'
        reset.className = 'tiptap-color-swatch tiptap-color-reset'
        reset.title = resetTitle
        reset.addEventListener('mousedown', e => { e.preventDefault(); unset() })

        const dd = makeDropdown(icon, title, [...swatches, custom, reset], 'tiptap-colors-menu')
        dropdown(dd)
        activeButtons.push({ el: dd._dropdownBtn, getActive: () => !!editor.getAttributes('textStyle')[attr] })
    }

    colorDropdown({
        icon: 'fa-palette', title: __('editor.color'), colors: COLORS,
        customTitle: __('editor.custom_color'), resetTitle: __('editor.reset_color'), attr: 'color',
        set: color => editor.chain().focus().setColor(color).run(),
        unset: () => editor.chain().focus().unsetColor().run(),
    })

    colorDropdown({
        icon: 'fa-fill-drip', title: __('editor.bg_color'), colors: BG_COLORS,
        customTitle: __('editor.custom_bg'), resetTitle: __('editor.reset_bg'), attr: 'backgroundColor',
        set: color => editor.chain().focus().setHighlight({ color }).run(),
        unset: () => editor.chain().focus().unsetHighlight().run(),
    })

    const sizeItems = SIZES.map(({ label, value }) => {
        const el = document.createElement('button')
        el.type = 'button'
        el.className = 'tiptap-size-item'
        el.textContent = label
        el.addEventListener('mousedown', e => {
            e.preventDefault()
            value ? editor.chain().focus().setFontSize(value).run()
                  : editor.chain().focus().unsetFontSize().run()
        })
        return el
    })
    const sizeDd = makeDropdown('fa-font', __('editor.font_size'), sizeItems)
    dropdown(sizeDd)
    activeButtons.push({ el: sizeDd._dropdownBtn, getActive: () => !!editor.getAttributes('textStyle').fontSize })
    sep()

    const listItems = [
        { icon: 'fa-list-ul', title: __('editor.bullet_list'),  action: () => { prepareBlockSelection(editor); editor.chain().focus().toggleBulletList().run()  } },
        { icon: 'fa-list-ol', title: __('editor.ordered_list'), action: () => { prepareBlockSelection(editor); editor.chain().focus().toggleOrderedList().run() } },
    ].map(({ icon, title, action }) => menuItem(icon, title, action))
    const listDd = makeDropdown('fa-list-ul', __('editor.lists'), listItems)
    dropdown(listDd)
    activeButtons.push({ el: listDd._dropdownBtn, getActive: () =>
        editor.isActive('bulletList') || editor.isActive('orderedList')
    })

    const alignItems = [
        { icon: 'fa-align-left',   title: __('editor.align_left'),   align: 'left'   },
        { icon: 'fa-align-center', title: __('editor.align_center'), align: 'center' },
        { icon: 'fa-align-right',  title: __('editor.align_right'),  align: 'right'  },
    ].map(({ icon, title, align }) => menuItem(icon, title, () => editor.chain().focus().setTextAlign(align).run()))
    const alignDd = makeDropdown('fa-align-left', __('editor.alignment'), alignItems)
    dropdown(alignDd)
    activeButtons.push({ el: alignDd._dropdownBtn, getActive: () =>
        editor.isActive({ textAlign: 'center' }) || editor.isActive({ textAlign: 'right' })
    })

    function makeMenuSep() {
        const el = document.createElement('hr')
        el.className = 'tiptap-menu-sep'
        return el
    }

    const tableMenuItems = [
        menuItem('fa-table',          __('editor.table_insert'),         () => editor.chain().focus().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run()),
        makeMenuSep(),
        menuItem('fa-arrow-up',       __('editor.table_row_before'),     () => editor.chain().focus().addRowBefore().run()),
        menuItem('fa-arrow-down',     __('editor.table_row_after'),      () => editor.chain().focus().addRowAfter().run()),
        menuItem('fa-trash-alt',      __('editor.table_row_delete'),     () => editor.chain().focus().deleteRow().run()),
        makeMenuSep(),
        menuItem('fa-arrow-left',     __('editor.table_col_before'),     () => editor.chain().focus().addColumnBefore().run()),
        menuItem('fa-arrow-right',    __('editor.table_col_after'),      () => editor.chain().focus().addColumnAfter().run()),
        menuItem('fa-trash-alt',      __('editor.table_col_delete'),     () => editor.chain().focus().deleteColumn().run()),
        makeMenuSep(),
        menuItem('fa-times-circle',   __('editor.table_delete'),         () => editor.chain().focus().deleteTable().run()),
    ]
    const tableDd = makeDropdown('fa-table', __('editor.table'), tableMenuItems)
    dropdown(tableDd)
    activeButtons.push({ el: tableDd._dropdownBtn, getActive: () => editor.isActive('table') })
    sep()

    btn('fa-link', __('editor.link'), () => promptLink(editor), () => editor.isActive('link'))

    btn('fa-image', __('editor.image'), async () => {
        const url = await window.askValue(__('editor.url_image') + ':')
        if (!validateUrl(url)) return

        const imagePattern = /\.(jpe?g|png|gif|webp|bmp|svg)(\?.*)?$/i
        if (imagePattern.test(url)) {
            editor.chain().focus().setImage({ src: url }).run()
            return
        }

        // Страница, а не картинка: сервер ищет на ней прямую ссылку. Сбой запроса —
        // то же, что «не нашлось»: вставляем как есть и предупреждаем
        let image = null
        try {
            const data = await fetch('/ajax/resolve-image?url=' + encodeURIComponent(url)).then(r => r.json())
            image = data.image
        } catch {}

        if (image) {
            editor.chain().focus().setImage({ src: image }).run()
        } else {
            editor.chain().focus().setImage({ src: url }).run()
            notyf.warning(__('editor.image_not_found'))
        }
    })

    // Кнопка загрузки файла (только если есть data-relate-type)
    if (textarea.dataset.relateType) {
        btn('fa-cloud-arrow-up', __('editor.upload_image'), () => {
            const input = document.createElement('input')
            input.type = 'file'
            input.accept = 'image/*,video/*'
            input.multiple = true
            input.onchange = () => uploadImagesFn(editor, input.files)
            input.click()
        })
    }

    btn('fa-play-circle', __('editor.video'), async () => {
        const url = await window.askValue(__('editor.url_video') + ':')
        if (!validateUrl(url)) return
        editor.chain().focus().insertVideo(url).run()
    })

    btn('fa-music', __('editor.audio'), async () => {
        const url = await window.askValue(__('editor.url_audio') + ':')
        if (!validateUrl(url)) return
        editor.chain().focus().insertAudio(url).run()
    })
    sep()

    // Блок-контейнер: внутри него кнопка снимает его целиком, иначе спрашивает
    // (если нужно — отмена ничего не делает) и оборачивает строки выделения
    function blockButton(icon, title, type, wrap, ask = null) {
        btn(icon, title, async () => {
            if (editor.isActive(type)) return unwrapBlock(editor, type)

            const value = ask ? await ask() : ''
            if (value === null) return

            prepareBlockSelection(editor)
            wrap(value)
        }, () => editor.isActive(type))
    }

    blockButton('fa-plus-square', __('editor.spoiler'), 'spoiler',
        title => editor.chain().focus().insertSpoiler(title || __('editor.spoiler')).run(),
        () => window.askValue(__('editor.spoiler_title') + ':', __('editor.spoiler')))
    blockButton('fa-eye-slash', __('editor.hide'), 'hide',
        () => editor.chain().focus().insertHide().run())
    blockButton('fa-quote-right', __('editor.quote'), 'blockquote',
        author => editor.chain().focus().toggleBlockquote(author || null).run(),
        () => window.askValue(__('editor.quote_author') + ':'))
    btn('fa-code', __('editor.code_block'),
        () => {
            if (editor.isActive('codeBlock')) {
                unwrapCodeBlock(editor)
            } else {
                // Как цитата и спойлер — целыми строками, которых касается выделение,
                // без выделения — строкой с курсором.
                // Не setCodeBlock: он сделал бы из каждой строки отдельный блок кода
                prepareBlockSelection(editor)
                const { $from, $to } = editor.state.selection
                const range = $from.blockRange($to)
                if (!range) return

                const { doc, selection } = editor.state
                const text = doc.textBetween(range.start, range.end, '\n', '\n')
                // Каретка остаётся на том же месте текста, а не уезжает в конец блока
                const offset = pos => doc.textBetween(range.start, pos, '\n', '\n').length
                const from = range.start + 1 + offset(selection.from)
                const to = range.start + 1 + offset(selection.to)

                editor.chain().focus()
                    .insertContentAt({ from: range.start, to: range.end }, { type: 'codeBlock', content: text ? [{ type: 'text', text }] : [] })
                    .setTextSelection({ from, to })
                    .run()
            }
        },
        () => editor.isActive('codeBlock'))
    sep()

    dropdown(makeStickerPicker(editor))
    sep()

    btn('fa-eraser', __('editor.clear_format'), () => clearFormat(editor))

    function updateActive() {
        activeButtons.forEach(({ el, getActive }) => el.classList.toggle('is-active', getActive()))
    }
    // Смена выделения — тоже транзакция, отдельный selectionUpdate считал бы всё дважды
    editor.on('transaction', updateActive)

    return bar
}

// ─── Init ─────────────────────────────────────────────────────────────────────

function initEditor(textarea) {
    const maxLength   = parseInt(textarea.getAttribute('maxlength')) || null
    const placeholder = textarea.getAttribute('placeholder') || ''
    const wasRequired = textarea.hasAttribute('required')

    const wrapper = document.createElement('div')
    wrapper.className = 'tiptap-wrapper'
    textarea.parentNode.insertBefore(wrapper, textarea)

    const editorEl = document.createElement('div')
    editorEl.className = 'tiptap-editor-content'
    const rows = parseInt(textarea.getAttribute('rows'))
    if (rows) {
        const height = rows * 24 + 22
        editorEl.style.minHeight = height + 'px'
        editorEl.style.height = height + 'px'
    }
    wrapper.appendChild(editorEl)

    textarea.style.display = 'none'
    textarea.removeAttribute('required')
    textarea.removeAttribute('maxlength') // maxlength по HTML бессмысленен — считаем текст

    if (textarea.closest('.is-invalid')) {
        wrapper.classList.add('is-invalid')
    }

    let isChanged = false
    // Плагины могут диспатчить нормализующую транзакцию ещё во время new Editor(),
    // тогда onUpdate срабатывает до инициализации editor/counterEl ниже (TDZ).
    // Считаем редактор готовым только после полной настройки.
    let ready = false

    // === Image Upload Helper ===
    async function uploadImage(editor, file, pos, fail, pending) {
        const failed = message => {
            pending?.remove()
            fail(message)
            return null
        }

        // Проверка типа файла
        if (!file.type.startsWith('image/') && !file.type.startsWith('video/')) {
            return failed(__('editor.upload_failed') + ': ' + __('editor.unsupported_format'))
        }

        const formData = new FormData()
        formData.append('file', file)

        const type = textarea.dataset.relateType || null
        const id = textarea.dataset.relateId || 0
        if (type) formData.append('type', type)
        if (id) formData.append('id', id)

        try {
            const response = await fetch('/ajax/file/upload', {
                method: 'POST',
                body: formData,
                headers: { 'X-CSRF-TOKEN': csrfToken }
            })

            // Отказ nginx приходит страницей, а не json
            if (response.status === 413) {
                return failed(__('request_too_large'))
            }

            const data = await response.json()

            if (data.success && data.path) {
                const src = data.source || data.path
                editor.chain().focus().insertContentAt(pos ?? editor.state.selection.from, {
                    type: data.type === 'video' ? 'video' : 'image',
                    attrs: { src },
                }).run()

                // Файл попадает и в список вложений под формой — на место своей заглушки
                const scope = textarea.closest('form') ?? document
                renderFile(scope, scope.querySelector('.js-files'), data, pending)
                renderFileInPool(scope, data)

                // Позиция сразу за вставленным — туда встанет следующий файл пачки.
                // Путь у каждой загрузки свой, по нему узел и находится
                let next = null
                editor.state.doc.descendants((node, at) => {
                    if (node.attrs?.src === src) next = at + node.nodeSize
                })
                return next
            }

            return failed(data.message || __('editor.upload_failed'))
        } catch (error) {
            return failed(__('editor.upload_error'))
        }
    }

    // Файлы уходят по очереди: сервер сверяет лимит maxfiles с уже загруженными,
    // параллельные запросы проскочили бы проверку вместе. Первый встаёт в pos
    // (точку броска) или под курсор, следующие — сразу за предыдущим.
    // Одинаковая ошибка (лимит у оставшихся) — один раз
    async function uploadImages(editor, files, pos = null) {
        const shown = new Set()
        const fail = message => {
            if (!shown.has(message)) notyf.error(message)
            shown.add(message)
        }

        // Заглушки со спиннером — в списке вложений под формой, по одной на файл
        const scope = textarea.closest('form') ?? document
        const queue = takeAllowed(scope, [...files], fail)
            .map(file => [file, renderPending(scope.querySelector('.js-files'), file.name)])

        let at = pos
        for (const [file, pending] of queue) {
            at = await uploadImage(editor, file, at, fail, pending) ?? at
        }
    }
    // ============================

    /* Картинка, уже прикреплённая к форме: перенос её миниатюры или копия со страницы
       вставляет ту же ссылку, а не грузит файл заново. Браузер кладёт в перенос и саму
       картинку под серверным именем — загрузчик принимал её за новый файл,
       а защита от повтора по имени её не узнавала.
       Только перенос из одной картинки: кусок текста с картинкой вставляет сам
       редактор, иначе текст терялся бы */
    function attachedMedia(dataTransfer) {
        if (!dataTransfer) return null

        const pathOf = src => { try { return new URL(src, location.href).pathname } catch { return null } }
        let source = null

        const html = dataTransfer.getData('text/html')
        if (html) {
            const body = new DOMParser().parseFromString(html, 'text/html').body
            const found = body.querySelectorAll('img[src], video[src]')
            if (found.length !== 1 || body.textContent.trim()) return null

            source = found[0].getAttribute('src')
        } else {
            const links = (dataTransfer.getData('text/uri-list') || '')
                .split('\n')
                .map(line => line.trim())
                .filter(line => line && !line.startsWith('#'))
            if (links.length !== 1) return null

            source = links[0]
        }

        const path = pathOf(source)
        if (!path) return null

        const scope = textarea.closest('form') ?? document
        const media = [...scope.querySelectorAll('.js-files img[src], .js-files video[src]')]
            .find(el => pathOf(el.getAttribute('src')) === path)

        return media
            ? { type: media.tagName === 'VIDEO' ? 'video' : 'image', attrs: { src: pathOf(media.getAttribute('src')) } }
            : null
    }

    const editor = new Editor({
        element: editorEl,
        editorProps: {
            // Прикреплённая картинка вставляется ссылкой, загрузчик её не видит,
            // уже стоящая в тексте — переезжает. moved — перенос внутри редактора, его ProseMirror делает сам
            handleDrop(view, event, slice, moved) {
                const media = !moved && attachedMedia(event.dataTransfer)
                if (!media) return false

                const pos = view.posAtCoords({ left: event.clientX, top: event.clientY })?.pos ?? view.state.selection.from
                event.preventDefault()
                placeMedia(editor, media, pos)

                return true
            },
            handlePaste(view, event) {
                const media = attachedMedia(event.clipboardData)
                if (!media) return false

                event.preventDefault()
                placeMedia(editor, media)

                return true
            },
            // Клик по ссылке открывает диалог правки. У ссылок pointer-events: none,
            // поэтому event.target — абзац, и попадание проверяется по геометрии.
            // Выделение здесь ещё старое: ProseMirror переставит курсор только после
            // обработчика, поэтому ссылка ищется по позиции клика, а курсор ставится вручную
            handleClick(view, pos, event) {
                const { clientX: x, clientY: y } = event
                const hit = [...view.dom.querySelectorAll('a:not(.user)')].some(a =>
                    [...a.getClientRects()].some(r => x >= r.left && x <= r.right && y >= r.top && y <= r.bottom)
                )
                if (!hit) return false

                const isLink = mark => mark.type.name === 'link'
                const $pos = view.state.doc.resolve(pos)
                // На левой границе marks() пуст (inclusive: false) — сдвигаемся на символ внутрь
                const inside = $pos.marks().some(isLink) ? pos : $pos.nodeAfter?.marks.some(isLink) ? pos + 1 : null
                if (inside === null) return false

                editor.commands.setTextSelection(inside)
                editLink(editor)

                // true — курсор уже поставлен, иначе ProseMirror сбросит выделение
                return true
            },
            transformPastedText(text) {
                return text
                    .split('\n')
                    .map(line => line.trimEnd())
                    .join('\n')
                    .replace(/\n{3,}/g, '\n\n')
            },
            transformPastedHTML(html) {
                const doc = new DOMParser().parseFromString(html, 'text/html')
                doc.querySelectorAll('*').forEach(cleanPastedAttrs)
                // Убираем последовательные пустые параграфы
                let prevEmpty = false
                doc.body.querySelectorAll('p').forEach(p => {
                    const isEmpty = !p.textContent.trim() && !p.querySelector('img,audio,video,iframe')
                    if (isEmpty && prevEmpty) p.remove()
                    prevEmpty = isEmpty
                })
                return doc.body.innerHTML
            },
        },
        extensions: [
            StarterKit.configure({
                blockquote: false,
                codeBlock: { HTMLAttributes: { class: 'code' } },
                // Кнопок нет, а HtmlSanitizer вырезает h1–h6 и hr вместе с текстом:
                // «## » и «---» иначе превращались бы в то, что при сохранении пропадёт
                heading: false,
                horizontalRule: false,
                link: false,
            }),
            CustomLink.configure({
                openOnClick: false,
                autolink: true,
                linkOnPaste: true,
                shouldAutoLink: url => !/[<>"'`]/.test(decodeURIComponent(url)),
                HTMLAttributes: { target: '_blank', rel: 'noopener noreferrer nofollow' },
            }),
            HardBreakScroll,
            Blockquote,
            TextStyle,
            Color,
            BackgroundColor,
            FontSize,
            TextAlign.configure({ types: ['heading', 'paragraph'] }),
            Image.configure({ inline: false, HTMLAttributes: { class: 'image' }, allowBase64: false }),
            FileHandler.configure({
                allowedMimeTypes: ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/svg+xml', 'video/mp4', 'video/webm'],
                onDrop: (editor, files, pos) => uploadImages(editor, files, pos),
                onPaste: (editor, files) => uploadImages(editor, files),
            }),
            Placeholder.configure({ placeholder }),
            VideoFile,
            VideoEmbed,
            AudioEmbed,
            Spoiler,
            Hide,
            Sticker,
            Table.configure({ resizable: false, HTMLAttributes: { class: 'table' } }),
            TableRow,
            TableHeader,
            TableCell,
            CharacterCount,
            Mention.extend({
                addAttributes() {
                    return {
                        id:    { default: null, parseHTML: el => el.getAttribute('href')?.split('/').pop() || null },
                        label: { default: null, parseHTML: el => el.textContent.replace(/^@/, '').trim() || null },
                    }
                },
                parseHTML() {
                    return [{ tag: 'a.user[href]', priority: 1100 }]
                },
            }).configure({
                HTMLAttributes: { class: 'user' },
                renderHTML({ options, node }) {
                    return ['a', mergeAttributes(options.HTMLAttributes, { href: '/users/' + node.attrs.id }), '@' + (node.attrs.label || node.attrs.id)]
                },
                suggestion,
            }),
        ],
        content: textarea.value || '',
        onUpdate({ editor }) {
            serializeToTextarea(editor, textarea)
            if (ready) {
                isChanged = true
                updateCounter()
            }
        },
        onCreate({ editor }) {
            serializeToTextarea(editor, textarea)
            // Если документ начинается или заканчивается атомарным узлом —
            // добавляем пустые параграфы, иначе некуда поставить курсор
            const { state } = editor
            const { schema } = state
            let tr = state.tr
            let modified = false
            if (tr.doc.firstChild?.isAtom) {
                tr = tr.insert(0, schema.nodes.paragraph.create())
                modified = true
            }
            if (tr.doc.lastChild?.isAtom) {
                tr = tr.insert(tr.doc.content.size, schema.nodes.paragraph.create())
                modified = true
            }
            if (modified) {
                editor.view.dispatch(tr)
                isChanged = false
            }
        },
    })

    editor.resetChanged  = () => { isChanged = false }
    editor.getIsChanged  = () => isChanged

    window.addEventListener('beforeunload', e => {
        if (isChanged && !editor.isEmpty) { e.preventDefault(); return e.returnValue = '' }
    })
    textarea.closest('form')?.addEventListener('submit', () => { isChanged = false })

    window._tiptapActiveEditor = editor
    editor.on('focus', () => { window._tiptapActiveEditor = editor })

    if (textarea.id) {
        window._tiptapEditors = window._tiptapEditors || {}
        window._tiptapEditors[textarea.id] = editor
    }

    wrapper.insertBefore(buildToolbar(editor, textarea, uploadImages), editorEl)

    function getCharCount() {
        let count = editor.storage.characterCount.characters()
        editor.state.doc.descendants(node => {
            if (node.type.name === 'spoiler') count += (node.attrs.title || '').length
        })
        return count
    }

    const counterEl = textarea.parentNode.querySelector('.js-textarea-counter')
    function updateCounter() {
        if (!counterEl) return
        const len = getCharCount()
        if (maxLength) {
            const remaining = maxLength - len
            counterEl.textContent = len === 0 ? '' : __('characters_left') + ': ' + remaining
            counterEl.classList.toggle('text-danger', remaining < 0)
        } else {
            counterEl.textContent = len || ''
        }
    }
    updateCounter()
    ready = true

    if (wasRequired) {
        const form = textarea.closest('form')
        if (form) {
            form.addEventListener('submit', e => {
                if (getCharCount() === 0) {
                    e.preventDefault()
                    wrapper.classList.add('is-invalid')
                    wrapper.scrollIntoView({ behavior: 'smooth', block: 'center' })
                    notyf.error(__('validator.empty_field'))
                } else {
                    wrapper.classList.remove('is-invalid')
                }
            }, { capture: true })
        }
    }

    return editor
}

// ─── Export ───────────────────────────────────────────────────────────────────

export function initEditors(textareas) {
    textareas.forEach(initEditor)
}
