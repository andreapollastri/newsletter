<?php

namespace App\Http\Resources;

use App\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Message
 */
class MessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'campaign_id' => $this->campaign_id,
            'template_id' => $this->template_id,
            'subject' => $this->subject,
            'html_content' => $this->html_content,
            'status' => $this->status->value,
            'preheader' => $this->preheader,
            'text_content' => $this->text_content,
            'blocks' => $this->blocks,
            'segment_id' => $this->segment_id,
            'sender_identity_id' => $this->sender_identity_id,
            'ab_test' => $this->ab_test,
            'is_automated' => (bool) $this->is_automated,
            'scheduled_at' => $this->scheduled_at?->toIso8601String(),
            'sent_at' => $this->sent_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'tag_ids' => $this->whenLoaded('tags', fn () => $this->tags->pluck('id')->values()->all()),
            'excluded_tag_ids' => $this->whenLoaded('excludedTags', fn () => $this->excludedTags->pluck('id')->values()->all()),
        ];
    }
}
