<?php

namespace App\Http\Requests\Api;

use App\Enums\SubscriberStatus;
use App\Support\UserLocale;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSubscriberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255', 'unique:subscribers,email'],
            'name' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::enum(SubscriberStatus::class)],
            'tag_ids' => ['sometimes', 'array'],
            'tag_ids.*' => ['uuid', 'exists:tags,id'],
            'locale' => ['sometimes', 'nullable', Rule::in(UserLocale::ALLOWED)],
            'do_not_track' => ['sometimes', 'boolean'],
            'fields' => ['sometimes', 'array'],
        ];
    }
}
