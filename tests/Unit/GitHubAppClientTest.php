<?php

namespace Tests\Unit;

use App\Services\GitHub\GitHubAppClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class GitHubAppClientTest extends TestCase
{
    private const REPOSITORY = 'https://github.com/student/demo';

    private const BASE = '1111111111111111111111111111111111111111';

    private const TREE = '2222222222222222222222222222222222222222';

    private const BLOB = '3333333333333333333333333333333333333333';

    private const NEW_TREE = '4444444444444444444444444444444444444444';

    private const COMMIT = '5555555555555555555555555555555555555555';

    private string $keyPath;

    protected function setUp(): void
    {
        parent::setUp();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $this->keyPath = tempnam(sys_get_temp_dir(), 'autoqa-github-key-');
        file_put_contents($this->keyPath, $pem);
        config()->set('github.app_id', '12345');
        config()->set('github.private_key_path', $this->keyPath);
        config()->set('github.installation_id', null);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        if (isset($this->keyPath) && is_file($this->keyPath)) {
            unlink($this->keyPath);
        }
        parent::tearDown();
    }

    public function test_signing_readiness_checks_the_rsa_key_contents_without_contacting_github(): void
    {
        $this->assertTrue(GitHubAppClient::hasSigningKey());

        file_put_contents($this->keyPath, 'Invalid key contents');

        $this->assertFalse(GitHubAppClient::hasSigningKey());
        Http::assertNothingSent();
    }

    public function test_inspects_the_selected_repository_with_a_scoped_token_and_signed_jwt(): void
    {
        $this->fakeApi();

        $result = (new GitHubAppClient)->inspectRepository(self::REPOSITORY);

        $this->assertSame(self::BASE, $result['head_sha']);
        $this->assertSame('main', $result['default_branch']);
        $this->assertSame(42, $result['installation_id']);
        $this->assertTrue($result['can_push']);
        $this->assertArrayNotHasKey('token', $result);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.github.com/app/installations/42/access_tokens'
            && $request['repositories'] === ['demo']
            && ! isset($request['permissions']['actions']));
        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/installation')) {
                return false;
            }
            $jwt = substr($request->header('Authorization')[0], 7);
            [$header, $payload, $signature] = explode('.', $jwt);
            $decode = fn (string $value) => base64_decode(strtr($value, '-_', '+/'));
            $claims = json_decode($decode($payload), true);
            $public = openssl_pkey_get_details(openssl_pkey_get_private(file_get_contents($this->keyPath)))['key'];

            return json_decode($decode($header), true)['alg'] === 'RS256'
                && $claims['iss'] === '12345' && $claims['exp'] > time()
                && openssl_verify($header.'.'.$payload, $decode($signature), $public, OPENSSL_ALGO_SHA256) === 1;
        });
    }

    public function test_read_only_installation_is_reported_without_push_access(): void
    {
        $this->fakeApi(['POST /app/installations/42/access_tokens' => [
            'token' => 'installation-token', 'expires_at' => gmdate('c', time() + 3600),
            'permissions' => ['contents' => 'read', 'pull_requests' => 'read'],
        ]]);

        $this->assertFalse((new GitHubAppClient)->inspectRepository(self::REPOSITORY)['can_push']);
    }

    public function test_app_installation_grants_allow_publication_without_a_generic_repository_push_role(): void
    {
        $this->fakeApi(['GET /repos/student/demo' => ['default_branch' => 'main', 'permissions' => ['push' => false]]]);
        $client = new GitHubAppClient;

        $repository = $client->inspectRepository(self::REPOSITORY);
        $client->assertPublicationAllowed(self::REPOSITORY, 'main', self::BASE);

        $this->assertTrue($repository['can_push']);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && str_ends_with($request->url(), '/git/ref/heads/main'));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), '/git/'));
    }

    #[DataProvider('inactiveRepositoryStates')]
    public function test_archived_or_disabled_repositories_cannot_publish_repairs(string $state): void
    {
        $this->fakeApi(['GET /repos/student/demo' => ['default_branch' => 'main', 'permissions' => ['push' => true], $state => true]]);
        $client = new GitHubAppClient;
        $this->assertFalse($client->inspectRepository(self::REPOSITORY)['can_push']);

        try {
            $client->assertPublicationAllowed(self::REPOSITORY, 'main', self::BASE);
            $this->fail('Expected an inactive repository to be refused before publication.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('archived or disabled', $exception->getMessage());
            Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), '/git/'));
        }
    }

    public static function inactiveRepositoryStates(): array
    {
        return [['archived'], ['disabled']];
    }

    #[DataProvider('publicationPermissions')]
    public function test_publication_rejects_missing_write_permissions_before_any_git_mutation(array $permissions, string $method, string $missingPermission): void
    {
        $this->fakeApi(['POST /app/installations/42/access_tokens' => [
            'token' => 'installation-token', 'expires_at' => gmdate('c', time() + 3600), 'permissions' => $permissions,
        ]]);
        $client = new GitHubAppClient;
        try {
            if ($method === 'preflight') {
                $client->assertPublicationAllowed(self::REPOSITORY, 'main', self::BASE);
            } else {
                $client->commitRepair(self::REPOSITORY, self::BASE, 'agent/fix-demo', ['app/Foo.php' => 'fixed'], 'Fix registration');
            }
            $this->fail('Expected missing publication permission to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($missingPermission, $exception->getMessage());
            Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), '/git/'));
        }
    }

    public static function publicationPermissions(): array
    {
        return [
            'preflight requires contents write' => [['contents' => 'read', 'pull_requests' => 'write'], 'preflight', 'Contents'],
            'preflight requires pull requests write' => [['contents' => 'write', 'pull_requests' => 'read'], 'preflight', 'Pull requests'],
            'commit requires contents write' => [['contents' => 'read', 'pull_requests' => 'write'], 'commit', 'Contents'],
            'commit requires pull requests write' => [['contents' => 'write', 'pull_requests' => 'read'], 'commit', 'Pull requests'],
        ];
    }

    #[DataProvider('invalidPublicationBases')]
    public function test_publication_rejects_a_missing_or_changed_selected_base_before_any_git_mutation(bool $missing, string $message): void
    {
        $this->fakeApi(['GET /repos/student/demo/git/ref/heads/release/demo' => $missing
            ? Http::response([], 404) : ['object' => ['sha' => self::COMMIT]]]);
        try {
            (new GitHubAppClient)->assertPublicationAllowed(self::REPOSITORY, 'release/demo', self::BASE);
            $this->fail('Expected an unverified publication base to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
            Http::assertSent(fn (Request $request) => rawurldecode($request->url()) === 'https://api.github.com/repos/student/demo/git/ref/heads/release/demo');
            Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), '/git/'));
        }
    }

    public static function invalidPublicationBases(): array
    {
        return [
            'missing selected branch' => [true, 'does not exist'],
            'advanced selected branch' => [false, 'no longer matches the verified deployed commit'],
        ];
    }

    public function test_publication_preflight_uses_the_selected_matching_branch(): void
    {
        $this->fakeApi(['GET /repos/student/demo/git/ref/heads/release/demo' => ['object' => ['sha' => self::BASE]]]);

        (new GitHubAppClient)->assertPublicationAllowed(self::REPOSITORY, 'release/demo', self::BASE);

        Http::assertSent(fn (Request $request) => rawurldecode($request->url()) === 'https://api.github.com/repos/student/demo/git/ref/heads/release/demo');
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), '/git/'));
    }

    public function test_missing_credentials_fail_before_any_http_request(): void
    {
        config()->set('github.app_id', '');
        Http::fake();
        try {
            (new GitHubAppClient)->inspectRepository(self::REPOSITORY);
            $this->fail('Expected a missing-configuration error.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('GITHUB_APP_ID', $exception->getMessage());
            Http::assertNothingSent();
        }
    }

    public function test_reads_only_safe_bounded_text_and_skips_missing_or_binary_files(): void
    {
        $this->fakeApi([
            'GET /repos/student/demo/contents/app/Good.php' => ['type' => 'file', 'encoding' => 'base64', 'size' => 5, 'content' => base64_encode('hello')],
            'GET /repos/student/demo/contents/app/Binary.php' => ['type' => 'file', 'encoding' => 'base64', 'size' => 3, 'content' => base64_encode("a\0b")],
            'GET /repos/student/demo/contents/app/Large.php' => ['type' => 'file', 'encoding' => 'base64', 'size' => 1000000, 'content' => ''],
        ]);

        $result = (new GitHubAppClient)->readFiles(self::REPOSITORY, self::BASE, [
            'app/Good.php', 'app/Binary.php', 'app/Large.php', 'app/Missing.php',
            '.env', '../secret', 'app/credentials.json', 'app/private.pem', ['invalid'],
        ]);

        $this->assertSame(['app/Good.php' => 'hello'], $result);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '.env') || str_contains($request->url(), 'credentials') || str_contains($request->url(), '.pem'));
    }

    public function test_commits_a_bounded_repair_to_one_new_branch_with_github_managed_bot_attribution(): void
    {
        $this->fakeApi();
        $client = new GitHubAppClient;
        $client->assertPublicationAllowed(self::REPOSITORY, 'main', self::BASE);

        $result = $client->commitRepair(self::REPOSITORY, self::BASE, 'agent/fix-registration', ['app/Registration.php' => '<?php // fixed'], 'Fix optional phone registration');

        $this->assertSame(['branch' => 'agent/fix-registration', 'sha' => self::COMMIT], $result);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/git/commits')
            && $request['parents'] === [self::BASE]
            && ! isset($request['author']) && ! isset($request['committer']) && ! isset($request['signature']));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/git/refs')
            && $request['ref'] === 'refs/heads/agent/fix-registration' && $request['sha'] === self::COMMIT);
        Http::assertNotSent(fn (Request $request) => in_array($request->method(), ['PATCH', 'PUT', 'DELETE'], true));
    }

    #[DataProvider('unsafeRepairs')]
    public function test_rejects_unsafe_repair_requests_before_github_access(string $branch, array $files): void
    {
        Http::fake();
        try {
            (new GitHubAppClient)->commitRepair(self::REPOSITORY, self::BASE, $branch, $files, 'Fix');
            $this->fail('Expected repair policy rejection.');
        } catch (InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    public static function unsafeRepairs(): array
    {
        return [
            ['main', ['app/Foo.php' => 'text']],
            ['agent/fix-../main', ['app/Foo.php' => 'text']],
            ['agent/fix-demo', ['app/../../.env' => 'text']],
            ['agent/fix-demo', ['.github/workflows/build.yml' => 'text']],
            ['agent/fix-demo', ['config/app.php' => 'text']],
            ['agent/fix-demo', ['app/secrets/key.txt' => 'text']],
            ['agent/fix-demo', ['resources/key.pem' => 'text']],
            ['agent/fix-demo', ['app/Foo.php' => str_repeat('x', 65537)]],
            ['agent/fix-demo', ['app/Foo.php' => "a\0b"]],
            ['agent/fix-demo', array_fill_keys(['app/a', 'app/b', 'app/c', 'app/d', 'app/e', 'app/f'], 'text')],
        ];
    }

    public function test_existing_repair_branch_is_never_overwritten(): void
    {
        $this->fakeApi(['GET /repos/student/demo/git/ref/heads/agent/fix-demo' => ['object' => ['sha' => self::COMMIT]]]);
        try {
            (new GitHubAppClient)->commitRepair(self::REPOSITORY, self::BASE, 'agent/fix-demo', ['app/Foo.php' => 'fixed'], 'Fix');
            $this->fail('Expected the existing branch to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('already exists', $exception->getMessage());
            Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), '/git/'));
        }
    }

    public function test_repair_cannot_traverse_a_repository_symlink(): void
    {
        $this->fakeApi(['GET /repos/student/demo/git/trees/'.self::TREE => ['tree' => [['path' => 'app', 'type' => 'blob', 'mode' => '120000', 'sha' => self::BLOB]]]]);
        try {
            (new GitHubAppClient)->commitRepair(self::REPOSITORY, self::BASE, 'agent/fix-demo', ['app/Foo.php' => 'fixed'], 'Fix');
            $this->fail('Expected symbolic-link traversal to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('symbolic links', $exception->getMessage());
            Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/git/blobs'));
        }
    }

    public function test_source_reads_cannot_follow_symlinks_into_secret_files(): void
    {
        $this->fakeApi([
            'GET /repos/student/demo/git/trees/'.self::BASE => ['tree' => [['path' => 'app', 'type' => 'tree', 'mode' => '040000', 'sha' => self::TREE]]],
            'GET /repos/student/demo/git/trees/'.self::TREE => ['tree' => [['path' => 'Alias.php', 'type' => 'blob', 'mode' => '120000', 'sha' => self::BLOB]]],
        ]);

        $result = (new GitHubAppClient)->readFiles(self::REPOSITORY, self::BASE, ['app/Alias.php']);

        $this->assertSame([], $result);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/contents/'));
    }

    public function test_draft_pr_is_created_once_and_reused_on_retry(): void
    {
        $lookups = 0;
        $pull = ['number' => 7, 'html_url' => 'https://github.com/student/demo/pull/7', 'draft' => true,
            'head' => ['ref' => 'agent/fix-demo'], 'base' => ['ref' => 'main']];
        $this->fakeApi([
            'GET /repos/student/demo/pulls' => function () use (&$lookups, $pull) {
                return $lookups++ === 0 ? [] : [$pull];
            },
            'POST /repos/student/demo/pulls' => $pull,
        ]);
        $client = new GitHubAppClient;

        $first = $client->createDraftPullRequest(self::REPOSITORY, 'agent/fix-demo', 'main', 'Fix registration', 'Verified evidence');
        $second = $client->createDraftPullRequest(self::REPOSITORY, 'agent/fix-demo', 'main', 'Fix registration', 'Verified evidence');

        $this->assertSame($first, $second);
        $this->assertSame(7, $first['number']);
        $creates = Http::recorded(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls'));
        $this->assertCount(1, $creates);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls') && $request['draft'] === true);
    }

    public function test_repository_tree_excludes_secrets_and_symlinks(): void
    {
        $this->fakeApi(['GET /repos/student/demo/git/trees/'.self::BASE => ['truncated' => false, 'tree' => [
            ['path' => 'app/Foo.php', 'type' => 'blob', 'mode' => '100644', 'size' => 20],
            ['path' => '.env', 'type' => 'blob', 'mode' => '100644', 'size' => 20],
            ['path' => 'app/key.pem', 'type' => 'blob', 'mode' => '100644', 'size' => 20],
            ['path' => 'app/link', 'type' => 'blob', 'mode' => '120000', 'size' => 20],
            ['path' => 'vendor/library/Foo.php', 'type' => 'blob', 'mode' => '100644', 'size' => 20],
        ]]]);

        $this->assertSame([['path' => 'app/Foo.php', 'size' => 20]], (new GitHubAppClient)->repositoryTree(self::REPOSITORY, self::BASE));
    }

    public function test_a_truncated_repository_tree_is_explicitly_rejected(): void
    {
        $this->fakeApi(['GET /repos/student/demo/git/trees/'.self::BASE => ['truncated' => true, 'tree' => []]]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('too large');

        (new GitHubAppClient)->repositoryTree(self::REPOSITORY, self::BASE);
    }

    public function test_snapshot_download_does_not_forward_authentication_to_codeload(): void
    {
        $directory = storage_path('app/qa/github-test-'.bin2hex(random_bytes(4)));
        mkdir($directory, 0700, true);
        $destination = $directory.'/source.tar.gz';
        $archive = gzencode('isolated archive fixture');
        $this->fakeApi(['GET /repos/student/demo/tarball/'.self::BASE => Http::response('', 302, ['Location' => 'https://codeload.github.com/student/demo/legacy.tar.gz/'.self::BASE.'?token=signed-download'])]);
        Http::fake(['https://codeload.github.com/*' => Http::response($archive, 200)]);
        try {
            (new GitHubAppClient)->archiveSnapshot(self::REPOSITORY, self::BASE, $destination);
            $this->assertSame($archive, file_get_contents($destination));
            Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://codeload.github.com/') && ! $request->hasHeader('Authorization'));
        } finally {
            if (is_file($destination)) {
                unlink($destination);
            }
            rmdir($directory);
        }
    }

    public function test_snapshot_rejects_a_redirect_to_an_untrusted_host(): void
    {
        $directory = storage_path('app/qa/github-test-'.bin2hex(random_bytes(4)));
        mkdir($directory, 0700, true);
        $this->fakeApi(['GET /repos/student/demo/tarball/'.self::BASE => Http::response('', 302, ['Location' => 'https://evil.example/archive'])]);
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('unsupported snapshot');
            (new GitHubAppClient)->archiveSnapshot(self::REPOSITORY, self::BASE, $directory.'/source.tar.gz');
        } finally {
            rmdir($directory);
        }
    }

    public function test_workspace_browses_nested_directories_and_reads_text_at_an_immutable_ref(): void
    {
        $this->fakeApi($this->workspaceFileFixtures());
        $client = new GitHubAppClient;

        $root = $client->workspaceTree(self::REPOSITORY, self::BASE);
        $folder = $client->workspaceTree(self::REPOSITORY, self::BASE, 'app');
        $file = $client->readWorkspaceFile(self::REPOSITORY, self::BASE, 'app/Form Sample.php');

        $this->assertFalse($root['truncated']);
        $this->assertSame([['path' => 'app', 'name' => 'app', 'type' => 'dir', 'size' => null]], $root['entries']);
        $this->assertSame(['app/Form Sample.php'], array_column($folder['entries'], 'path'));
        $this->assertSame(['path' => 'app/Form Sample.php', 'content' => '<?php echo 1;', 'sha' => self::BLOB, 'editable' => true], $file);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.github.com/repos/student/demo/git/blobs/'.self::BLOB
            && $request->hasHeader('Authorization', 'Bearer installation-token'));
    }

    public function test_workspace_does_not_follow_symlinks_or_request_a_protected_path(): void
    {
        $this->fakeApi($this->workspaceFileFixtures());
        $client = new GitHubAppClient;

        try {
            $client->readWorkspaceFile(self::REPOSITORY, self::BASE, 'app/settings-link');
            $this->fail('Expected a symlink to be refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('regular file', $exception->getMessage());
        }

        try {
            $client->readWorkspaceFile(self::REPOSITORY, self::BASE, '.github/workflows/deploy.yml');
            $this->fail('Expected the protected path to be refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('protected', $exception->getMessage());
        }
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/git/blobs/') || str_contains($request->url(), 'deploy.yml'));
    }

    public function test_workspace_commits_to_a_nonprotected_branch_with_the_reviewed_blob_sha(): void
    {
        $this->fakeApi([
            ...$this->workspaceFileFixtures(),
            'GET /repos/student/demo/branches/release/update-form' => ['commit' => ['sha' => self::BASE], 'protected' => false],
            'PUT /repos/student/demo/contents/app/Form Sample.php' => ['commit' => ['sha' => self::COMMIT], 'content' => ['sha' => self::NEW_TREE]],
        ]);

        $result = (new GitHubAppClient)->commitWorkspaceFile(self::REPOSITORY, 'release/update-form', 'app/Form Sample.php', self::BLOB, '<?php echo 2;', 'Update form');

        $this->assertSame(['branch' => 'release/update-form', 'sha' => self::COMMIT, 'blob_sha' => self::NEW_TREE], $result);
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request->url() === 'https://api.github.com/repos/student/demo/contents/app/Form%20Sample.php'
            && $request['branch'] === 'release/update-form' && $request['sha'] === self::BLOB
            && $request['content'] === base64_encode('<?php echo 2;') && ! isset($request['author']));
    }

    #[DataProvider('workspaceCommitRefusals')]
    public function test_workspace_refuses_unsafe_commits_before_the_write(string $branch, bool $protected, string $blob, string $error): void
    {
        $this->fakeApi([
            ...$this->workspaceFileFixtures(),
            "GET /repos/student/demo/branches/$branch" => ['commit' => ['sha' => self::BASE], 'protected' => $protected],
        ]);

        try {
            (new GitHubAppClient)->commitWorkspaceFile(self::REPOSITORY, $branch, 'app/Form Sample.php', $blob, '<?php echo 2;', 'Update form');
            $this->fail('Expected the unsafe commit to be refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($error, $exception->getMessage());
            Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
        }
    }

    public static function workspaceCommitRefusals(): array
    {
        return [
            'default branch' => ['main', false, self::BLOB, 'non-protected branch'],
            'protected branch' => ['release', true, self::BLOB, 'non-protected branch'],
            'stale opened file' => ['release', false, self::NEW_TREE, 'file changed'],
        ];
    }

    public function test_workspace_lists_branches_and_history_and_creates_a_branch_from_the_selected_source(): void
    {
        $this->fakeApi([
            'GET /repos/student/demo/branches' => Http::response([['name' => 'release/current', 'commit' => ['sha' => self::BASE], 'protected' => true]], 200, ['Link' => '<https://api.github.com/repos/student/demo/branches?page=3>; rel="next"']),
            'GET /repos/student/demo/commits' => [['sha' => self::BASE, 'commit' => ['message' => 'Release', 'author' => ['name' => 'Developer', 'date' => '2026-10-13T10:00:00Z']]]],
            'GET /repos/student/demo/branches/release/current' => ['commit' => ['sha' => self::BASE], 'protected' => true],
        ]);
        $client = new GitHubAppClient;

        $branches = $client->listBranches(self::REPOSITORY, 2);
        $commits = $client->listWorkspaceCommits(self::REPOSITORY, 'release/current');
        $branch = $client->createWorkspaceBranch(self::REPOSITORY, 'release/current', 'review/fix-form');

        $this->assertSame(['items' => [['name' => 'release/current', 'sha' => self::BASE, 'protected' => true]], 'has_more' => true], $branches);
        $this->assertSame(['items' => [['sha' => self::BASE, 'message' => 'Release', 'author' => 'Developer', 'authored_at' => '2026-10-13T10:00:00Z']], 'has_more' => false], $commits);
        $this->assertSame(['name' => 'review/fix-form', 'sha' => self::BASE, 'protected' => false], $branch);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/branches?page=2&per_page=50'));
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/git/refs')
            && $request['ref'] === 'refs/heads/review/fix-form' && $request['sha'] === self::BASE);
    }

    public function test_workspace_presents_pull_request_changes_and_merges_the_exact_reviewed_head(): void
    {
        $patch = "@@ -1 +1 @@\n-old\n+new";
        $pull = $this->workspacePullFixture();
        $this->fakeApi([
            'GET /repos/student/demo' => ['default_branch' => 'main', 'allow_merge_commit' => false, 'allow_squash_merge' => true],
            'GET /repos/student/demo/pulls' => [$pull],
            'GET /repos/student/demo/pulls/42' => $pull,
            'GET /repos/student/demo/pulls/42/files' => [['filename' => 'app/Form.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 1, 'patch' => $patch]],
            'PUT /repos/student/demo/pulls/42/merge' => ['sha' => self::COMMIT, 'merged' => true],
        ]);
        $client = new GitHubAppClient;

        $pulls = $client->listPullRequests(self::REPOSITORY);
        $request = $client->getPullRequest(self::REPOSITORY, 42);
        $diff = $client->listPullRequestFiles(self::REPOSITORY, 42);
        $merge = $client->mergePullRequest(self::REPOSITORY, 42, self::BASE, 'main', self::TREE);

        $this->assertSame('Fix form', $pulls['items'][0]['title']);
        $this->assertSame(self::BASE, $request['head_sha']);
        $this->assertSame(self::TREE, $request['base_sha']);
        $this->assertFalse($diff['truncated']);
        $this->assertSame($patch, $diff['files'][0]['patch']);
        $this->assertSame(['sha' => self::COMMIT, 'merged' => true], $merge);
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/pulls/42/merge')
            && $request['sha'] === self::BASE && $request['merge_method'] === 'squash');
    }

    public function test_workspace_omits_protected_patches_and_cannot_merge_an_incomplete_review(): void
    {
        $this->fakeApi([
            'GET /repos/student/demo/pulls/42' => $this->workspacePullFixture(),
            'GET /repos/student/demo/pulls/42/files' => [[
                'filename' => '.env', 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'patch' => "+EXAMPLE='placeholder'",
            ]],
        ]);
        $client = new GitHubAppClient;

        $diff = $client->listPullRequestFiles(self::REPOSITORY, 42);
        $this->assertTrue($diff['truncated']);
        $this->assertNull($diff['files'][0]['patch']);

        try {
            $client->mergePullRequest(self::REPOSITORY, 42, self::BASE);
            $this->fail('Expected the incomplete review to be refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('full diff is unavailable', $exception->getMessage());
            Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
        }
    }

    public function test_workspace_creates_one_draft_for_the_selected_branches_and_reuses_it_on_retry(): void
    {
        $pull = [...$this->workspacePullFixture(), 'draft' => true, 'head' => ['ref' => 'review/fix-form']];
        $lookups = 0;
        $this->fakeApi([
            'GET /repos/student/demo/pulls' => function () use (&$lookups, $pull): array {
                return $lookups++ === 0 ? [] : [$pull];
            },
            'POST /repos/student/demo/pulls' => $pull,
        ]);
        $client = new GitHubAppClient;

        $draft = $client->createWorkspacePullRequest(self::REPOSITORY, 'review/fix-form', 'main', 'Review form changes');
        $retry = $client->createWorkspacePullRequest(self::REPOSITORY, 'review/fix-form', 'main', 'Review form changes');

        $this->assertSame(['number' => 42, 'html_url' => self::REPOSITORY.'/pull/42'], $draft);
        $this->assertSame($draft, $retry);
        $creation = Http::recorded(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls'));
        $this->assertCount(1, $creation);
        [$request] = $creation->first();
        $this->assertSame('review/fix-form', $request['head']);
        $this->assertSame('main', $request['base']);
        $this->assertTrue($request['draft']);
    }

    public function test_workspace_marks_the_reviewed_draft_ready_without_changing_its_head(): void
    {
        $this->fakeApi([
            'GET /repos/student/demo/pulls/42' => [...$this->workspacePullFixture(), 'draft' => true],
            'POST /graphql' => Http::response(['data' => ['markPullRequestReadyForReview' => ['pullRequest' => [
                'id' => 'PR_example', 'headRefOid' => self::BASE, 'isDraft' => false,
            ]]]]),
        ]);

        (new GitHubAppClient)->markPullRequestReady(self::REPOSITORY, 42, self::BASE);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.github.com/graphql'
            && $request['variables'] === ['id' => 'PR_example'] && $request->hasHeader('Authorization', 'Bearer installation-token'));
    }

    public function test_workspace_refuses_a_changed_pull_request_before_sending_any_mutation(): void
    {
        $this->fakeApi(['GET /repos/student/demo/pulls/42' => $this->workspacePullFixture()]);

        try {
            (new GitHubAppClient)->mergePullRequest(self::REPOSITORY, 42, self::COMMIT);
            $this->fail('Expected the newer pull request head to require a new review.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('pull request changed on GitHub', $exception->getMessage());
            Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
        }
    }

    #[DataProvider('workspaceMergeRefusals')]
    public function test_workspace_refuses_to_merge_an_unreviewed_base_or_an_unknown_mergeability(bool $mergeable, string $branch, string $baseSha, string $error): void
    {
        $this->fakeApi(['GET /repos/student/demo/pulls/42' => [...$this->workspacePullFixture(), 'mergeable' => $mergeable ? true : null]]);

        try {
            (new GitHubAppClient)->mergePullRequest(self::REPOSITORY, 42, self::BASE, $branch, $baseSha);
            $this->fail('Expected merge to require the reviewed base and confirmed mergeability.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($error, $exception->getMessage());
            Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
        }
    }

    public static function workspaceMergeRefusals(): array
    {
        return [
            'retargeted branch' => [true, 'release', self::TREE, 'base changed'],
            'updated base commit' => [true, 'main', self::COMMIT, 'base changed'],
            'mergeability pending' => [false, 'main', self::TREE, 'still checking'],
        ];
    }

    public function test_workspace_refuses_to_merge_if_github_reports_an_explicit_blocker(): void
    {
        $this->fakeApi(['GET /repos/student/demo/pulls/42' => [...$this->workspacePullFixture(), 'mergeable_state' => 'blocked']]);

        try {
            (new GitHubAppClient)->mergePullRequest(self::REPOSITORY, 42, self::BASE);
            $this->fail('An explicitly blocked pull request cannot merge through Auto QA.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('GitHub reports a merge blocker', $exception->getMessage());
            Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
        }
    }

    public function test_pull_request_quality_identifies_required_failed_and_missing_checks_on_the_reviewed_commit(): void
    {
        $this->fakeApi([
            'GET /repos/student/demo/installation' => ['id' => 42, 'permissions' => [
                'contents' => 'write', 'pull_requests' => 'write', 'metadata' => 'read', 'checks' => 'write', 'statuses' => 'write',
            ]],
            'POST /app/installations/42/access_tokens' => [
                'token' => 'installation-token', 'expires_at' => gmdate('c', time() + 3600),
                'permissions' => ['contents' => 'write', 'pull_requests' => 'write', 'checks' => 'read', 'statuses' => 'read'],
            ],
            'POST /graphql' => $this->pullQualityFixture(self::BASE, ['nodes' => [
                ['name' => 'Unit tests', 'status' => 'COMPLETED', 'conclusion' => 'FAILURE', 'isRequired' => true],
                ['name' => 'visual-regression', 'state' => 'SUCCESS', 'isRequired' => false],
            ]]),
            'GET /repos/student/demo/rules/branches/main' => [['type' => 'required_status_checks', 'parameters' => [
                'required_status_checks' => [['context' => 'Unit tests'], ['context' => 'Lint']],
            ]]],
        ]);

        $quality = (new GitHubAppClient)->pullRequestQuality(self::REPOSITORY, 42, self::BASE, 'main');

        $this->assertSame(['review_required'], $quality['blockers']);
        $this->assertSame([
            ['name' => 'Lint', 'state' => 'missing', 'required' => true],
            ['name' => 'Unit tests', 'state' => 'failed', 'required' => true],
            ['name' => 'visual-regression', 'state' => 'passed', 'required' => false],
        ], $quality['checks']);
        $this->assertSame([['author' => 'reviewer', 'state' => 'approved', 'submitted_at' => '2026-11-26T12:00:00Z']], $quality['reviews']);
        $this->assertSame([], $quality['unavailable']);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/access_tokens')
            && $request['repositories'] === ['demo'] && $request['permissions']['checks'] === 'read' && $request['permissions']['statuses'] === 'read');
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/graphql')
            && $request['variables'] === ['owner' => 'student', 'name' => 'demo', 'number' => 42, 'contexts' => true, 'checks' => true, 'statuses' => true]);
    }

    public function test_missing_optional_check_permissions_do_not_mislabel_unavailable_checks_as_failed(): void
    {
        $this->fakeApi([
            'POST /graphql' => $this->pullQualityFixture(self::BASE),
            'GET /repos/student/demo/rules/branches/main' => [['type' => 'required_status_checks', 'parameters' => [
                'required_status_checks' => [['context' => 'Unit tests']],
            ]]],
        ]);

        $quality = (new GitHubAppClient)->pullRequestQuality(self::REPOSITORY, 42, self::BASE, 'main');

        $this->assertSame(['checks', 'statuses'], $quality['unavailable']);
        $this->assertSame([['name' => 'Unit tests', 'state' => 'unavailable', 'required' => true]], $quality['checks']);
    }

    public function test_quality_reports_that_the_reviewed_head_changed(): void
    {
        $this->fakeApi(['POST /graphql' => $this->pullQualityFixture(self::COMMIT)]);

        $this->expectExceptionMessage('pull request changed on GitHub');

        (new GitHubAppClient)->pullRequestQuality(self::REPOSITORY, 42, self::BASE, 'main');
    }

    public function test_inline_review_comments_are_written_on_the_visible_line_of_the_reviewed_head(): void
    {
        $this->fakeApi([
            'GET /repos/student/demo/pulls/42' => $this->workspacePullFixture(),
            'GET /repos/student/demo/pulls/42/files' => [$this->reviewDiffFixture()],
            'POST /repos/student/demo/pulls/42/comments' => $this->reviewCommentFixture(),
            'GET /repos/student/demo/pulls/42/comments' => [$this->reviewCommentFixture(), [...$this->reviewCommentFixture(), 'id' => 73, 'line' => null]],
        ]);
        $client = new GitHubAppClient;

        $comment = $client->createPullRequestComment(self::REPOSITORY, 42, self::BASE, 'app/Form.php', 9, 'RIGHT', 'Use the existing helper.');
        $comments = $client->listPullRequestComments(self::REPOSITORY, 42);

        $this->assertSame($comment, $comments['comments'][0]);
        $this->assertSame(['id' => 72, 'path' => 'app/Form.php', 'line' => 9, 'original_line' => 9, 'side' => 'RIGHT',
            'body' => 'Use the existing helper.', 'author' => 'student-autoqa[bot]', 'created_at' => '2026-11-26T12:00:00Z',
            'commit_sha' => self::BASE, 'outdated' => false], $comment);
        $this->assertTrue($comments['comments'][1]['outdated']);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls/42/comments')
            && $request['commit_id'] === self::BASE && $request['line'] === 9 && $request['side'] === 'RIGHT' && $request['path'] === 'app/Form.php');
    }

    public function test_review_cannot_attach_a_comment_to_the_wrong_side_of_a_diff_line(): void
    {
        $this->fakeApi([
            'GET /repos/student/demo/pulls/42' => $this->workspacePullFixture(),
            'GET /repos/student/demo/pulls/42/files' => [$this->reviewDiffFixture()],
        ]);

        try {
            (new GitHubAppClient)->createPullRequestComment(self::REPOSITORY, 42, self::BASE, 'app/Form.php', 9, 'LEFT', 'Review this line.');
            $this->fail('The context line is a right-side anchor.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('current pull request diff', $exception->getMessage());
            Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/comments'));
        }
    }

    public function test_workspace_file_search_prioritizes_file_names_and_excludes_ineligible_paths(): void
    {
        $this->fakeApi(['GET /repos/student/demo/git/trees/main' => ['truncated' => true, 'tree' => [
            ['path' => 'app/Form.php', 'mode' => '100644'],
            ['path' => 'Form/Controller.php', 'mode' => '100644'],
            ['path' => 'app/FormLink', 'mode' => '120000'],
            ['path' => 'Form/.env', 'mode' => '100644'],
            ['path' => 'different/entry.php', 'mode' => '100644'],
        ]]]);

        $result = (new GitHubAppClient)->searchWorkspaceFiles(self::REPOSITORY, 'main', 'form');

        $this->assertSame(['items' => [['path' => 'app/Form.php', 'name' => 'Form.php'],
            ['path' => 'Form/Controller.php', 'name' => 'Controller.php']], 'truncated' => true], $result);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/git/trees/main?recursive=1'));
    }

    public function test_workspace_index_contains_only_safe_files_and_directories_from_the_recursive_tree(): void
    {
        $this->fakeApi(['GET /repos/student/demo/git/trees/main' => ['sha' => self::TREE, 'truncated' => false, 'tree' => [
            ['path' => 'app', 'mode' => '040000', 'type' => 'tree', 'sha' => self::NEW_TREE],
            ['path' => 'app/Index.php', 'mode' => '100644', 'type' => 'blob', 'sha' => self::BLOB, 'size' => 13],
            ['path' => '.env', 'mode' => '100644', 'type' => 'blob', 'sha' => self::BLOB, 'size' => 43],
            ['path' => 'app/linked.php', 'mode' => '120000', 'type' => 'blob', 'sha' => self::BLOB, 'size' => 7],
            ['path' => 'external', 'mode' => '160000', 'type' => 'commit', 'sha' => self::COMMIT],
        ]]]);

        $result = (new GitHubAppClient)->workspaceIndex(self::REPOSITORY, 'main', 10000000);

        $this->assertSame(['entries' => [
            ['path' => 'app', 'type' => 'dir', 'sha' => self::NEW_TREE, 'size' => null],
            ['path' => 'app/Index.php', 'type' => 'file', 'sha' => self::BLOB, 'size' => 13],
        ], 'sha' => self::TREE], $result);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/git/trees/main?recursive=1'));
    }

    #[DataProvider('workspaceIndexFallbacks')]
    public function test_workspace_index_uses_live_fallback_when_the_tree_cannot_fit_or_be_verified(bool $truncated, array $entry): void
    {
        $this->fakeApi(['GET /repos/student/demo/git/trees/main' => ['sha' => self::TREE, 'truncated' => $truncated, 'tree' => [$entry]]]);

        $result = (new GitHubAppClient)->workspaceIndex(self::REPOSITORY, 'main', 10000000);

        $this->assertNull($result);
    }

    public static function workspaceIndexFallbacks(): array
    {
        $blob = ['path' => 'index.php', 'mode' => '100644', 'type' => 'blob', 'sha' => self::BLOB, 'size' => 13];

        return [
            'truncated recursive tree' => [true, $blob],
            'protected file still counts towards the repository limit' => [false, [...$blob, 'path' => '.env', 'size' => 10000000]],
            'blob size omitted from the provider response' => [false, [...$blob, 'size' => null]],
            'file without a matching parent directory' => [false, [...$blob, 'path' => 'unverified/index.php']],
        ];
    }

    public function test_workspace_index_rejects_an_oversized_response_before_indexing_its_contents(): void
    {
        $this->fakeApi(['GET /repos/student/demo/git/trees/main' => ['sha' => self::TREE, 'truncated' => false, 'tree' => [],
            'padding' => str_repeat('a', 2097152),
        ]]);

        $result = (new GitHubAppClient)->workspaceIndex(self::REPOSITORY, 'main', 10000000);

        $this->assertNull($result);
    }

    public function test_indexed_workspace_search_matches_live_ranking_without_requesting_github(): void
    {
        $result = GitHubAppClient::searchIndexedWorkspace([
            ['path' => 'Form', 'type' => 'dir'],
            ['path' => 'Form/Controller.php', 'type' => 'file'],
            ['path' => 'app/Form.php', 'type' => 'file'],
            ['path' => 'app/User.php', 'type' => 'file'],
        ], 'form');

        $this->assertSame(['items' => [['path' => 'app/Form.php', 'name' => 'Form.php'],
            ['path' => 'Form/Controller.php', 'name' => 'Controller.php']], 'truncated' => false], $result);
    }

    public function test_workspace_permissions_include_githubs_reported_repository_size_in_bytes(): void
    {
        $this->fakeApi(['GET /repos/student/demo' => ['default_branch' => 'main', 'size' => 250]]);

        $permissions = (new GitHubAppClient)->workspacePermissions(self::REPOSITORY);

        $this->assertSame(256000, $permissions['size_bytes']);
    }

    public function test_indexed_file_reads_the_scoped_blob_without_reloading_the_directory_tree(): void
    {
        $this->fakeApi($this->workspaceFileFixtures());

        $file = (new GitHubAppClient)->readWorkspaceIndexedFile(self::REPOSITORY, 'main', 'app/Form Sample.php', self::BLOB, 13);

        $this->assertSame(['path' => 'app/Form Sample.php', 'content' => '<?php echo 1;', 'sha' => self::BLOB, 'editable' => true], $file);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/git/blobs/'.self::BLOB));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/git/trees/'));
    }

    public function test_indexed_file_cannot_use_a_blob_sha_to_read_a_protected_path(): void
    {
        $this->fakeApi($this->workspaceFileFixtures());

        try {
            (new GitHubAppClient)->readWorkspaceIndexedFile(self::REPOSITORY, 'main', '.env', self::BLOB, 13);
            $this->fail('The path is protected by the workspace policy.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('invalid or protected', $exception->getMessage());
            Http::assertNothingSent();
        }
    }

    private function pullQualityFixture(string $head, ?array $contexts = null): array
    {
        return ['data' => ['repository' => ['pullRequest' => [
            'headRefOid' => $head, 'baseRefName' => 'main', 'mergeStateStatus' => 'BLOCKED', 'reviewDecision' => 'REVIEW_REQUIRED',
            'latestReviews' => ['nodes' => [['author' => ['login' => 'reviewer'], 'state' => 'APPROVED', 'submittedAt' => '2026-11-26T12:00:00Z']]],
            'commits' => ['nodes' => [['commit' => ['oid' => $head, 'statusCheckRollup' => $contexts === null ? null : ['contexts' => $contexts]]]]],
        ]]]];
    }

    private function reviewDiffFixture(): array
    {
        return ['filename' => 'app/Form.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 1,
            'patch' => "@@ -8,2 +8,2 @@\n-before\n+after\n context"];
    }

    private function reviewCommentFixture(): array
    {
        return ['id' => 72, 'path' => 'app/Form.php', 'line' => 9, 'original_line' => 9, 'side' => 'RIGHT',
            'body' => 'Use the existing helper.', 'user' => ['login' => 'student-autoqa[bot]'], 'created_at' => '2026-11-26T12:00:00Z', 'commit_id' => self::BASE];
    }

    private function workspaceFileFixtures(): array
    {
        return [
            'GET /repos/student/demo/git/trees/'.self::BASE => ['tree' => [
                ['path' => '.env', 'mode' => '100644', 'type' => 'blob', 'size' => 30, 'sha' => self::BLOB],
                ['path' => 'app', 'mode' => '040000', 'type' => 'tree', 'sha' => self::TREE],
            ]],
            'GET /repos/student/demo/git/trees/'.self::TREE => ['tree' => [
                ['path' => 'Form Sample.php', 'mode' => '100644', 'type' => 'blob', 'size' => 13, 'sha' => self::BLOB],
                ['path' => 'settings-link', 'mode' => '120000', 'type' => 'blob', 'size' => 7, 'sha' => self::BLOB],
            ]],
            'GET /repos/student/demo/git/blobs/'.self::BLOB => ['encoding' => 'base64', 'content' => base64_encode('<?php echo 1;')],
        ];
    }

    private function workspacePullFixture(): array
    {
        return [
            'number' => 42, 'html_url' => self::REPOSITORY.'/pull/42', 'node_id' => 'PR_example', 'title' => 'Fix form',
            'state' => 'open', 'draft' => false, 'mergeable' => true, 'changed_files' => 1,
            'head' => ['sha' => self::BASE, 'ref' => 'agent/fix-form'], 'base' => ['ref' => 'main', 'sha' => self::TREE],
        ];
    }

    private function fakeApi(array $overrides = []): void
    {
        $fixtures = [
            'GET /repos/student/demo/installation' => ['id' => 42, 'permissions' => ['contents' => 'write', 'pull_requests' => 'write', 'metadata' => 'read', 'actions' => 'write']],
            'POST /app/installations/42/access_tokens' => ['token' => 'installation-token', 'expires_at' => gmdate('c', time() + 3600), 'permissions' => ['contents' => 'write', 'pull_requests' => 'write']],
            'GET /repos/student/demo' => ['default_branch' => 'main', 'permissions' => ['push' => true]],
            'GET /repos/student/demo/git/ref/heads/main' => ['object' => ['sha' => self::BASE]],
            'GET /repos/student/demo/git/commits/'.self::BASE => ['tree' => ['sha' => self::TREE]],
            'GET /repos/student/demo/git/trees/'.self::BASE => ['tree' => []],
            'GET /repos/student/demo/git/trees/'.self::TREE => ['tree' => []],
            'POST /repos/student/demo/git/blobs' => ['sha' => self::BLOB],
            'POST /repos/student/demo/git/trees' => ['sha' => self::NEW_TREE],
            'POST /repos/student/demo/git/commits' => ['sha' => self::COMMIT],
            'POST /repos/student/demo/git/refs' => ['object' => ['sha' => self::COMMIT]],
            'GET /app' => ['slug' => 'student-autoqa'],
            'GET /users/student-autoqa[bot]' => ['login' => 'student-autoqa[bot]', 'id' => 987],
        ];
        $fixtures = array_replace($fixtures, $overrides);
        Http::fake(function (Request $request) use ($fixtures) {
            if (parse_url($request->url(), PHP_URL_HOST) !== 'api.github.com') {
                return null;
            }
            $key = $request->method().' '.rawurldecode(parse_url($request->url(), PHP_URL_PATH));
            if (! array_key_exists($key, $fixtures)) {
                return Http::response([], 404);
            }
            $fixture = $fixtures[$key];
            if (is_callable($fixture)) {
                $fixture = $fixture();
            }
            if (is_object($fixture)) {
                return $fixture;
            }

            return Http::response($fixture, $request->method() === 'POST' ? 201 : 200);
        });
    }
}
