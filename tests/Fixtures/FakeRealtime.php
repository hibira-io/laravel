<?php

namespace Hibira\Laravel\Tests\Fixtures;

/** Records trigger() calls; set $fail to simulate a Hibira outage. */
class FakeRealtime
{
    public $sent = [];

    public $fail = false;

    public $terminated = [];

    public function trigger($channels, $event, $data, $params = [])
    {
        if ($this->fail) {
            throw new \RuntimeException('Hibira unreachable', 503);
        }
        $this->sent[] = ['channels' => (array) $channels, 'event' => $event, 'data' => $data];

        return (object) [];
    }

    public function terminateUserConnections($userId)
    {
        $this->terminated[] = $userId;
    }
}
