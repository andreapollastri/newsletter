<?php

namespace App\Services;

use App\Enums\SubscriberStatus;
use App\Mail\SubscriptionConfirmation;
use App\Models\CustomField;
use App\Models\DataTransfer;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Support\UserLocale;
use Generator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use RuntimeException;

/**
 * Reads a file of subscribers (CSV or XLSX), row by row, and adds them to the list.
 *
 * The rules it never bends, whatever the file says:
 * - nobody who unsubscribed, bounced, was deleted or is on the suppression list is brought back;
 * - people are added as *pending* and asked to confirm by email, unless whoever imports states how
 *   they agreed — that statement becomes their consent record;
 * - ids in the file mean nothing: tags are found by name, custom fields by key;
 * - the same address twice in a file counts once.
 *
 * A trial run goes through the same code without writing anything.
 */
class SubscriberImporter
{
    public const int MAX_ROWS = 200_000;

    public const int CHUNK = 500;

    /** Targets a column can be read as, besides `field:{key}` for a custom field. */
    public const array TARGETS = ['email', 'name', 'tags', 'locale'];

    private const array GUESSES = [
        'email' => ['email', 'e-mail', 'mail', 'email address', 'indirizzo email', 'courriel', 'correo'],
        'name' => ['name', 'nome', 'full name', 'full_name', 'fullname', 'nom', 'nombre'],
        'tags' => ['tags', 'tag', 'etichette', 'étiquettes', 'etiquetas'],
        'locale' => ['locale', 'language', 'lingua', 'langue', 'sprache', 'idioma'],
    ];

    public function __construct(private readonly SubscriberPrivacy $privacy) {}

    /**
     * The header of a file, a few rows to look at, and a first guess at what each column is.
     *
     * @return array{columns: list<string>, sample: list<list<string>>, rows: int, mapping: array<int, string>}
     */
    public function inspect(string $path, string $name): array
    {
        $columns = [];
        $sample = [];
        $rows = 0;

        foreach ($this->rows($path, $name) as $index => $row) {
            if ($index === 0) {
                $columns = array_map(fn (string $cell): string => trim(str_replace("\xEF\xBB\xBF", '', $cell)), $row);

                continue;
            }

            if (++$rows <= 5) {
                $sample[] = array_slice(array_pad($row, count($columns), ''), 0, count($columns));
            }

            if ($rows > self::MAX_ROWS) {
                throw new RuntimeException(__('The file has more than :count rows: split it.', ['count' => number_format(self::MAX_ROWS)]));
            }
        }

        if ($columns === [] || array_filter($columns) === []) {
            throw new RuntimeException(__('The file is empty, or its first row has no column names.'));
        }

        return ['columns' => $columns, 'sample' => $sample, 'rows' => $rows, 'mapping' => $this->guess($columns)];
    }

    /**
     * @param  list<string>  $columns
     * @return array<int, string>
     */
    public function guess(array $columns): array
    {
        $fields = CustomField::query()->pluck('key')->all();
        $mapping = [];

        foreach ($columns as $index => $column) {
            $key = Str::of($column)->lower()->trim()->value();
            $target = collect(self::GUESSES)->search(fn (array $names): bool => in_array($key, $names, true));
            $field = in_array(Str::of($key)->replace([' ', '-'], '_')->value(), $fields, true) ? 'field:'.Str::of($key)->replace([' ', '-'], '_')->value() : null;

            if (($target ?: $field) && ! in_array($target ?: $field, $mapping, true)) {
                $mapping[$index] = $target ?: $field;
            }
        }

        return $mapping;
    }

    /**
     * Goes through the file. A trial run writes nothing and sends nothing; a real one works in
     * chunks, each in its own transaction, and keeps the import's progress up to date.
     *
     * @return array<string, mixed> the report
     */
    public function run(DataTransfer $transfer, bool $trial): array
    {
        $options = $transfer->options ?? [];
        $mapping = array_map(strval(...), $options['mapping'] ?? []);
        $emailColumn = array_search('email', $mapping, true);

        if ($emailColumn === false) {
            throw new RuntimeException(__('Choose the column that holds the email address.'));
        }

        $report = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'invalid' => 0, 'duplicates' => 0, 'suppressed' => 0, 'not_resubscribed' => 0, 'deleted' => 0, 'invalid_values' => 0, 'new_tags' => [], 'left_out' => []];
        $fields = CustomField::query()->get()->keyBy('key');
        $seen = [];
        $leftOut = $trial ? null : $this->openLeftOut($transfer);
        $chunk = [];
        $line = 1;

