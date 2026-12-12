<?php

namespace Hibira\Laravel\Chat;

/**
 * What a notification's toHibiraChat() returns: a message for a Hibira Chat
 * conversation, sent as a member with from() or as a system message.
 */
class HibiraChatMessage
{
    /** @var string */
    public $text;

    /** @var string|null */
    public $conversation;

    /** @var string|null */
    public $from;

    /** @var string|null */
    public $name;

    /** @var array */
    public $fields = [];

    public function __construct(string $text = '')
    {
        $this->text = $text;
    }

    public static function create(string $text = ''): self
    {
        return new static($text);
    }

    public function text(string $text): self
    {
        $this->text = $text;

        return $this;
    }

    /** The conversation; defaults to the notifiable's routeNotificationForHibiraChat(). */
    public function conversation(string $conversationId): self
    {
        $this->conversation = $conversationId;

        return $this;
    }

    /** Send as this member (a user with HasHibiraChat, or a user ID); without it, a system message. */
    public function from($user, ?string $name = null): self
    {
        if (is_object($user) && method_exists($user, 'hibiraChatId')) {
            $this->from = $user->hibiraChatId();
            $this->name = $name ?? $user->hibiraChatName();
        } else {
            $this->from = (string) (is_object($user) ? $user->getAuthIdentifier() : $user);
            $this->name = $name;
        }

        return $this;
    }

    public function metadata(array $metadata): self
    {
        $this->fields['metadata'] = $metadata;

        return $this;
    }

    /** "offline" (default), "always" or "never", with an optional title and link. */
    public function push(string $when, ?string $title = null, ?string $url = null): self
    {
        $this->fields['push'] = $when;
        if ($title !== null) {
            $this->fields['push_title'] = $title;
        }
        if ($url !== null) {
            $this->fields['push_url'] = $url;
        }

        return $this;
    }

    /** Only members with these roles see it, such as ["teacher"]. */
    public function visibleTo(array $roles): self
    {
        $this->fields['visible_to'] = array_values($roles);

        return $this;
    }
}
