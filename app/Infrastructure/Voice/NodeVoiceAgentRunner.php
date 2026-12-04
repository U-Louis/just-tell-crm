<?php

namespace App\Infrastructure\Voice;

use App\Domain\Crm\VoiceRun;
use App\Infrastructure\Persistence\Crm\VoiceRunStore;
use RuntimeException;
use Symfony\Component\Process\Process;

final class NodeVoiceAgentRunner implements VoiceAgentRunner
{
    public function __construct(private VoiceRunStore $runs) {}

    public function run(VoiceRun $run, string $actingUserName): string
    {
        $environment = getenv();
        if ($environment === false) {
            $environment = [];
        }

        $environment['CURSOR_API_KEY'] = (string) config('voice.cursor_key');
        $environment['CURSOR_MODEL'] = (string) config('voice.cursor_model');
        $environment['VOICE_TOKEN'] = (string) config('voice.token');
        $environment['VOICE_APP_URL'] = (string) config('voice.app_url');

        $process = new Process(
            ['node', '--experimental-strip-types', base_path('voice/run-agent.ts')],
            base_path(),
            $environment,
            json_encode([
                'runId' => $run->id,
                'transcript' => $run->transcript,
                'actingUserId' => $run->actingUserId,
                'actingUserName' => $actingUserName,
                'cwd' => base_path(),
            ], JSON_THROW_ON_ERROR),
            160,
        );
        $process->setOptions(['create_process_group' => true]);
        if ($this->runs->find($run->id)?->status === 'cancelled') {
            return '';
        }

        $process->start();
        if ($this->untilStopped($process, $run->id)) {
            return '';
        }

        $payload = $this->payload($process->getOutput());
        if (! $process->isSuccessful() || ($payload['status'] ?? '') !== 'finished') {
            throw new RuntimeException(VoiceFailureMessage::fromAgent($payload, $process->getErrorOutput()));
        }

        return is_string($payload['result'] ?? null) ? $payload['result'] : '';
    }

    public function untilStopped(Process $process, int $runId): bool
    {
        if ($this->cancelled($runId)) {
            if ($process->isRunning()) {
                $process->stop(1);
            }

            return true;
        }

        while ($process->isRunning()) {
            if ($this->cancelled($runId)) {
                $process->stop(1);

                return true;
            }

            $process->checkTimeout();
            usleep(200000);
        }

        return $this->cancelled($runId);
    }

    private function cancelled(int $runId): bool
    {
        return $this->runs->find($runId)?->status === 'cancelled';
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $output): array
    {
        $lines = preg_split("/\r\n|\n|\r/", trim($output)) ?: [];
        foreach (array_reverse($lines) as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded) && is_string($decoded['status'] ?? null)) {
                return $decoded;
            }
        }

        return [];
    }
}
