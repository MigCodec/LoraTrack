<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

class ExportPositionsRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $today = Carbon::today('UTC');
        $this->mergeIfMissing([
            'from' => $today->copy()->subDays(6)->toDateString(),
            'to' => $today->toDateString(),
            'format' => 'json',
            'scope' => 'asset',
        ]);
    }

    public function rules(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'scope' => ['required', 'in:asset,static_unit'],
            'format' => ['required', 'in:json,csv'],
            'asset_id' => ['sometimes', 'required', 'ulid'],
            'floor_plan_id' => ['sometimes', 'required', 'ulid'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:500', 'prohibited_if:format,csv'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000', 'prohibited_if:format,csv'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['from', 'to'])) {
                return;
            }

            if (Carbon::parse($this->input('from'), 'UTC')->diffInDays(Carbon::parse($this->input('to'), 'UTC')) >= 31) {
                $validator->errors()->add('to', 'El rango incluye como máximo 31 días UTC.');
            }
        }];
    }
}
