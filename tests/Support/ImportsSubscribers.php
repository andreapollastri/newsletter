<?php

namespace Tests\Support;

use App\Models\DataTransfer;
use Illuminate\Http\UploadedFile;

/**
 * Takes a file through the import the way a person does: upload, check, start.
 */
trait ImportsSubscribers
{
    /**
     * @param  array<string, mixed>  $options  what the second step asks; the mapping guessed from the header is used unless given
     */
    protected function importFile(string $content, array $options = [], string $name = 'people.csv', bool $start = true): DataTransfer
    {
        $this->post('/imports', ['file' => UploadedFile::fake()->createWithContent($name, $content)])->assertSessionHasNoErrors();

        $import = DataTransfer::query()->latest('id')->firstOrFail();

        $this->put("/imports/{$import->id}", $options + [
            'mapping' => $import->options['mapping'],
            'existing' => 'update',
            'status' => 'confirmed',
            'basis' => 'Signed the paper form at the fair, kept in the office.',
            'tag_ids' => [],
        ])->assertSessionHasNoErrors();

        if ($start) {
            $this->post("/imports/{$import->id}/start")->assertSessionHas('success');
        }

        return $import->refresh();
    }
}
