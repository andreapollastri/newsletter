<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MessageOpen extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'message_send_id',
        'opened_at',
        'ip_address',
        'user_agent',
        'opens_total',
        'last_opened_at',
        'is_machine',
        'client',
        'device',
        'os',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'last_opened_at' => 'datetime',
            'is_machine' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<MessageSend, $this>
     */
    public function messageSend(): BelongsTo
    {
        return $this->belongsTo(MessageSend::class);
    }
}
