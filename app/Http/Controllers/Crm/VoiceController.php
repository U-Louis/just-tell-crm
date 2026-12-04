<?php

namespace App\Http\Controllers\Crm;

use App\Http\ActingUser;
use App\Http\CrmLog;
use App\Infrastructure\Persistence\Crm\VoiceRunStore;
use App\Infrastructure\Voice\VoiceStop;
use App\Infrastructure\Voice\WhisperClient;
use App\Jobs\RunVoiceInstruction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class VoiceController
{
    public function store(Request $request, ActingUser $acting, WhisperClient $whisper, VoiceRunStore $runs, VoiceStop $stops): RedirectResponse
    {
        $actor = $acting->resolve($request);
        if ($actor === null) {
            return $this->refuse($request, 'user.required');
        }

        $token = $this->token($request);
        if ($stops->stopped($token) || connection_aborted() === 1) {
            return back();
        }

        $clip = $request->file('clip');
        $size = $clip?->getSize();
        if ($clip === null || ! is_int($size) || $size < 1) {
            return $this->refuse($request, 'voice.clip.required');
        }

        $bytes = file_get_contents($clip->getRealPath());
        if ($bytes === false || $bytes === '') {
            return $this->refuse($request, 'voice.clip.required');
        }

        try {
            $transcript = trim($whisper->transcribe($bytes, $clip->getClientOriginalName() ?: 'clip.webm'));
        } catch (RuntimeException) {
            return $this->refuse($request, 'voice.transcribe.failed');
        }

        if ($stops->stopped($token) || connection_aborted() === 1) {
            return back();
        }

        if ($transcript === '') {
            return $this->refuse($request, 'voice.transcript.empty');
        }

        $run = $runs->create($request->session()->getId(), $actor->id, $transcript);
        if ($stops->stopped($token) || connection_aborted() === 1) {
            $runs->cancel($run->id);

            return back();
        }

        RunVoiceInstruction::dispatch($run->id);
        CrmLog::write($request, 'F38', 'success', null);

        return back();
    }

    public function destroy(Request $request, ActingUser $acting, VoiceRunStore $runs, VoiceStop $stops): RedirectResponse
    {
        $actor = $acting->resolve($request);
        if ($actor === null) {
            return $this->refuse($request, 'user.required');
        }

        $stops->mark($this->token($request));
        $run = $runs->latestForSession($request->session()->getId());
        if ($run !== null && ($run->status === 'queued' || $run->status === 'running')) {
            $runs->cancel($run->id);
        }

        return back();
    }

    private function token(Request $request): string
    {
        $token = $request->input('client_token');
        if (! is_string($token) || strlen($token) > 80 || preg_match('/^[A-Za-z0-9-]+$/', $token) !== 1) {
            return '';
        }

        return $token;
    }

    private function refuse(Request $request, string $code): RedirectResponse
    {
        CrmLog::write($request, 'F38', 'refused', $code);

        return back()->with('error', [
            'code' => $code,
            'feature_id' => 'F38',
        ]);
    }
}
