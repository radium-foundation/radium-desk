<?php

namespace App\Notifications\Concerns;

trait DeliversTodoTelegram
{
    /**
     * @return list<string>
     */
    protected function todoNotificationChannels(): array
    {
        $channels = ['database'];

        if (config('todos.telegram_enabled', false)) {
            $channels[] = 'user-telegram';
        }

        return $channels;
    }
}