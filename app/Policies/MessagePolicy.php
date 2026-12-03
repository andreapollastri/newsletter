<?php

namespace App\Policies;

use App\Enums\MessageStatus;
use App\Models\Message;
use App\Models\User;

/**
 * 2.x rules, expressed with permissions: without `messages.view-sent` a person does not see what is
 * going out or went out; without `messages.send` they only work on drafts; nobody edits or deletes a
 * message that is being sent or was sent.
 */
class MessagePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('messages.view');
    }

    public function view(User $user, Message $message): bool
    {
        if ($this->isOut($message)) {
            return $user->can('messages.view-sent');
        }

        return $user->can('messages.view');
    }

    public function create(User $user): bool
    {
        return $user->can('messages.create');
    }

    public function update(User $user, Message $message): bool
    {
        return $this->canChange($user, $message, 'messages.update');
    }

    public function delete(User $user, Message $message): bool
    {
        return ! $message->is_automated && $this->canChange($user, $message, 'messages.delete');
    }

    /**
     * Schedule, send now, send a test.
     */
    public function send(User $user, Message $message): bool
    {
        return ! $this->isOut($message) && $user->can('messages.send');
    }

    /**
     * Pause, resume or stop a message that is going out.
     */
    public function control(User $user, Message $message): bool
    {
        return in_array($message->status, [MessageStatus::Sending, MessageStatus::Paused], true) && $user->can('messages.send');
    }

    public function restore(User $user, Message $message): bool
    {
        return $user->can('messages.send');
    }

    public function forceDelete(User $user, Message $message): bool
    {
        return $user->can('messages.send');
    }

    private function canChange(User $user, Message $message, string $permission): bool
    {
        if ($this->isOut($message) || ! $user->can($permission)) {
            return false;
        }

        return $message->status === MessageStatus::Draft || $user->can('messages.send');
    }

    private function isOut(Message $message): bool
    {
        return $message->status->isOut();
    }
}
