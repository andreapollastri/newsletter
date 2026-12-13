<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\Tag;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * What the tools share: how they answer, and the rules a message's audience follows everywhere.
 */
trait AnswersForTheTokenOwner
{
    /**
     * @param  array<string, mixed>  $data
     */
    protected function answer(array $data): ResponseFactory
    {
        return Response::structured($data);
    }

    protected function refuse(string $why): Response
    {
        return Response::error($why);
    }

    /**
     * The rules of the interface for who receives a message: a tag is not both included and
     * excluded, and testing tags do not mix with the others.
     *
     * @param  list<string>  $included
     * @param  list<string>  $excluded
     */
    protected function checkAudience(array $included, array $excluded): void
    {
        if (array_intersect($included, $excluded) !== []) {
            throw ValidationException::withMessages(['excluded_tag_ids' => 'A tag cannot be both included and excluded.']);
        }

        $tags = Tag::query()->whereIn('id', $included)->get(['id', 'is_testing']);

        if ($tags->contains(fn (Tag $tag): bool => $tag->is_testing) && $tags->contains(fn (Tag $tag): bool => ! $tag->is_testing)) {
            throw ValidationException::withMessages(['tag_ids' => 'Testing tags cannot be mixed with normal tags on the same message.']);
        }
    }
}
