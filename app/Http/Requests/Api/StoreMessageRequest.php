<?php

namespace App\Http\Requests\Api;

use App\Enums\MessageStatus;
use App\Models\Message;
use App\Models\Tag;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreMessageRequest extends FormRequest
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
            'template_id' => ['required', 'uuid', 'exists:templates,id'],
            'subject' => ['required', 'string', 'max:255'],
            'html_content' => ['required_without:blocks', 'nullable', 'string'],
            'status' => ['required', Rule::in([MessageStatus::Draft->value, MessageStatus::Ready->value])],
            // What version 3 added. `blocks` are drawn into `html_content` by the server.
            'blocks' => ['sometimes', 'nullable', 'array'],
            'preheader' => ['sometimes', 'nullable', 'string', 'max:255'],
            'text_content' => ['sometimes', 'nullable', 'string', 'max:200000'],
            'segment_id' => ['sometimes', 'nullable', 'integer', 'exists:segments,id'],
            'sender_identity_id' => ['sometimes', 'nullable', 'integer', Rule::exists('sender_identities', 'id')->whereNotNull('verified_at')],
            'ab_test' => ['sometimes', 'nullable', 'array'],
            'scheduled_at' => ['nullable', 'date'],
            'tag_ids' => ['sometimes', 'array'],
            'tag_ids.*' => ['uuid', 'exists:tags,id'],
            'excluded_tag_ids' => ['sometimes', 'array'],
            'excluded_tag_ids.*' => ['uuid', 'exists:tags,id'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $status = $this->input('status');
            if ($status instanceof MessageStatus) {
                $status = $status->value;
            }
            if (in_array($status, [MessageStatus::Sending->value, MessageStatus::Paused->value, MessageStatus::Sent->value], true)) {
                $validator->errors()->add('status', __('Creating messages in :status status is not allowed via API.', [
                    'status' => $status,
                ]));
            }

            $tagIds = $this->input('tag_ids', []);
            $excludedTagIds = $this->input('excluded_tag_ids', []);

            if (is_array($tagIds) && is_array($excludedTagIds) && Message::tagsOverlap($tagIds, $excludedTagIds)) {
                $validator->errors()->add('excluded_tag_ids', __('A tag cannot be both included and excluded.'));
            }

            if (! is_array($tagIds) || $tagIds === []) {
                return;
            }

            $tags = Tag::query()->whereIn('id', $tagIds)->get();
            if ($tags->isEmpty()) {
                return;
            }

            $hasTesting = $tags->contains(fn (Tag $tag): bool => $tag->is_testing);
            $hasNonTesting = $tags->contains(fn (Tag $tag): bool => ! $tag->is_testing);
            if ($hasTesting && $hasNonTesting) {
                $validator->errors()->add('tag_ids', __('You cannot mix testing tags with normal tags on the same message.'));
            }
        });
    }
}
