<?php

namespace App\Models\Concerns;

use App\Models\ContentVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Version history for a model whose content people write: every save that changes the content
 * becomes a version, and any version can be brought back.
 *
 * @phpstan-require-extends Model
 */
trait HasContentVersions
{
    /** Minutes within which the saves of one person fold into a single version. */
    public const int VERSION_FOLD_MINUTES = 10;

    /**
     * The short name stored with the versions (`message`, `template`).
     */
    abstract public function versionType(): string;

    /**
     * What a version remembers. Keys are sorted and lists are in a stable order, so two snapshots of
     * the same content are equal.
     *
     * @return array<string, mixed>
     */
    abstract public function versionSnapshot(): array;

    /**
     * Brings the content back to a snapshot. Unknown keys are ignored: older versions stay usable when
     * the content gains new parts.
     *
     * @param  array<string, mixed>  $snapshot
     */
    abstract public function applyVersionSnapshot(array $snapshot): void;

    /**
     * @return Builder<ContentVersion>
     */
    public function versions(): Builder
    {
        return ContentVersion::query()
            ->where('subject_type', $this->versionType())
            ->where('subject_id', (string) $this->getKey())
            ->orderByDesc('number');
    }

    public function latestVersion(): ?ContentVersion
    {
        return $this->versions()->first();
    }

    public function version(int $number): ?ContentVersion
    {
        return $this->versions()->where('number', $number)->first();
    }

    /**
     * Records the current content as a version, unless nothing changed since the last one. Saves by the
     * same person within a few minutes update the last version instead of adding one — unless that
     * version was given a name, was restored from another, or is the one that was sent.
     */
    public function recordVersion(?User $author = null, ?int $restoredFrom = null, bool $fold = true): ?ContentVersion
    {
        return DB::transaction(function () use ($author, $restoredFrom, $fold): ?ContentVersion {
            $snapshot = $this->versionSnapshot();
            $latest = $this->versions()->lockForUpdate()->first();

            if ($latest !== null && $restoredFrom === null && self::sameSnapshot($latest->snapshot, $snapshot)) {
                return null;
            }

            $folds = $fold
                && $latest !== null
                && $restoredFrom === null
                && $author !== null
                && $latest->user_id === $author->getKey()
                && $latest->name === null
                && $latest->restored_from === null
                && ! $latest->is_sent
                && $latest->updated_at !== null
                && $latest->updated_at->gt(now()->subMinutes(self::VERSION_FOLD_MINUTES));

            if ($folds) {
                $latest->update(['snapshot' => $snapshot]);

                return $latest;
            }

            return ContentVersion::query()->create([
                'subject_type' => $this->versionType(),
                'subject_id' => (string) $this->getKey(),
                'number' => ($latest->number ?? 0) + 1,
                'snapshot' => $snapshot,
                'user_id' => $author?->getKey(),
                'author_label' => $author?->name,
                'restored_from' => $restoredFrom,
            ]);
        });
    }

    /**
     * Makes a version the current content again. Nothing is overwritten: the restored content becomes a
     * new version that remembers where it came from.
     */
    public function restoreVersion(ContentVersion $version, ?User $author = null): ContentVersion
    {
        return DB::transaction(function () use ($version, $author): ContentVersion {
            // Whatever is being replaced is kept first, as a version of its own: folding it into the
            // last one could overwrite the very version that is being brought back.
            $this->recordVersion($author, fold: false);

            $this->applyVersionSnapshot($version->snapshot);

            /** @var ContentVersion */
            return $this->recordVersion($author, $version->number);
        });
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    private static function sameSnapshot(array $left, array $right): bool
    {
        // A part the content did not have when an older version was saved counts as empty.
        $present = fn (mixed $value): bool => $value !== null;
        $left = array_filter($left, $present);
        $right = array_filter($right, $present);

        ksort($left);
        ksort($right);

        return $left == $right;
    }

    public static function bootHasContentVersions(): void
    {
        static::deleted(function (self $model): void {
            if (! method_exists($model, 'isForceDeleting') || $model->isForceDeleting()) {
                $model->versions()->delete();
            }
        });
    }
}
