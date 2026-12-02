<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class UpdateStockAdditionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'owner';
    }

    public function rules(): array
    {
        return [
            'batch_id' => ['sometimes', 'required', 'integer', 'exists:purchases,id'],
            'product_id' => ['sometimes', 'required', 'integer', 'exists:products,id'],
            'weight_kg' => ['sometimes', 'required', 'string', 'regex:/^(?:0|[1-9]\d{0,3})\.\d{3}$/', 'not_in:0.000'],
            'added_at' => ['sometimes', 'required', 'date_format:Y-m-d'],
        ];
    }

    public function messages(): array
    {
        return [
            'weight_kg.regex' => 'Berat harus berupa kilogram dengan tiga angka desimal.',
            'weight_kg.not_in' => 'Berat Tambah harus lebih besar dari 0 kg.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->all() === []) {
                $validator->errors()->add('stock_addition', 'Minimal satu data riwayat harus diperbarui.');
            }
        });
    }
}
