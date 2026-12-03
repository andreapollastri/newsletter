<?php

namespace App\Enums;

enum MessageStatus: string
{
    case Draft = 'draft';
    case Ready = 'ready';
    case Sending = 'sending';
    case Paused = 'paused';
    case Sent = 'sent';

    /**
     * Whether the message has left the hands of whoever wrote it: it is going out, waiting to go on,
     * or gone.
     */
    public function isOut(): bool
    {
        return in_array($this, [self::Sending, self::Paused, self::Sent], true);
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Ready => __('Ready'),
            self::Sending => __('Sending'),
            self::Paused => __('Paused'),
            self::Sent => __('Sent'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Ready => 'warning',
            self::Sending => 'info',
            self::Paused => 'warning',
            self::Sent => 'success',
        };
    }
}
