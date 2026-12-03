<?php

namespace App\Enums;

enum MessageStatus: string
{
    case Draft = 'draft';
    case Ready = 'ready';
    case Sending = 'sending';
    case Sent = 'sent';

    public function getLabel(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Ready => __('Ready'),
            self::Sending => __('Sending'),
            self::Sent => __('Sent'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Ready => 'warning',
            self::Sending => 'info',
            self::Sent => 'success',
        };
    }
}
