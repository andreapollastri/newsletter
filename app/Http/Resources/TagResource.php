<?php

namespace App\Http\Resources;

use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Tag
 */
class TagResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'is_testing' => $this->is_testing,
            // A public tag is a category people choose at sign-up and can leave on its own; its names for the public, by language.
            'is_public' => $this->is_public,
            'public_names' => (object) ($this->public_names ?? []),
            'subscribers_count' => $this->whenCounted('subscribers'),
            'messages_count' => $this->whenCounted('messages'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
