<?php

namespace App\Http\Requests\Api;

use App\Enums\MessageStatus;
use App\Models\Message;
use App\Models\Tag;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateMessageRequest extends FormRequest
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
            'template_id' => ['sometimes', 'uuid', 'exists:templates,id'],
            'subject' => ['sometimes', 'string', 'max:255'],
            'html_content' => ['sometimes', 'nullable', 'string'],
            'status' => ['sometimes', Rule::in([MessageStatus::Draft->value, MessageStatus::Ready->value])],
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
            /** @var Message|null $message */
            $message = $this->route('message');
            if (! $message instanceof Message) {
                return;
            }

            if ($message->status->isOut()) {
                if ($this->hasAny(['template_id', 'subject', 'html_content', 'status', 'scheduled_at', 'tag_ids', 'excluded_tag_ids'])) {
                    $validator->errors()->add('status', __('Sent or sending messages cannot be modified via API.'));
                }
            }

            if (in_array($message->status, [MessageStatus::Sending, MessageStatus::Paused], true) && $this->has('status')) {
                $validator->errors()->add('status', __('Cannot change status while the message is sending.'));
            }

            $tagIds = $this->has('tag_ids') ? $this->input('tag_ids', []) : $message->tags()->pluck('tags.id')->all();
            $excludedTagIds = $this->has('excluded_tag_ids')
                ? $this->input('excluded_tag_ids', [])
                : $message->excludedTags()->pluck('tags.id')->all();

            if (
                ($this->has('tag_ids') || $this->has('excluded_tag_ids'))
                && is_array($tagIds)
                && is_array($excludedTagIds)
                && Message::tagsOverlap($tagIds, $excludedTagIds)
            ) {
                $validator->errors()->add('excluded_tag_ids', __('A tag cannot be both included and excluded.'));
            }

            if (! $this->has('tag_ids') || ! is_array($tagIds) || $tagIds === []) {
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
