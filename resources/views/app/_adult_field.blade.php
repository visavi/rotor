{{-- Отметка 18+ в форме записи, $model — запись или null у новой --}}
@php
    $marked = (bool) ($model->adult ?? false);
    // Снимает отметку только администрация
    $locked = $marked && ! isAdmin();
@endphp

@if (\App\Services\AdultService::enabled())
    <div class="form-check">
        @unless ($locked)
            <input type="hidden" value="0" name="adult">
        @endunless
        <input type="checkbox" class="form-check-input" value="1" name="adult" id="adult"{{ old('adult', $marked) ? ' checked' : '' }}{{ $locked ? ' disabled' : '' }}>
        <label class="form-check-label" for="adult">{{ __('main.adult_content') }}</label>
        <div class="form-text">{{ $locked ? __('main.adult_locked') : __('main.adult_field_hint') }}</div>
    </div>
@endif
