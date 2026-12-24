<?php

namespace App\Rules;

use Closure;
use Egulias\EmailValidator\EmailValidator;
use Egulias\EmailValidator\Validation\RFCValidation;
use Illuminate\Contracts\Validation\ValidationRule;

class EmailRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_scalar($value)) {
            $fail(__('validator.email'));

            return;
        }

        $validator = new EmailValidator();
        $checkEmail = $validator->isValid((string) $value, new RFCValidation());

        $checkFilter = filter_var($value, FILTER_VALIDATE_EMAIL) !== false;

        // Кавычки и IP вместо домена стандарт допускает, но пишут их только для обхода чёрного списка
        if (! $checkEmail || ! $checkFilter || strpbrk((string) $value, '"[') !== false) {
            $fail(__('validator.email'));
        }
    }
}
