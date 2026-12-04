<?php

namespace App\Infrastructure\Voice;

final class VoiceFailureMessage
{
    public const PREFIX = 'The message was not understood : ';

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromAgent(array $payload, string $errorOutput): string
    {
        $detail = '';
        if (is_string($payload['error'] ?? null) && trim($payload['error']) !== '') {
            $detail = trim($payload['error']);
        } elseif (is_string($payload['result'] ?? null) && trim($payload['result']) !== '') {
            $detail = trim($payload['result']);
        } else {
            $detail = trim($errorOutput);
        }

        return self::fromDetail($detail);
    }

    public static function fromDetail(string $detail): string
    {
        $detail = trim($detail);
        if (str_starts_with($detail, self::PREFIX)) {
            return $detail;
        }

        return self::PREFIX.self::reason($detail);
    }

    private static function reason(string $detail): string
    {
        $text = strtolower($detail);
        if (
            $detail === ''
            || str_contains($text, 'api key')
            || str_contains($text, 'unauthenticated')
            || str_contains($text, 'unauthorized')
            || str_contains($text, 'authentication')
            || str_contains($text, 'llm')
            || $text === 'the voice agent failed.'
            || $text === 'the voice agent failed'
        ) {
            return 'no LLM connected';
        }

        $cleaned = trim((string) preg_replace('/^\[[^\]]+\]\s*/', '', $detail));
        $cleaned = rtrim($cleaned, '.');
        if ($cleaned === '') {
            return 'no LLM connected';
        }

        return lcfirst($cleaned);
    }
}
