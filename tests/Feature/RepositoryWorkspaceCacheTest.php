<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Services\GitHub\GitHubAppClient;
use App\Services\GitHub\RepositoryWorkspaceCache;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RepositoryWorkspaceCacheTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const REPOSITORY = 'https://github.com/example/workspace';

    private const TREE = '1111111111111111111111111111111111111111';

    private const BLOB = '2222222222222222222222222222222222222222';

    private string $cacheDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cacheDirectory = sys_get_temp_dir().'/autoqa-workspace-test-'.bin2hex(random_bytes(10));
        config(['cache.stores.file.path' => $this->cacheDirectory.'/data', 'cache.stores.file.lock_path' => $this->cacheDirectory.'/locks']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->cacheDirectory);

        parent::tearDown();
    }

    public function test_small_repository_searches_folders_history_and_reopened_files_use_the_encrypted_local_snapshot(): void
    {
        $project = Project::factory()->create(['repository_url' => self::REPOSITORY]);
        $github = $this->mock(GitHubAppClient::class);
        $file = ['path' => 'app/Hello.php', 'content' => '<?php print "Hello";', 'sha' => self::BLOB, 'editable' => true];
        $branches = ['items' => [['name' => 'main', 'sha' => self::TREE, 'protected' => false]], 'has_more' => false];
        $commits = ['items' => [['sha' => self::TREE, 'message' => 'First commit', 'author' => 'operator', 'authored_at' => '']], 'has_more' => false];
        $pullFiles = ['files' => [['path' => 'app/Hello.php', 'patch' => '+Hello']], 'truncated' => false];

        $github->shouldReceive('workspacePermissions')->once()->with(self::REPOSITORY)->andReturn($this->permissions(9_999_999));
        $github->shouldReceive('workspaceIndex')->once()->with(self::REPOSITORY, 'main', 10_000_000)->andReturn($this->index());
        $github->shouldReceive('listBranches')->once()->with(self::REPOSITORY, 1)->andReturn($branches);
        $github->shouldReceive('listWorkspaceCommits')->once()->with(self::REPOSITORY, 'main', 1)->andReturn($commits);
        $github->shouldReceive('listPullRequestFiles')->once()->with(self::REPOSITORY, 7)->andReturn($pullFiles);
        $github->shouldReceive('readWorkspaceIndexedFile')->once()
            ->with(self::REPOSITORY, 'main', 'app/Hello.php', self::BLOB, 20)->andReturn($file);
        $github->shouldNotReceive('workspaceTree', 'searchWorkspaceFiles', 'readWorkspaceFile');

        $cache = app(RepositoryWorkspaceCache::class);
        $this->assertSame('main', $cache->permissions($project, self::REPOSITORY)['default_branch']);
        $this->assertSame(['app', 'README.md'], array_column($cache->tree($project, self::REPOSITORY, 'main')['entries'], 'path'));
        $this->assertSame(['app/Hello.php'], array_column($cache->tree($project, self::REPOSITORY, 'main', 'app')['entries'], 'path'));
        $this->assertSame([['path' => 'app/Hello.php', 'name' => 'Hello.php']], $cache->search($project, self::REPOSITORY, 'main', 'Hello')['items']);

        $this->assertSame($branches, $cache->branches($project, self::REPOSITORY, 1));
        $this->assertSame($commits, $cache->commits($project, self::REPOSITORY, 'main', 1));
        $this->assertSame($pullFiles, $cache->pullFiles($project, self::REPOSITORY, 7));
        $this->assertSame($file, $cache->file($project, self::REPOSITORY, 'main', 'app/Hello.php'));

        $nextRequest = app(RepositoryWorkspaceCache::class);
        $this->assertSame($branches, $nextRequest->branches($project, self::REPOSITORY, 1));
        $this->assertSame($commits, $nextRequest->commits($project, self::REPOSITORY, 'main', 1));
        $this->assertSame($pullFiles, $nextRequest->pullFiles($project, self::REPOSITORY, 7));
        $this->assertSame($file, $nextRequest->file($project, 'https://github.com/Example/Workspace.git/', 'main', 'app/Hello.php'));

        $data = File::allFiles($this->cacheDirectory.'/data');
        $this->assertCount(1, $data);
        $this->assertStringNotContainsString('Hello.php', $data[0]->getContents());
        $this->assertStringNotContainsString('First commit', $data[0]->getContents());
    }

    #[DataProvider('liveConfigurations')]
    public function test_ineligible_repository_metadata_and_files_are_fetched_live(?int $size, ?string $indexResult): void
    {
        $project = Project::factory()->create(['repository_url' => self::REPOSITORY]);
        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('workspacePermissions')->twice()->andReturn($this->permissions($size));
        $index = $github->shouldReceive('workspaceIndex')->times($indexResult === null ? 0 : 1);
        if ($indexResult === 'error') {
            $index->andThrow(new RuntimeException('The optional recursive tree endpoint returned HTTP 403.'));
        } else {
            $index->andReturnNull();
        }
        $github->shouldReceive('workspaceTree')->twice()->andReturn(['entries' => [], 'truncated' => $indexResult !== null]);
        $github->shouldReceive('listBranches')->twice()->andReturn(['items' => [], 'has_more' => false]);
        $github->shouldReceive('readWorkspaceFile')->twice()->andReturn(['path' => 'README.md', 'content' => 'live text', 'sha' => self::BLOB, 'editable' => false]);
        $github->shouldNotReceive('readWorkspaceIndexedFile');

        $cache = app(RepositoryWorkspaceCache::class);
        for ($request = 0; $request < 2; $request++) {
            $this->assertSame($size, $cache->permissions($project, self::REPOSITORY)['size_bytes']);
            $this->assertSame([], $cache->branches($project, self::REPOSITORY, 1)['items']);
            $this->assertSame($indexResult !== null, $cache->tree($project, self::REPOSITORY, 'main')['truncated']);
            $this->assertSame('live text', $cache->file($project, self::REPOSITORY, 'main', 'README.md')['content']);
            $cache->forget($project, reconsiderSize: false);
        }
    }

    /** @return array<string, array{?int, ?string}> */
    public static function liveConfigurations(): array
    {
        return [
            'at the size limit' => [10_000_000, null],
            'unknown repository size' => [null, null],
            'incomplete eligible repository index' => [100, 'incomplete'],
            'recursive tree API error' => [100, 'error'],
        ];
    }

    public function test_a_new_branch_that_exceeds_limits_discards_the_cached_repository_data(): void
    {
        $project = Project::factory()->create(['repository_url' => self::REPOSITORY]);
        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('workspacePermissions')->once()->andReturn($this->permissions(100));
        $github->shouldReceive('workspaceIndex')->once()->with(self::REPOSITORY, 'main', 10_000_000)->andReturn($this->index());
        $github->shouldReceive('workspaceIndex')->once()->with(self::REPOSITORY, 'oversized', 10_000_000)->andReturnNull();
        $github->shouldReceive('workspaceTree')->once()->with(self::REPOSITORY, 'oversized', '')->andReturn(['entries' => [], 'truncated' => true]);
        $github->shouldReceive('workspaceTree')->once()->with(self::REPOSITORY, 'main', '')->andReturn(['entries' => [], 'truncated' => false]);

        $cache = app(RepositoryWorkspaceCache::class);
        $cache->permissions($project, self::REPOSITORY);
        $this->assertSame(['app', 'README.md'], array_column($cache->tree($project, self::REPOSITORY, 'main')['entries'], 'path'));
        $this->assertTrue($cache->tree($project, self::REPOSITORY, 'oversized')['truncated']);
        $this->assertSame([], $cache->tree($project, self::REPOSITORY, 'main')['entries']);
    }

    public function test_reads_do_not_extend_the_snapshot_lifetime_and_an_expired_snapshot_is_fetched_again(): void
    {
        $this->freezeTime();
        $project = Project::factory()->create(['repository_url' => self::REPOSITORY]);
        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('workspacePermissions')->twice()->andReturn($this->permissions(70), $this->permissions(90));
        $github->shouldReceive('workspaceIndex')->twice()->andReturn($this->index());
        $cache = app(RepositoryWorkspaceCache::class);

        $this->assertSame(70, $cache->permissions($project, self::REPOSITORY)['size_bytes']);
        $this->travel(290)->seconds();
        $this->assertSame(70, $cache->permissions($project, self::REPOSITORY)['size_bytes']);
        $this->travel(11)->seconds();
        $this->assertSame(['app/Hello.php'], array_column($cache->tree($project, self::REPOSITORY, 'main', 'app')['entries'], 'path'));
        $this->assertSame(90, $cache->permissions($project, self::REPOSITORY)['size_bytes']);
    }

    public function test_a_refresh_prevents_an_inflight_response_from_refilling_the_old_cache(): void
    {
        $project = Project::factory()->create(['repository_url' => self::REPOSITORY]);
        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('workspacePermissions')->twice()->andReturn($this->permissions(200));
        $github->shouldReceive('workspaceIndex')->twice()->andReturn($this->index());
        $github->shouldReceive('listBranches')->once()->andReturnUsing(function () use ($project): array {
            app(RepositoryWorkspaceCache::class)->forget($project);

            return ['items' => [['name' => 'outdated', 'sha' => self::TREE, 'protected' => false]], 'has_more' => false];
        });
        $github->shouldReceive('listBranches')->once()->andReturn(['items' => [['name' => 'fresh', 'sha' => self::TREE, 'protected' => false]], 'has_more' => false]);

        $cache = app(RepositoryWorkspaceCache::class);
        $cache->permissions($project, self::REPOSITORY);
        $this->assertSame('outdated', $cache->branches($project, self::REPOSITORY, 1)['items'][0]['name']);
        $this->assertSame('fresh', $cache->branches($project, self::REPOSITORY, 1)['items'][0]['name']);
    }

    public function test_cached_data_is_not_used_for_another_project_owner_or_a_replaced_repository(): void
    {
        $project = Project::factory()->create(['repository_url' => self::REPOSITORY]);
        $otherProject = Project::factory()->create(['repository_url' => self::REPOSITORY]);
        $replacement = 'https://github.com/example/replacement';
        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('workspacePermissions')->twice()->with(self::REPOSITORY)->andReturn($this->permissions(100), $this->permissions(null));
        $github->shouldReceive('workspacePermissions')->once()->with($replacement)->andReturn($this->permissions(null));
        $github->shouldReceive('workspaceIndex')->once()->andReturn($this->index());
        $github->shouldReceive('workspaceTree')->once()->with(self::REPOSITORY, 'main', '')->andReturn(['entries' => [], 'truncated' => false]);
        $github->shouldReceive('workspaceTree')->once()->with($replacement, 'main', '')->andReturn(['entries' => [], 'truncated' => false]);

        $cache = app(RepositoryWorkspaceCache::class);
        $cache->permissions($project, self::REPOSITORY);
        $this->assertNotEmpty($cache->tree($project, self::REPOSITORY, 'main')['entries']);
        $this->assertSame([], $cache->tree($otherProject, self::REPOSITORY, 'main')['entries']);
        $project->update(['repository_url' => $replacement]);
        $this->assertSame([], $cache->tree($project, $replacement, 'main')['entries']);
    }

    public function test_opening_published_changes_can_seed_the_snapshot_and_immutable_baselines_reuse_one_file_read(): void
    {
        $project = Project::factory()->create(['repository_url' => self::REPOSITORY]);
        $github = $this->mock(GitHubAppClient::class);
        $github->shouldReceive('workspacePermissions')->once()->with(self::REPOSITORY)->andReturn($this->permissions(100));
        $github->shouldReceive('workspaceIndex')->once()->with(self::REPOSITORY, 'main', 10_000_000)->andReturn($this->index());
        $github->shouldReceive('listPullRequestFiles')->once()->with(self::REPOSITORY, 7)->andReturn(['files' => [], 'truncated' => false]);
        $github->shouldReceive('readWorkspaceFile')->once()->with(self::REPOSITORY, self::TREE, 'README.md')->andReturn([
            'path' => 'README.md', 'sha' => self::BLOB, 'content' => 'base', 'editable' => true,
        ]);

        $cache = app(RepositoryWorkspaceCache::class);
        $this->assertSame([], $cache->pullFiles($project, self::REPOSITORY, 7)['files']);
        $this->assertSame([], $cache->pullFiles($project, self::REPOSITORY, 7)['files']);
        $this->assertSame('base', $cache->file($project, self::REPOSITORY, self::TREE, 'README.md')['content']);
        $this->assertSame('base', $cache->file($project, self::REPOSITORY, self::TREE, 'README.md')['content']);
        $this->assertSame(['app', 'README.md'], array_column($cache->tree($project, self::REPOSITORY, 'main')['entries'], 'path'));
    }

    /** @return array{default_branch: string, can_write_contents: bool, can_write_pull_requests: bool, size_bytes: ?int} */
    private function permissions(?int $size): array
    {
        return ['default_branch' => 'main', 'can_write_contents' => true, 'can_write_pull_requests' => true, 'size_bytes' => $size];
    }

    /** @return array{sha: string, entries: list<array{path: string, type: 'file'|'dir', sha: string, size: ?int}>} */
    private function index(): array
    {
        return ['sha' => self::TREE, 'entries' => [
            ['path' => 'app', 'type' => 'dir', 'sha' => self::TREE, 'size' => null],
            ['path' => 'app/Hello.php', 'type' => 'file', 'sha' => self::BLOB, 'size' => 20],
            ['path' => 'README.md', 'type' => 'file', 'sha' => self::BLOB, 'size' => 4],
        ]];
    }
}
