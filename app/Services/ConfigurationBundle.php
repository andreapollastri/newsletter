<?php

namespace App\Services;

use App\Enums\MessageStatus;
use App\Models\Campaign;
use App\Models\CustomField;
use App\Models\Message;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\Template;
use App\Models\User;
use App\Support\SegmentRules;
use App\Support\TemplateDesign;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZipArchive;

/**
 * Moves the set-up of the newsletter — tags, custom fields, segments, templates, campaigns with their
 * messages — from one installation to another, as one file.
 *
 * The file is a ZIP with a manifest that says what is inside and the SHA-256 of each part. People
 * are not in it: subscribers travel through the export and the import, where the rules about their
 * consent apply. On the way in nothing is trusted: ids are ignored (things are found by name or key),
 * hashes are checked, messages arrive as drafts, and nothing that exists is deleted.
 */
class ConfigurationBundle
{
    public const string FORMAT = 'newsletter-bundle';

    public const int SCHEMA = 1;

    public const array PARTS = ['tags', 'fields', 'segments', 'templates', 'campaigns'];

    private const int MAX_PART_BYTES = 32 * 1024 * 1024;

    /**
     * Writes the bundle to a temporary file and returns its path.
     *
     * @param  list<string>  $parts
     */
    public function export(array $parts): string
    {
        $parts = array_values(array_intersect(self::PARTS, $parts));
        $path = tempnam(sys_get_temp_dir(), 'bundle').'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $manifest = ['format' => self::FORMAT, 'schema' => self::SCHEMA, 'application' => trim((string) @file_get_contents(base_path('VERSION'))) ?: null, 'created_at' => now()->toIso8601String(), 'files' => []];

        foreach ($parts as $part) {
            $rows = $this->{'read'.ucfirst($part)}();
            $json = (string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $zip->addFromString("{$part}.json", $json);
            $manifest['files']["{$part}.json"] = ['count' => count($rows), 'sha256' => hash('sha256', $json)];
        }

        $zip->addFromString('manifest.json', (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $zip->close();

        return $path;
    }

    /**
     * Reads a bundle and says what bringing it in would do. Nothing is written.
     *
     * @return array{application: ?string, created_at: ?string, parts: array<string, array{total: int, new: int, existing: int}>}
     */
    public function inspect(string $path): array
    {
        [$manifest, $data] = $this->open($path);
        $plan = [];

        foreach ($data as $part => $rows) {
            $existing = count(array_filter($rows, fn (array $row): bool => $this->find($part, $row) !== null));
            $plan[$part] = ['total' => count($rows), 'new' => count($rows) - $existing, 'existing' => $existing];
        }

        return ['application' => $manifest['application'] ?? null, 'created_at' => $manifest['created_at'] ?? null, 'parts' => $plan];
    }

    /**
     * Brings a bundle in, all or nothing. What already exists (same name or key) is left as it is
     * unless `$update` says to overwrite it; messages are always added as new drafts.
     *
     * @return array<string, array{created: int, updated: int, skipped: int}>
     */
    public function import(string $path, bool $update, User $by): array
    {
        [, $data] = $this->open($path);

        return DB::transaction(function () use ($data, $update, $by): array {
            $result = [];

            foreach (self::PARTS as $part) {
                if (! isset($data[$part])) {
                    continue;
                }

                $result[$part] = ['created' => 0, 'updated' => 0, 'skipped' => 0];

                foreach ($data[$part] as $row) {
                    $existing = $this->find($part, $row);

                    if ($existing !== null && ! $update) {
                        $result[$part]['skipped']++;

                        continue;
                    }

                    $this->{'write'.ucfirst($part)}($row, $existing, $by) ? $result[$part][$existing === null ? 'created' : 'updated']++ : $result[$part]['skipped']++;
                }
            }

            return $result;
        });
    }

    /**
     * @return array{array<string, mixed>, array<string, list<array<string, mixed>>>}
     */
    private function open(string $path): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException(__('This is not a bundle made by this application.'));
        }

        try {
            $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);

            if (! is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT || ! is_array($manifest['files'] ?? null)) {
                throw new RuntimeException(__('This is not a bundle made by this application.'));
            }

            if ((int) ($manifest['schema'] ?? 0) > self::SCHEMA) {
                throw new RuntimeException(__('This bundle was made by a newer version: update this installation first.'));
            }

            $data = [];

            // Only the parts this application knows are read, by name: nothing is unpacked to disk.
            foreach (self::PARTS as $part) {
                $file = "{$part}.json";

                if (! isset($manifest['files'][$file])) {
                    continue;
                }

                $stat = $zip->statName($file);

                if ($stat === false || $stat['size'] > self::MAX_PART_BYTES) {
                    throw new RuntimeException(__('The bundle is damaged: ":file" is missing or too large.', ['file' => $file]));
                }

                $json = (string) $zip->getFromName($file);

                if (! hash_equals((string) ($manifest['files'][$file]['sha256'] ?? ''), hash('sha256', $json))) {
                    throw new RuntimeException(__('The bundle is damaged: ":file" is not what its manifest says.', ['file' => $file]));
                }

                $rows = json_decode($json, true);
                $data[$part] = array_values(array_filter(is_array($rows) ? $rows : [], is_array(...)));
            }

            return [$manifest, $data];
        } finally {
            $zip->close();
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function find(string $part, array $row): Tag|CustomField|Segment|Template|Campaign|null
    {
        $text = fn (string $key): string => is_string($row[$key] ?? null) ? $row[$key] : '';

        return match ($part) {
            'tags' => Tag::query()->where('name', $text('name'))->first(),
            'fields' => CustomField::query()->where('key', $text('key'))->first(),
            'segments' => Segment::query()->where('name', $text('name'))->first(),
            'templates' => Template::query()->where('name', $text('name'))->first(),
            'campaigns' => Campaign::query()->where('name', $text('name'))->first(),
            default => null,
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readTags(): array
    {
        return Tag::query()->orderBy('name')->get()->map(fn (Tag $tag): array => ['name' => $tag->name, 'is_testing' => $tag->is_testing, 'is_public' => $tag->is_public, 'public_names' => $tag->public_names])->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readFields(): array
    {
        return CustomField::query()->orderBy('position')->orderBy('id')->get()->map(fn (CustomField $field): array => ['key' => $field->key, 'label' => $field->label, 'type' => $field->type, 'options' => $field->options, 'position' => $field->position])->all();
    }

    /**
     * Rules name tags by id: in the bundle they are written by name, the only thing two
     * installations share.
     *
     * @return list<array<string, mixed>>
     */
    private function readSegments(): array
    {
        $names = Tag::query()->pluck('name', 'id')->all();

        $portable = function (array $node) use (&$portable, $names): array {
            if (isset($node['rules'])) {
                return ['match' => $node['match'] ?? 'all', 'rules' => array_map($portable, $node['rules'])];
            }

            return ($node['field'] ?? null) === 'tag' ? ['field' => 'tag', 'operator' => $node['operator'], 'value' => $names[$node['value']] ?? ''] : $node;
        };

        return Segment::query()->orderBy('name')->get()->map(fn (Segment $segment): array => ['name' => $segment->name, 'description' => $segment->description, 'rules' => $portable($segment->rules ?? [])])->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readTemplates(): array
    {
        return Template::query()->orderBy('name')->get()->map(fn (Template $template): array => ['name' => $template->name, 'html_content' => $template->html_content, 'design' => $template->design])->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readCampaigns(): array
    {
        return Campaign::query()->orderBy('name')->with(['messages' => fn ($messages) => $messages->with(['template:id,name', 'tags:id,name', 'excludedTags:id,name', 'segment:id,name'])->oldest()])->get()
            ->map(fn (Campaign $campaign): array => [
                'name' => $campaign->name,
                'description' => $campaign->description,
                'messages' => $campaign->messages->map(fn (Message $message): array => [
                    'subject' => $message->subject,
                    'preheader' => $message->preheader,
                    'html_content' => $message->html_content,
                    'text_content' => $message->text_content,
                    'template' => $message->template?->name,
                    'tags' => $message->tags->pluck('name')->all(),
                    'excluded_tags' => $message->excludedTags->pluck('name')->all(),
                    'segment' => $message->segment?->name,
                ])->all(),
            ])->all();
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function writeTags(array $row, ?Tag $existing): bool
    {
        if (! is_string($row['name'] ?? null) || trim($row['name']) === '') {
            return false;
        }

        $testing = (bool) ($row['is_testing'] ?? false);
        ($existing ?? new Tag(['name' => mb_substr(trim($row['name']), 0, 255)]))->fill(['is_testing' => $testing, 'is_public' => ! $testing && (bool) ($row['is_public'] ?? false), 'public_names' => is_array($row['public_names'] ?? null) ? $row['public_names'] : null])->save();

        return true;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function writeFields(array $row, ?CustomField $existing): bool
    {
        $valid = is_string($row['key'] ?? null) && preg_match('/^[a-z][a-z0-9_]{0,59}$/', $row['key']) === 1
            && is_string($row['label'] ?? null) && in_array($row['type'] ?? null, CustomField::TYPES, true);

        // The type of a field that exists decides how its values are stored: it is never changed.
        if (! $valid || ($existing !== null && $existing->type !== $row['type'])) {
            return false;
        }

        $options = array_values(array_filter((array) ($row['options'] ?? []), is_string(...)));

        ($existing ?? new CustomField(['key' => $row['key'], 'type' => $row['type'], 'position' => (int) CustomField::query()->max('position') + 1]))
            ->fill(['label' => mb_substr($row['label'], 0, 255), 'options' => array_values(array_unique([...($existing?->options ?? []), ...$options])) ?: null])
            ->save();

        return true;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function writeSegments(array $row, ?Segment $existing): bool
    {
        if (! is_string($row['name'] ?? null) || trim($row['name']) === '') {
            return false;
        }

        $ids = Tag::query()->pluck('id', 'name')->all();

        $local = function (array $node) use (&$local, $ids): array {
            if (isset($node['rules']) && is_array($node['rules'])) {
                return ['match' => $node['match'] ?? 'all', 'rules' => array_map($local, array_filter($node['rules'], is_array(...)))];
            }

            return ($node['field'] ?? null) === 'tag' ? ['field' => 'tag', 'operator' => $node['operator'] ?? null, 'value' => $ids[$node['value'] ?? ''] ?? ''] : $node;
        };

        try {
            // The rules go through the same check as rules written by hand: what this installation
            // cannot resolve (a tag, a field, a message it does not have) refuses the segment.
            $rules = SegmentRules::normalise($local(is_array($row['rules'] ?? null) ? $row['rules'] : []));
        } catch (ValidationException) {
            return false;
        }

        ($existing ?? new Segment(['name' => mb_substr(trim($row['name']), 0, 255)]))->fill(['description' => is_string($row['description'] ?? null) ? mb_substr($row['description'], 0, 255) : null, 'rules' => $rules])->save();

        return true;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function writeTemplates(array $row, ?Template $existing): bool
    {
        if (! is_string($row['name'] ?? null) || trim($row['name']) === '' || ! is_string($row['html_content'] ?? null)) {
            return false;
        }

        $attributes = ['html_content' => $row['html_content']];

        // A design is checked as one stored by hand would be: what is wrong in it falls back to the
        // defaults. A bundle made before templates had a design leaves the design as it is.
        if (array_key_exists('design', $row)) {
            $attributes['design'] = is_array($row['design']) ? TemplateDesign::normalise($row['design']) : null;
        }

        ($existing ?? new Template(['name' => mb_substr(trim($row['name']), 0, 255)]))->fill($attributes)->save();

        return true;
    }

    /**
     * A campaign is found by name; its messages are always added as new drafts, never scheduled, so
     * importing a bundle cannot send anything.
     *
     * @param  array<string, mixed>  $row
     */
    private function writeCampaigns(array $row, ?Campaign $existing, User $by): bool
    {
        if (! is_string($row['name'] ?? null) || trim($row['name']) === '') {
            return false;
        }

        $campaign = $existing ?? Campaign::create(['name' => mb_substr(trim($row['name']), 0, 255), 'user_id' => $by->id, 'description' => is_string($row['description'] ?? null) ? $row['description'] : null]);
        $tagIds = fn (mixed $names): array => Tag::query()->whereIn('name', array_filter((array) $names, is_string(...)))->pluck('id')->all();

        foreach (array_filter((array) ($row['messages'] ?? []), is_array(...)) as $draft) {
            $template = is_string($draft['template'] ?? null) ? Template::query()->where('name', $draft['template'])->first() : null;

            if (! is_string($draft['subject'] ?? null) || ! is_string($draft['html_content'] ?? null) || $template === null
                || $campaign->messages()->where('subject', $draft['subject'])->where('html_content', $draft['html_content'])->exists()) {
                continue;
            }

            $message = Message::create([
                'campaign_id' => $campaign->id,
                'template_id' => $template->id,
                'subject' => mb_substr($draft['subject'], 0, 255),
                'preheader' => is_string($draft['preheader'] ?? null) ? mb_substr($draft['preheader'], 0, 255) : null,
                'html_content' => $draft['html_content'],
                'text_content' => is_string($draft['text_content'] ?? null) ? $draft['text_content'] : null,
                'segment_id' => is_string($draft['segment'] ?? null) ? Segment::query()->where('name', $draft['segment'])->value('id') : null,
                'status' => MessageStatus::Draft,
            ]);

            $message->tags()->sync($tagIds($draft['tags'] ?? []));
            $message->excludedTags()->sync(array_diff($tagIds($draft['excluded_tags'] ?? []), $message->tags()->pluck('tags.id')->all()));
            $message->recordDraftVersion($by, leavingDraft: true);
        }

        return true;
    }
}
