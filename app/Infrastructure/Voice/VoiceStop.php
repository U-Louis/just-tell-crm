<?php

namespace App\Infrastructure\Voice;

use Illuminate\Support\Facades\Cache;

final class VoiceStop
{
    public function mark(string $token): void
    {
        if ($token === '') {
            return;
        }

        Cache::put($this->key($token), true, 120);
    }

    public function stopped(string $token): bool
    {
        if ($token === '') {
            return false;
        }

        return Cache::pull($this->key($token)) === true;
    }

    private function key(string $token): string
    {
        return 'voice-stop:'.hash('sha256', $token);
    }
}
