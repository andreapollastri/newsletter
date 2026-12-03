<?php

namespace App\Support;

use App\Enums\MessageStatus;
use App\Models\Automation;
use App\Models\Campaign;
use App\Models\Message;
use App\Models\Segment;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\Template;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the search field (⌘K) finds among the records, next to the pages.
 *
 * Every kind of record is looked into only for who may see its list, with the same rule that list
 * uses — so the search can never show what the pages would not — and each result leads to a page
 * that person can open. A few results per kind: the field is for getting somewhere, not for listing.
 */
final class GlobalSearch
{
    public const int MIN_LENGTH = 2;

    public const int PER_KIND = 5;

    /**
     * @return list<array{type: string, items: list<array{id: string, title: string, subtitle: ?string, status: ?string, href: string}>}>
     */
    public static function for(User $user, string $query): array
    {
        $query = trim($query);

        if (mb_strlen($query) < self::MIN_LENGTH) {
            return [];
        }

        $like = "%{$query}%";
        $item = fn (string|int $id, string $title, ?string $subtitle, string $href, ?string $status = null): array => ['id' => (string) $id, 'title' => $title, 'subtitle' => $subtitle, 'status' => $status, 'href' => $href];
        $groups = [];

        if ($user->can('viewAny', Subscriber::class)) {
            $groups['subscribers'] = Subscriber::query()
                ->where(fn (Builder $inner) => $inner->whereLike('email', $like)->orWhereLike('name', $like))
                ->orderBy('email')->limit(self::PER_KIND)->get(['id', 'email', 'name', 'status'])
                ->map(fn (Subscriber $subscriber): array => $item($subscriber->id, $subscriber->email, $subscriber->name, "/subscribers/{$subscriber->id}", $subscriber->status->value));
        }

        if ($user->can('viewAny', Message::class)) {
            $groups['messages'] = Message::query()
                ->with('campaign:id,name')
                ->excludeSentTestingOnly()
                // As in the list of messages: without `messages.view-sent`, what is going out or went out is not shown.
                ->unless($user->can('messages.view-sent'), fn (Builder $inner) => $inner->whereNotIn('status', [MessageStatus::Sent, MessageStatus::Sending, MessageStatus::Paused]))
                ->whereLike('subject', $like)
                ->latest()->limit(self::PER_KIND)->get(['id', 'subject', 'status', 'campaign_id'])
                ->map(fn (Message $message): array => $item($message->id, $message->subject, $message->campaign?->name, "/messages/{$message->id}", $message->status->value));
        }

        if ($user->can('viewAny', Campaign::class)) {
            $groups['campaigns'] = Campaign::query()
                ->where(fn (Builder $inner) => $inner->whereLike('name', $like)->orWhereLike('description', $like))
                ->latest()->limit(self::PER_KIND)->get(['id', 'name', 'description'])
                ->map(fn (Campaign $campaign): array => $item($campaign->id, $campaign->name, $campaign->description, "/campaigns/{$campaign->id}"));
        }

        if ($user->can('automations.view')) {
            $groups['automations'] = Automation::query()->whereLike('name', $like)->orderBy('name')->limit(self::PER_KIND)->get(['id', 'name', 'status'])
                ->map(fn (Automation $automation): array => $item($automation->id, $automation->name, null, "/automations/{$automation->id}/edit", $automation->status));
        }

        if ($user->can('viewAny', Template::class)) {
            // The editor is for who can change templates; the others get the list, narrowed to the name.
            $editable = $user->can('templates.manage');
            $groups['templates'] = Template::query()->whereLike('name', $like)->orderBy('name')->limit(self::PER_KIND)->get(['id', 'name'])
                ->map(fn (Template $template): array => $item($template->id, $template->name, null, $editable ? "/templates/{$template->id}/edit" : '/templates?search='.rawurlencode($template->name)));
        }

        if ($user->can('segments.view')) {
            $href = match (true) {
                $user->can('segments.manage') => fn (Segment $segment): string => "/segments/{$segment->id}/edit",
                $user->can('viewAny', Subscriber::class) => fn (Segment $segment): string => "/subscribers?segment={$segment->id}",
                default => fn (Segment $segment): string => '/segments',
            };
            $groups['segments'] = Segment::query()->whereLike('name', $like)->orderBy('name')->limit(self::PER_KIND)->get(['id', 'name', 'description'])
                ->map(fn (Segment $segment): array => $item($segment->id, $segment->name, $segment->description, $href($segment)));
        }

        if ($user->can('viewAny', Tag::class)) {
            $subscribers = $user->can('viewAny', Subscriber::class);
            $groups['tags'] = Tag::query()->whereLike('name', $like)->orderBy('name')->limit(self::PER_KIND)->get(['id', 'name'])
                ->map(fn (Tag $tag): array => $item($tag->id, $tag->name, null, $subscribers ? "/subscribers?tag={$tag->id}" : '/tags?search='.rawurlencode($tag->name)));
        }

        if ($user->can('viewAny', User::class)) {
            $groups['users'] = User::query()
                ->where(fn (Builder $inner) => $inner->whereLike('name', $like)->orWhereLike('email', $like))
                ->orderBy('name')->limit(self::PER_KIND)->get(['id', 'name', 'email'])
                ->map(fn (User $person): array => $item($person->id, $person->name, $person->email, '/users?search='.rawurlencode($person->email)));
        }

        return collect($groups)
            ->filter(fn ($items): bool => $items->isNotEmpty())
            ->map(fn ($items, string $type): array => ['type' => $type, 'items' => $items->values()->all()])
            ->values()
            ->all();
    }
}
