<?php

namespace App\Mcp;

use App\Models\Campaign;
use App\Models\Message;
use App\Models\User;
use App\Sanctum\TokenAbility;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Who is calling the MCP server and what they reach. Every tool goes through here, so that the
 * rules of the interface hold for an AI client too: the permissions of the person the token
 * belongs to, the campaigns they work on, and a token that may only read.
 */
final class McpScope
{
    /** Longer texts are cut: an email body can weigh more than a model should read at once. */
    public const int TEXT_LIMIT = 20000;

    public function user(): User
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            throw new AuthenticationException('Authentication required: send a personal access token with the MCP permission as a Bearer token.');
        }

        return $user;
    }

    public function can(string $permission): bool
    {
        return $this->user()->can($permission);
    }

    /**
     * A token made to read (`mcp:read`) changes nothing, whatever its owner may do.
     */
    public function readOnly(): bool
    {
        $token = auth()->user()?->currentAccessToken();

        return $token !== null && ! $token->can(TokenAbility::Mcp);
    }

    /**
     * Changing things takes a token that may write and a person who has the permission.
     */
    public function canWrite(string $permission): bool
    {
        return ! $this->readOnly() && $this->can($permission);
    }

    /**
     * The campaigns the person works on: all of them for who reads reports, their own otherwise.
     *
     * @return Builder<Campaign>
     */
    public function campaigns(): Builder
    {
        $user = $this->user();

        return Campaign::query()->when(! $user->canAccessManagementFeatures(), fn (Builder $query) => $query->where('user_id', $user->id));
    }

    /**
     * A campaign out of reach answers like one that does not exist.
     */
    public function campaign(mixed $id): Campaign
    {
        $campaign = is_string($id) && Str::isUuid($id) && $this->can('campaigns.view') ? $this->campaigns()->find($id) : null;

        if (! $campaign instanceof Campaign) {
            throw ValidationException::withMessages(['campaign_id' => 'There is no campaign with this id that this token may read. Take the id from list-campaigns.']);
        }

        return $campaign;
    }

    /**
     * The messages the person may see: in their campaigns, and what is going out or went out only
     * with the permission to see it.
     *
     * @return Builder<Message>
     */
    public function messages(): Builder
    {
        return Message::query()
            ->whereIn('campaign_id', $this->campaigns()->select('id'))
            ->unless($this->can('messages.view-sent'), fn (Builder $query) => $query->whereNotIn('status', ['sent', 'sending', 'paused']));
    }

    public function message(mixed $id): Message
    {
        $message = is_string($id) && Str::isUuid($id) ? $this->messages()->find($id) : null;

        if (! $message instanceof Message || ! $this->user()->can('view', $message)) {
            throw ValidationException::withMessages(['message_id' => 'There is no message with this id that this token may read. Take the id from list-messages.']);
        }

        return $message;
    }

    /**
     * @return array{text: string, truncated: bool, length: int}
     */
    public static function cut(?string $text, int $limit = self::TEXT_LIMIT): array
    {
        $text = (string) $text;
        $length = mb_strlen($text);

        return ['text' => $length > $limit ? mb_substr($text, 0, $limit) : $text, 'truncated' => $length > $limit, 'length' => $length];
    }
}
