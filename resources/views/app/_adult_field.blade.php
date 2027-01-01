{{-- Отметка 18+ в форме записи, $model — запись или null у новой --}}
@if (\App\Services\AdultService::enabled())
    <div class="form-check">
        <input type="hidden" value="0" name="adult">
        <input type="checkbox" class="form-check-input" value="1" name="adult" id="adult"{{ old('adult', $model->adult ?? false) ? ' checked' : '' }}>
        <label class="form-check-label" for="adult">{{ __('main.adult_content') }}</label>
        <div class="form-text">{{ __('main.adult_field_hint') }}</div>
    </div>
@endif
