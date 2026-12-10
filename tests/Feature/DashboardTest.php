<?php

namespace Tests\Feature;

use App\Jobs\SendRuntimeReport;
use App\Models\JobRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_dashboard_says_where_it_ran_and_records_the_visit(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertSee('the Cipi server')
            ->assertHeader('X-Cipi-Runtime');

        $this->assertStringStartsWith('server;', $response->headers->get('X-Cipi-Runtime'));
        $this->assertDatabaseHas('visits', ['runtime' => 'server', 'path' => '/']);
    }

    public function test_the_runtime_endpoint_answers_json(): void
    {
        $this->getJson('/runtime')
            ->assertOk()
            ->assertJsonPath('where', 'server')
            ->assertJsonStructure(['where', 'php', 'host', 'instance', 'cold_start', 'release']);
    }

    public function test_the_health_route_answers(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_mail_is_queued_for_the_servers_worker(): void
    {
        Queue::fake();

        $this->post('/mail', ['email' => 'andrea@example.com'])
            ->assertRedirect('/');

        $run = JobRun::query()->sole();
        $this->assertSame('an***@example.com', $run->recipient_hint);
        $this->assertSame('queued', $run->status);

        Queue::assertPushed(SendRuntimeReport::class, fn (SendRuntimeReport $job) => $job->jobRunId === $run->id);
    }

    public function test_an_upload_goes_to_the_default_disk(): void
    {
        Storage::fake('local');

        $this->post('/uploads', [
            'file' => UploadedFile::fake()->create('report.pdf', 20, 'application/pdf'),
            'visibility' => 'private',
        ])->assertRedirect('/');

        $this->assertDatabaseHas('uploads', ['visibility' => 'private', 'uploaded_on' => 'server']);
        $this->assertCount(1, Storage::disk('local')->files('documents'));
    }

    public function test_an_upload_over_three_megabytes_is_refused(): void
    {
        Storage::fake('local');

        $this->post('/uploads', [
            'file' => UploadedFile::fake()->create('big.pdf', 4096, 'application/pdf'),
            'visibility' => 'public',
        ])->assertSessionHasErrors('file');

        $this->assertDatabaseCount('uploads', 0);
    }

    public function test_the_lab_can_be_turned_off(): void
    {
        config(['demo.lab' => false]);

        $this->get('/lab/timeout?seconds=0')->assertNotFound();
    }
}
