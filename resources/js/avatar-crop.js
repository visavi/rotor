import Cropper from 'cropperjs'
import 'cropperjs/dist/cropper.css'

// Область аватара на выбранном фото: её координаты уходят полями crop[...].
// Если картинка не открылась, они пустые, и сервер берёт середину фото
export function initAvatarCrop(form) {
    const photo = form.elements.photo
    const block = form.querySelector('[data-avatar-crop]')
    const image = block.querySelector('img')
    const current = document.querySelector('[data-avatar-current]')
    let cropper = null

    const setArea = area => form.querySelectorAll('[data-crop]').forEach(input => {
        input.value = area[input.dataset.crop] ?? ''
    })

    const close = () => {
        cropper?.destroy()
        cropper = null
        setArea({})
        URL.revokeObjectURL(image.src)
        block.hidden = true
        current.hidden = false
    }

    // Повёрнутое фото заново вписывается в окно, рамка встаёт на его середину
    const rotate = () => {
        cropper.clear().rotate(90)

        const box = cropper.getContainerData()
        const { width, height } = cropper.getCanvasData()
        const scale = Math.min(box.width / width, box.height / height)
        const size = Math.min(width, height) * scale

        cropper.setCanvasData({ left: (box.width - width * scale) / 2, top: (box.height - height * scale) / 2, width: width * scale })
        cropper.crop().setCropBoxData({ left: (box.width - size) / 2, top: (box.height - size) / 2, width: size, height: size })
    }

    const choose = () => {
        close()
        form.querySelector('[data-photo-name]').textContent = photo.files[0]?.name ?? ''
        form.querySelector('[data-photo-save]').hidden = !photo.files[0]
        if (!photo.files[0]) return

        image.onload = () => {
            image.onload = null
            block.hidden = false
            current.hidden = true
            cropper = new Cropper(image, {
                aspectRatio: 1,
                autoCropArea: 1,
                viewMode: 1,
                // Поворот из EXIF уже учли браузер и сервер
                checkOrientation: false,
                dragMode: 'move',
                guides: false,
                center: false,
                background: false,
                minCropBoxWidth: 50,
                toggleDragModeOnDblclick: false,
                preview: block.querySelector('[data-avatar-preview]'),
                crop: ({ detail }) => setArea({
                    x: Math.max(0, Math.round(detail.x)),
                    y: Math.max(0, Math.round(detail.y)),
                    size: Math.round(detail.width),
                    rotate: detail.rotate % 360,
                }),
            })
        }
        image.src = URL.createObjectURL(photo.files[0])
    }

    photo.addEventListener('change', choose)
    // Firefox после обновления страницы помнит выбранный файл
    if (photo.files[0]) choose()

    block.addEventListener('click', e => {
        const action = e.target.closest('[data-avatar-action]')?.dataset.avatarAction

        if (action === 'rotate') rotate()
        if (action === 'zoom-in') cropper.zoom(0.1)
        if (action === 'zoom-out') cropper.zoom(-0.1)
    })
}