        $flush = function () use (&$chunk, &$report, $transfer, $options, $mapping, $fields, $trial, &$leftOut): void {
            if ($chunk === []) {
                return;
            }

            // A trial run does everything a real one does, then takes it all back.
            DB::transaction(function () use (&$chunk, &$report, $transfer, $options, $mapping, $fields, $trial, &$leftOut): void {
                foreach ($chunk as $entry) {
                    $this->row($entry['line'], $entry['row'], $transfer, $options, $mapping, $fields, $trial, $report, $leftOut);
                }

                if ($trial) {
                    DB::rollBack();
                }
            });

            if (! $trial) {
                $transfer->increment('processed_rows', count($chunk));
            }

            $chunk = [];
        };

        foreach ($this->rows($transfer->absolutePath(), $transfer->original_name) as $index => $row) {
            if ($index === 0) {
                continue;
            }

            $line++;
            $email = Str::lower(trim((string) ($row[$emailColumn] ?? '')));

            if ($email !== '' && isset($seen[$email])) {
                $report['duplicates']++;
                $this->leaveOut($report, $leftOut, $line, $email, 'duplicate');

                if (! $trial) {
                    $transfer->increment('processed_rows');
                }

                continue;
            }

            $seen[$email] = true;
            $chunk[] = ['line' => $line, 'row' => $row];

            if (count($chunk) >= self::CHUNK) {
                $flush();
            }
        }

        $flush();

        if (is_resource($leftOut)) {
            fclose($leftOut);
        }

        usort($report['left_out'], fn (array $a, array $b): int => $a['line'] <=> $b['line']);
        $report['new_tags'] = array_values(array_unique($report['new_tags']));
        $report['left_out_total'] = $report['invalid'] + $report['duplicates'] + $report['suppressed'] + $report['deleted'];

