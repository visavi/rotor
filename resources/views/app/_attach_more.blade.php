{{-- Квадратик «+» после миниатюр: то же поле файлов, что у скрепки.
     Виден, пока файлы есть и лимит не набран (CSS) --}}
<label for="{{ $inputId }}" class="attach-more thumbnail text-muted cursor-pointer" title="{{ __('main.attach_hint') }}" data-paste-files><i class="fas fa-plus"></i></label>

@once
    @push('styles')
        <style>.attach-list .js-files:has(> :nth-child({{ (int) setting('maxfiles') }})) + .attach-more { display: none; }</style>
    @endpush
@endonce
