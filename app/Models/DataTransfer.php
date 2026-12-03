<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * An import of subscribers from a file, from the upload to the result.
 *
 * @property int $id
 * @property string $status
 * @property string $original_name
 * @property string $path
 * @property string $file_hash
 * @property int $total_rows
 * @property int $processed_rows
 * @property ?array<int, string> $columns
 * @property ?array<string, mixed> $options
 * @property ?array<string, mixed> $report
 * @property ?string $error
 */
class DataTransfer extends Model
{
    public const string UPLOADED = 'uploaded';

    public const string CHECKED = 'checked';

    public const string QUEUED = 'queued';

    public const string RUNNING = 'running';

    public const string DONE = 'done';

    public const string FAILED = 'failed';

    public const string UNDONE = 'undone';

    public const string DISK = 'local';

    protected $fillable = ['status', 'original_name', 'path', 'file_hash', 'total_rows', 'processed_rows', 'columns', 'options', 'report', 'error', 'created_by', 'started_at', 'finished_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['columns' => 'array', 'options' => 'array', 'report' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::deleting(function (DataTransfer $transfer): void {
            Storage::disk(self::DISK)->delete(array_filter([$transfer->path, $transfer->errorsPath()]));
        });
    }

    public function absolutePath(): string
    {
        return Storage::disk(self::DISK)->path($this->path);
    }

    /** Where the rows that were left out are written, with the reason for each. */
    public function errorsPath(): string
    {
        return "imports/{$this->id}-left-out.csv";
    }

    public function isBusy(): bool
    {
        return in_array($this->status, [self::QUEUED, self::RUNNING], true);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The people this import added, as long as they have not been deleted since.
     *
     * @return HasMany<Subscriber, $this>
     */
    public function subscribers(): HasMany
    {
        return $this->hasMany(Subscriber::class);
    }
}
