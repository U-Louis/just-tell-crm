<?php

namespace Tests\Feature\Crm;

use App\Domain\Crm\CrmRepository;
use App\Domain\Crm\VoiceRun;
use App\Http\ActingUser;
use App\Http\Controllers\Crm\VoiceController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Voice\VoiceCatalog;
use App\Infrastructure\Persistence\Crm\ContactRecord;
use App\Infrastructure\Persistence\Crm\VoiceRunStore;
use App\Infrastructure\Voice\NodeVoiceAgentRunner;
use App\Infrastructure\Voice\VoiceAgentRunner;
use App\Infrastructure\Voice\VoiceFailureMessage;
use App\Infrastructure\Voice\VoiceStop;
use App\Jobs\RunVoiceInstruction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class VoiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_tools_are_named_routes_and_skip_pages_and_downloads(): void
    {
        $routes = [];
        foreach (VoiceCatalog::tools() as $tool) {
            $routes[] = $tool['route'];
            $this->assertTrue(Route::has($tool['route']), $tool['route']);
            $this->assertSame(str_replace('.', '_', $tool['route']), $tool['name']);
        }

        foreach (VoiceCatalog::EXCLUDED as $route) {
            $this->assertNotContains($route, $routes);
            $this->assertTrue(Route::has($route), $route);
        }
    }

    public function test_tool_endpoint_rejects_a_missing_token(): void
    {
        $this->postJson(route('voice.tools', ['tool' => 'contacts_store']), ['name' => 'Northwind'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'voice.token.required')
            ->assertJsonPath('feature_id', 'F38');
    }

    public function test_contacts_store_tool_creates_a_contact_for_the_run_acting_user(): void
    {
        $ada = User::factory()->create(['name' => 'Ada']);
        $run = app(VoiceRunStore::class)->create('session-ada', $ada->id, 'create a contact named Northwind');

        $this->withHeaders($this->voiceHeaders($run->id))
            ->postJson(route('voice.tools', ['tool' => 'contacts_store']), ['name' => 'Northwind'])
            ->assertOk()
            ->assertJsonPath('name', 'Northwind')
            ->assertJsonPath('column', 'new');

        $this->assertDatabaseHas('contacts', [
            'name' => 'Northwind',
            'column' => 'new',
            'user_id' => $ada->id,
        ]);
    }

    public function test_contacts_show_hides_another_users_contact(): void
    {
        $ada = User::factory()->create(['name' => 'Ada']);
        $ben = User::factory()->create(['name' => 'Ben']);
        $this->withSession(['acting_user_id' => $ben->id])
            ->post(route('contacts.store'), ['name' => 'Northwind']);
        $contactId = (int) ContactRecord::query()->where('name', 'Northwind')->value('id');
        $run = app(VoiceRunStore::class)->create('session-ada', $ada->id, 'show Northwind');

        $this->withHeaders($this->voiceHeaders($run->id))
            ->postJson(route('voice.tools', ['tool' => 'contacts_show']), ['contact_id' => $contactId])
            ->assertNotFound()
            ->assertJsonPath('code', 'voice.not_found');
    }

    public function test_voice_store_saves_the_transcript_and_queues_the_agent(): void
    {
        Bus::fake();
        Http::fake([
            'http://whisper.test/v1/transcribe' => Http::response([
                'text' => 'create a contact named Northwind',
                'language' => 'en',
            ]),
        ]);
        $ada = User::factory()->create(['name' => 'Ada']);

        $response = $this->withSession(['acting_user_id' => $ada->id])
            ->post(route('voice.store'), [
                'clip' => UploadedFile::fake()->createWithContent('clip.webm', 'webm-bytes'),
            ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('voice_runs', [
            'acting_user_id' => $ada->id,
            'transcript' => 'create a contact named Northwind',
            'status' => 'queued',
        ]);
        Bus::assertDispatched(RunVoiceInstruction::class);
        Http::assertSent(function (Request $request) {
            return $request->url() === 'http://whisper.test/v1/transcribe'
                && $request->hasHeader('Authorization', 'Bearer test-whisper');
        });
    }

    public function test_a_failed_voice_run_is_shared_as_an_understood_error(): void
    {
        $ada = User::factory()->create(['name' => 'Ada']);
        $sessionId = str_repeat('a', 40);
        $run = app(VoiceRunStore::class)->create($sessionId, $ada->id, 'et coucou c\'est un test');
        app(VoiceRunStore::class)->fail($run->id, '[unknown] Invalid User API Key');

        $request = HttpRequest::create('/');
        $session = app('session')->driver();
        $session->setId($sessionId);
        $session->start();
        $session->put('acting_user_id', $ada->id);
        $request->setLaravelSession($session);

        $shared = app(HandleInertiaRequests::class)->share($request);

        $this->assertIsArray($shared['voice']);
        $this->assertSame('failed', $shared['voice']['status']);
        $this->assertSame('et coucou c\'est un test', $shared['voice']['transcript']);
        $this->assertSame('The message was not understood : no LLM connected', $shared['voice']['result']);
    }

    public function test_voice_failure_message_names_the_reason(): void
    {
        $this->assertSame(
            'The message was not understood : no LLM connected',
            VoiceFailureMessage::fromAgent(['error' => '[unknown] Invalid User API Key'], ''),
        );
        $this->assertSame(
            'The message was not understood : no LLM connected',
            VoiceFailureMessage::fromDetail('The voice agent failed.'),
        );
        $this->assertSame(
            'The message was not understood : the catalog is empty',
            VoiceFailureMessage::fromDetail('The catalog is empty.'),
        );
    }

    public function test_store_does_not_queue_a_clip_after_stop(): void
    {
        Bus::fake();
        Http::fake([
            'http://whisper.test/v1/transcribe' => Http::response([
                'text' => 'create a contact named Northwind',
                'language' => 'en',
            ]),
        ]);
        $ada = User::factory()->create(['name' => 'Ada']);
        app(VoiceStop::class)->mark('token-1');

        $this->withSession(['acting_user_id' => $ada->id])
            ->post(route('voice.store'), [
                'clip' => UploadedFile::fake()->createWithContent('clip.webm', 'webm-bytes'),
                'client_token' => 'token-1',
            ])
            ->assertRedirect()
            ->assertSessionMissing('error');

        $this->assertDatabaseCount('voice_runs', 0);
        Bus::assertNothingDispatched();
    }

    public function test_cancel_marks_the_client_token_and_redirects(): void
    {
        $ada = User::factory()->create(['name' => 'Ada']);

        $this->withSession(['acting_user_id' => $ada->id])
            ->post(route('voice.cancel'), ['client_token' => 'token-2'])
            ->assertRedirect()
            ->assertSessionMissing('error');

        $this->assertTrue(app(VoiceStop::class)->stopped('token-2'));
    }

    public function test_cancel_stops_the_open_run_for_the_session(): void
    {
        $ada = User::factory()->create(['name' => 'Ada']);
        $sessionId = str_repeat('b', 40);
        $run = app(VoiceRunStore::class)->create($sessionId, $ada->id, 'hello');
        app(VoiceRunStore::class)->claim($run->id);

        $request = HttpRequest::create('/voice/cancel', 'POST', ['client_token' => 'token-3']);
        $session = app('session')->driver();
        $session->setId($sessionId);
        $session->start();
        $session->put('acting_user_id', $ada->id);
        $request->setLaravelSession($session);

        app(VoiceController::class)->destroy(
            $request,
            app(ActingUser::class),
            app(VoiceRunStore::class),
            app(VoiceStop::class),
        );

        $this->assertSame('cancelled', app(VoiceRunStore::class)->find($run->id)?->status);
        $this->assertTrue(app(VoiceStop::class)->stopped('token-3'));
    }

    public function test_a_cancelled_run_is_not_stored_as_a_failure(): void
    {
        $ada = User::factory()->create(['name' => 'Ada']);
        $run = app(VoiceRunStore::class)->create(str_repeat('c', 40), $ada->id, 'hello');
        $this->app->instance(VoiceAgentRunner::class, new class implements VoiceAgentRunner
        {
            public function run(VoiceRun $run, string $actingUserName): string
            {
                app(VoiceRunStore::class)->cancel($run->id);

                return 'should not be saved';
            }
        });

        $job = new RunVoiceInstruction($run->id);
        $job->handle(app(VoiceRunStore::class), app(VoiceAgentRunner::class), app(CrmRepository::class));

        $fresh = app(VoiceRunStore::class)->find($run->id);
        $this->assertNotNull($fresh);
        $this->assertSame('cancelled', $fresh->status);
        $this->assertNull($fresh->result);
    }

    public function test_a_running_process_stops_when_the_run_is_cancelled(): void
    {
        $ada = User::factory()->create(['name' => 'Ada']);
        $run = app(VoiceRunStore::class)->create(str_repeat('d', 40), $ada->id, 'hello');
        app(VoiceRunStore::class)->claim($run->id);
        $process = new Process(['php', '-r', 'sleep(30);']);
        $process->setTimeout(5);
        $process->start();
        app(VoiceRunStore::class)->cancel($run->id);

        try {
            $this->assertTrue(app(NodeVoiceAgentRunner::class)->untilStopped($process, $run->id));
            $this->assertFalse($process->isRunning());
        } finally {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function voiceHeaders(int $runId): array
    {
        return [
            'Authorization' => 'Bearer test-voice-token',
            'X-Voice-Run' => (string) $runId,
        ];
    }
}
