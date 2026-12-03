<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A block of the editor kept with a name, to be dropped into other messages.
 *
 * @property int $id
 * @property string $name
 * @property array<string, mixed> $block
 */
class SavedBlock extends Model
{
    protected $fillable = ['name', 'block', 'created_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['block' => 'array'];
    }
}
