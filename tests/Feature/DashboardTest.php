<?php

namespace Tests\Feature;

use App\Jobs\ExecuteQaRun;
use App\Livewire\Dashboard;
use App\Models\Project;
use App\Models\QaRun;
use App\Models\User;
use App\Services\GitHub\GitHubAppClient;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'autoqa.local_targets' => ['http://127.0.0.1:9000'],
            'autoqa.model_url' => 'http://127.0.0.1:8080/v1',
            'autoqa.browser_url' => 'http://127.0.0.1:3001',
            'autoqa.browser_worker_url' => 'http://127.0.0.1:3001',
            'autoqa.browser_worker_token' => str_repeat('t', 32),
        ]);
    }

    public function test_dashboard_redirects_unauthenticated_visitors(): void
    {
        $response = $this->get('/dashboard');

        $response->assertRedirect(route('login'));
    }

    public function test_dashboard_only_shows_operator_owned_projects(): void
    {
        $operator = User::factory()->create();
        Project::factory()->for($operator)->create(['name' => 'Visible project']);
        Project::factory()->create(['name' => 'Another operator private project']);

        $response = $this->actingAs($operator)->get('/dashboard');

        $response->assertOk()->assertSee('Visible project')->assertDontSee('Another operator private project');
    }

    public function test_project_dropdown_can_open_runs_from_project_management(): void
    {
        $user = User::factory()->create();
        Project::factory()->for($user)->create(['name' => 'First project']);
        $selected = Project::factory()->for($user)->create(['name' => 'Selected project']);

        Livewire::actingAs($user)->test(Dashboard::class)
            ->call('newProject')->assertSet('showingProjectForm', true)
            ->call('manageProjects')->assertSet('panel', 'projects')->assertSet('showingProjectForm', false)
            ->call('switchProject', $selected->id)
            ->assertSet('selectedProjectId', $selected->id)
            ->assertSet('panel', 'workspace')
            ->assertSee('Selected project');
    }

    public function test_saving_local_project_records_owner_and_explicit_repair_policy_without_test_instructions(): void
    {
        $operator = User::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->assertDontSee('What should the agent test?')
            ->assertDontSee('What should happen?')
            ->set('name', 'Student portal')
            ->set('repositoryUrl', 'https://github.com/example/student-portal')
            ->set('websiteUrl', 'http://127.0.0.1:9000/register')
            ->set('targetMode', 'local')
            ->set('repairPolicy', 'verified_pr')
            ->call('saveProject')->assertHasNoErrors();

        $this->assertDatabaseHas('projects', [
            'user_id' => $operator->id, 'name' => 'Student portal',
            'repository_url' => 'https://github.com/example/student-portal',
            'website_url' => 'http://127.0.0.1:9000/register',
            'target_mode' => 'local', 'repair_policy' => 'verified_pr',
        ]);
    }

    public function test_project_requires_a_name_and_website(): void
    {
        $operator = User::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('saveProject')->assertHasErrors(['name', 'websiteUrl']);

        $this->assertDatabaseCount('projects', 0);
    }

    public function test_website_only_project_saves_and_queues_an_automatic_run_without_a_model_or_source_binding(): void
    {
        $operator = User::factory()->create();
        config(['autoqa.model_url' => '']);
        Queue::fake([ExecuteQaRun::class]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->set('name', 'Website check')
            ->set('websiteUrl', 'http://127.0.0.1:9000/register')
            ->set('targetMode', 'local')
            ->set('baseBranch', 'main')
            ->set('deployedSha', str_repeat('b', 40))
            ->call('saveProject')->assertHasNoErrors()
            ->assertSet('panel', 'projects')
            ->call('setPanel', 'workspace')
            ->assertSee('Test and report')
            ->assertDontSee('The deployed commit is not recorded.')
            ->call('startRun')->assertHasNoErrors();

        $project = Project::query()->sole();
        $this->assertDatabaseHas('projects', [
            'id' => $project->id, 'user_id' => $operator->id,
            'repository_url' => null, 'repair_policy' => 'report_only',
            'base_branch' => null, 'deployed_sha' => null,
        ]);
        $this->assertDatabaseHas('qa_runs', [
            'project_id' => $project->id, 'status' => 'queued', 'base_sha' => null, 'automatic' => true,
        ]);
        Queue::assertPushed(ExecuteQaRun::class, 1);
    }

    public function test_website_only_connection_check_does_not_contact_github(): void
    {
        $operator = User::factory()->create();
        Project::factory()->for($operator)->local()->create([
            'repository_url' => null, 'website_url' => 'http://127.0.0.1:9000/register',
            'repair_policy' => 'report_only',
        ]);
        $this->mock(GitHubAppClient::class)->shouldNotReceive('inspectRepository');

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('checkConnection')->assertHasNoErrors()
            ->assertSet('connection.ok', true)
            ->assertSee('This project will produce a report.');
    }

    public function test_a_website_only_project_can_add_a_repository_and_remove_it_again(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->local()->create([
            'repository_url' => null, 'website_url' => 'http://127.0.0.1:9000/register',
            'repair_policy' => 'report_only',
        ]);

        $component = Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('editProject', $project->id)->assertSet('repositoryUrl', '')
            ->set('repositoryUrl', 'https://github.com/example/portal')
            ->set('deployedSha', str_repeat('c', 40))
            ->call('saveProject')->assertHasNoErrors();

        $this->assertDatabaseHas('projects', [
            'id' => $project->id, 'repository_url' => 'https://github.com/example/portal',
            'repair_policy' => 'verified_pr', 'deployed_sha' => str_repeat('c', 40),
        ]);

        $component->call('editProject', $project->id)
            ->set('repositoryUrl', '   ')
            ->call('saveProject')->assertHasNoErrors();

        $this->assertDatabaseHas('projects', [
            'id' => $project->id, 'repository_url' => null,
            'repair_policy' => 'report_only', 'deployed_sha' => null,
        ]);
        $this->assertDatabaseCount('projects', 1);
    }

    public function test_a_nonempty_repository_must_still_be_a_github_url(): void
    {
        $operator = User::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->set('name', 'Website check')
            ->set('repositoryUrl', 'https://gitlab.com/example/portal')
            ->set('websiteUrl', 'http://127.0.0.1:9000/register')
            ->set('targetMode', 'local')
            ->call('saveProject')->assertHasErrors('repositoryUrl')
            ->assertSee('Enter a GitHub repository URL');

        $this->assertDatabaseCount('projects', 0);
    }

    public function test_editing_project_adds_deployed_version_without_creating_duplicate(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->local()->create([
            'website_url' => 'http://127.0.0.1:9000', 'deployed_sha' => null,
        ]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('editProject', $project->id)
            ->set('deployedSha', str_repeat('b', 40))
            ->call('saveProject')->assertHasNoErrors();

        $this->assertDatabaseCount('projects', 1);
        $this->assertDatabaseHas('projects', [
            'id' => $project->id, 'user_id' => $operator->id, 'deployed_sha' => str_repeat('b', 40),
        ]);
    }

    public function test_editing_project_rejects_another_operator_project_with_404(): void
    {
        $operator = User::factory()->create();
        $foreign = Project::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('editProject', $foreign->id)->assertNotFound();

        $this->assertModelExists($foreign);
    }

    public function test_active_run_blocks_changes_to_project_configuration(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create();
        QaRun::factory()->for($project)->create(['status' => 'testing']);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('editProject', $project->id)->assertHasErrors('run')
            ->assertSet('showingProjectForm', false);

        $this->assertDatabaseHas('projects', ['id' => $project->id, 'goal' => $project->goal]);
    }

    public function test_local_project_rejects_origin_not_allowed_by_administrator(): void
    {
        $operator = User::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->set('name', 'Portal')
            ->set('repositoryUrl', 'https://github.com/example/portal')
            ->set('websiteUrl', 'http://127.0.0.1:9999')
            ->set('targetMode', 'local')
            ->call('saveProject')->assertHasErrors('websiteUrl')
            ->assertSee('This local address is not configured on the browser server.');

        $this->assertDatabaseCount('projects', 0);
    }

    public function test_project_selection_rejects_another_operator_project_with_404(): void
    {
        $operator = User::factory()->create();
        $other = Project::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('selectProject', $other->id)->assertNotFound();
    }

    public function test_run_selection_rejects_another_operator_run_with_404(): void
    {
        $operator = User::factory()->create();
        Project::factory()->for($operator)->create();
        $foreign = QaRun::factory()->create();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('selectRun', $foreign->id)->assertNotFound();
    }

    public function test_starting_run_uses_automatic_check_instructions_and_queues_work_for_an_existing_project(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create(['deployed_sha' => str_repeat('a', 40)]);
        Queue::fake([ExecuteQaRun::class]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('startRun')->assertHasNoErrors();

        $this->assertDatabaseHas('qa_runs', [
            'project_id' => $project->id, 'status' => 'queued',
            'automatic' => true, 'advanced' => true, 'guidance' => null,
            'goal' => QaRun::ADVANCED_GOAL, 'expected_behavior' => QaRun::AUTOMATIC_EXPECTED_BEHAVIOR,
            'base_sha' => str_repeat('a', 40),
        ]);
        $run = QaRun::query()->sole();
        Queue::assertPushed(ExecuteQaRun::class, fn (ExecuteQaRun $job): bool => $job->runId === $run->id);
    }

    public function test_project_cannot_queue_a_second_active_run(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create();
        QaRun::factory()->for($project)->create(['status' => 'testing']);
        Queue::fake();

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('startRun')->assertHasErrors('run');

        $this->assertDatabaseCount('qa_runs', 1);
        Queue::assertNothingPushed();
    }

    #[TestWith(['needs_configuration'])]
    #[TestWith(['verification_failed'])]
    #[TestWith(['suggestion_ready'])]
    #[TestWith(['ready_for_review'])]
    #[TestWith(['report_ready'])]
    public function test_finished_attempt_does_not_block_a_new_run(string $status): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create();
        QaRun::factory()->for($project)->create(['status' => $status]);
        Queue::fake([ExecuteQaRun::class]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('startRun')->assertHasNoErrors();

        $this->assertDatabaseCount('qa_runs', 2);
        Queue::assertPushed(ExecuteQaRun::class, 1);
    }

    public function test_the_review_can_queue_without_a_model_and_saves_operator_guidance(): void
    {
        $operator = User::factory()->create();
        Project::factory()->for($operator)->create();
        config(['autoqa.model_url' => '']);
        Queue::fake([ExecuteQaRun::class]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->assertSee('Connect a model in Settings to enable code repair proposals.')
            ->set('runGuidance', '  Focus on the mobile pricing page.  ')
            ->call('startRun')->assertHasNoErrors();

        $this->assertDatabaseHas('qa_runs', ['status' => 'queued', 'advanced' => true, 'guidance' => 'Focus on the mobile pricing page.']);
        Queue::assertPushed(ExecuteQaRun::class, 1);
    }

    public function test_an_operator_can_queue_with_their_api_when_the_local_model_is_not_configured(): void
    {
        $operator = User::factory()->create([
            'model_provider' => 'openai', 'model_name' => 'test-model', 'model_api_key' => 'owner-key',
        ]);
        Project::factory()->for($operator)->create();
        config(['autoqa.model_url' => '']);
        Queue::fake([ExecuteQaRun::class]);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('startRun')->assertHasNoErrors();

        $this->assertDatabaseCount('qa_runs', 1);
        Queue::assertPushed(ExecuteQaRun::class, 1);
    }

    public function test_cancel_records_operator_owned_run_as_cancelled(): void
    {
        $this->freezeTime();
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create();
        $run = QaRun::factory()->for($project)->create(['status' => 'testing']);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('cancelRun', $run->id)->assertHasNoErrors();

        $this->assertDatabaseHas('qa_runs', [
            'id' => $run->id, 'status' => 'cancelled', 'finished_at' => now()->toDateTimeString(),
        ]);
    }

    public function test_cancel_rejects_another_operator_run_without_mutation(): void
    {
        $operator = User::factory()->create();
        Project::factory()->for($operator)->create();
        $foreign = QaRun::factory()->create(['status' => 'testing']);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('cancelRun', $foreign->id)->assertNotFound();

        $this->assertDatabaseHas('qa_runs', ['id' => $foreign->id, 'status' => 'testing', 'finished_at' => null]);
    }

    public function test_cancel_does_not_change_completed_run_result(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create();
        $run = QaRun::factory()->for($project)->create(['status' => 'completed']);

        Livewire::actingAs($operator)->test(Dashboard::class)
            ->call('cancelRun', $run->id)->assertHasNoErrors();

        $this->assertDatabaseHas('qa_runs', ['id' => $run->id, 'status' => 'completed']);
    }

    public function test_project_text_is_escaped_when_rendered(): void
    {
        $operator = User::factory()->create();
        $unsafe = '<script>alert("project")</script>';
        Project::factory()->for($operator)->create(['name' => $unsafe, 'goal' => $unsafe, 'expected_behavior' => $unsafe]);

        $response = $this->actingAs($operator)->get('/dashboard');

        $response->assertOk()->assertSee($unsafe)->assertDontSee($unsafe, false);
    }
}