        return $report;
    }

    /**
     * Removes the people an import added, when nothing has been sent to them since. People the import
     * only updated are left as they are: what they were before is not known.
     *
     * @return array{removed: int, kept: int}
     */
    public function undo(DataTransfer $transfer): array
    {
        $removed = 0;
        $kept = 0;

        $transfer->subscribers()->withTrashed()->chunkById(200, function ($subscribers) use (&$removed, &$kept): void {
            foreach ($subscribers as $subscriber) {
                if ($subscriber->messageSends()->exists()) {
                    $kept++;

                    continue;
                }

                $subscriber->consents()->delete();
                $subscriber->forceDelete();
                $removed++;
            }
        });

        return ['removed' => $removed, 'kept' => $kept];
    }

    /**
     * @param  list<string>  $row
     * @param  array<string, mixed>  $options
     * @param  array<int, string>  $mapping
     * @param  Collection<string, CustomField>  $fields
     * @param  array<string, mixed>  $report
     * @param  resource|null  $leftOut
     */
    private function row(int $line, array $row, DataTransfer $transfer, array $options, array $mapping, $fields, bool $trial, array &$report, &$leftOut): void
    {
        $values = [];

        foreach ($mapping as $index => $target) {
            $values[$target] = trim((string) ($row[$index] ?? ''));
        }

        $email = Str::lower($values['email'] ?? '');

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 255) {
            $report['invalid']++;
            $this->leaveOut($report, $leftOut, $line, $email, 'invalid');

            return;
        }

        if ($this->privacy->isSuppressed($email)) {
            $report['suppressed']++;
            $this->leaveOut($report, $leftOut, $line, $email, 'suppressed');

            return;
        }

        $subscriber = Subscriber::withTrashed()->where('email', $email)->first();

        if ($subscriber?->trashed()) {
            $report['deleted']++;
            $this->leaveOut($report, $leftOut, $line, $email, 'deleted');

            return;
        }

        $name = ($values['name'] ?? '') !== '' ? Str::limit($values['name'], 255, '') : null;
        $locale = UserLocale::isAllowed(Str::lower(substr($values['locale'] ?? '', 0, 2))) ? Str::lower(substr($values['locale'], 0, 2)) : null;
        $confirmed = ($options['status'] ?? 'pending') === 'confirmed';

        if ($subscriber === null) {
            $subscriber = SubscriberPrivacy::from('import', fn (): Subscriber => Subscriber::create([
                'email' => $email,
                'name' => $name,
                'locale' => $locale,
                'status' => $confirmed ? SubscriberStatus::Confirmed : SubscriberStatus::Pending,
                'confirmed_at' => $confirmed ? now() : null,
                'confirmation_token' => $confirmed ? null : Str::random(64),
                'data_transfer_id' => $transfer->id,
            ]));

            if ($confirmed) {
                // Whoever imports answers for the consent: what they stated is kept as its record.
                $subscriber->consents()->latest('id')->first()?->update(['wording' => $options['basis'] ?? null, 'recorded_by' => $transfer->created_by]);
            } elseif (! $trial) {
                Mail::to($email)->locale($locale ?? app()->getLocale())->queue(new SubscriptionConfirmation($subscriber));
            }

            $report['created']++;
        } elseif (($options['existing'] ?? 'update') === 'skip') {
            $report['unchanged']++;

            return;
        } else {
            // The status of someone already on the list is theirs: an import never changes it.
            if (in_array($subscriber->status, [SubscriberStatus::Unsubscribed, SubscriberStatus::Bounced], true)) {
                $report['not_resubscribed']++;
            }

            $subscriber->fill(array_filter(['name' => $name, 'locale' => $locale]))->save();
            $report['updated']++;
        }

        $tagIds = array_values(array_filter((array) ($options['tag_ids'] ?? []), is_string(...)));

        foreach (array_filter(array_map(trim(...), preg_split('/[,|;]/', $values['tags'] ?? '') ?: [])) as $tagName) {
            $tag = Tag::query()->where('name', $tagName)->first();

            if ($tag === null) {
                $report['new_tags'][] = $tagName;
                $tag = Tag::create(['name' => Str::limit($tagName, 255, '')]);
            }

            $tagIds[] = $tag->id;
        }

        if ($tagIds !== []) {
            $subscriber->tags()->syncWithoutDetaching($tagIds);
        }

        // A value that does not fit its field is left out; the rest of the row is imported.
        foreach ($values as $target => $raw) {
            if (! str_starts_with($target, 'field:') || $raw === '' || ! $fields->has(substr($target, 6))) {
                continue;
            }

            try {
                $subscriber->setFields([substr($target, 6) => $raw]);
            } catch (InvalidArgumentException) {
                $report['invalid_values']++;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  resource|null  $leftOut
     */
    private function leaveOut(array &$report, &$leftOut, int $line, string $email, string $reason): void
    {
        if (count($report['left_out']) < 100) {
            $report['left_out'][] = ['line' => $line, 'email' => $email, 'reason' => $reason];
        }

        if (is_resource($leftOut)) {
            fputcsv($leftOut, [$line, preg_match('/^[=+\-@\t\r]/', $email) === 1 ? "'".$email : $email, self::reason($reason)]);
        }
    }

    /**
     * Why a row was left out, in the reader's language. The report keeps the code.
     */
    public static function reason(string $code): string
    {
        return match ($code) {
            'duplicate' => __('Twice in the file: the first row counts.'),
            'suppressed' => __('On the suppression list.'),
            'deleted' => __('Deleted on purpose: an import does not bring the person back.'),
            default => __('Not an email address.'),
        };
    }

    /**
     * @return resource
     */
    private function openLeftOut(DataTransfer $transfer)
    {
        Storage::disk(DataTransfer::DISK)->put($transfer->errorsPath(), '');
        $handle = fopen(Storage::disk(DataTransfer::DISK)->path($transfer->errorsPath()), 'w');
        fputcsv($handle, [__('Row'), __('Email'), __('Reason')]);

        return $handle;
    }

    /**
     * The rows of a file as lists of text, the header first. CSV files are read in their own
     * delimiter and encoding; XLSX files from their first sheet.
     *
     * @return Generator<int, list<string>>
     */
    private function rows(string $path, string $name): Generator
    {
        if (Str::endsWith(Str::lower($name), '.xlsx')) {
            $reader = new XlsxReader;
        } else {
            $head = (string) file_get_contents($path, false, null, 0, 65536);
            $firstLine = strtok($head, "\r\n") ?: '';
            $delimiter = collect([',', ';', "\t", '|'])->sortByDesc(fn (string $candidate): int => substr_count($firstLine, $candidate))->first();
            $reader = new CsvReader(new CsvOptions(FIELD_DELIMITER: $delimiter, ENCODING: mb_check_encoding($head, 'UTF-8') ? 'UTF-8' : 'Windows-1252'));
        }

        $reader->open($path);

        try {
            $index = 0;

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    yield $index++ => array_map(fn (mixed $cell): string => match (true) {
                        $cell instanceof \DateTimeInterface => $cell->format('Y-m-d'),
                        is_bool($cell) => $cell ? '1' : '0',
                        default => (string) $cell,
                    }, $row->toArray());
                }

                break;
            }
        } finally {
            $reader->close();
        }
    }
}
