<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveProjectTagRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('title'))) {
            $this->merge(['title' => trim($this->input('title'))]);
        }
    }

    public function rules(): array
    {
        if ($this->isMethod('PATCH')) {
            return [
                'title' => ['required_without:is_active', 'string', 'max:100'],
                'is_active' => ['sometimes', 'required', 'boolean'],
            ];
        }

        return ['title' => ['required', 'string', 'max:100']];
    }

    public function attributes(): array
    {
        return ['title' => 'عنوان پروژه'];
    }
}
