<?php

namespace Hibira\Laravel\Chat;

use Illuminate\Notifications\Notification;

/**
 * The "hibira-chat" notification channel: posts toHibiraChat() into a
 * conversation. Route a notifiable with routeNotificationForHibiraChat()
 * (a class or group model returning its conversation ID).
 */
class HibiraChatChannel
{
    /** @var Chat */
    protected $chat;

    public function __construct(Chat $chat)
    {
        $this->chat = $chat;
    }

    public function send($notifiable, Notification $notification): ?array
    {
        if (! method_exists($notification, 'toHibiraChat')) {
            throw new \LogicException(get_class($notification).' needs a toHibiraChat($notifiable) method for the hibira-chat channel.');
        }

        $message = $notification->toHibiraChat($notifiable);
        if (is_string($message)) {
            $message = new HibiraChatMessage($message);
        }

        $conversation = $message->conversation
            ?? (method_exists($notifiable, 'routeNotificationFor') ? $notifiable->routeNotificationFor('hibira-chat', $notification) : null);
        if ($conversation === null || $conversation === '') {
            return null;
        }

        if ($message->from === null) {
            return $this->chat->systemMessage((string) $conversation, $message->text, $message->fields);
        }

        $fields = $message->fields + ($message->name === null ? [] : ['name' => $message->name]);

        return $this->chat->sendMessage((string) $conversation, $message->from, $message->text, $fields);
    }
}
