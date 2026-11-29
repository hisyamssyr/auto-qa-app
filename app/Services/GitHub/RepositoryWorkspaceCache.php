<?php

namespace App\Services\GitHub;

use App\Models\Project;
use Exception;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;
use RuntimeException;

final class RepositoryWorkspaceCache
{
    private const REPOSITORY_BYTES = 10_000_000;

    private const CACHE_BYTES = 4_000_000;

    private const TTL_SECONDS = 300;

    private const TREE_ENTRIES = 1000;

    public function __construct(private GitHubAppClient $github) {}

    /** @return array{default_branch: string, can_write_contents: bool, can_write_pull_requests: bool, size_bytes?: ?int} */
    public function permissions(Project $project, string $url): array
    {
        $state = $this->read($project);
        $repository = $this->repository($url);
        $matches = ($state['repository'] ?? null) === $repository;
        if ($matches && isset($state['permissions'])) {
            return $state['permissions'];
        }

        $permissions = $this->github->workspacePermissions($url);
        if ($matches && $state['live']) {
            return $permissions;
        }

        $size = $permissions['size_bytes'] ?? null;
        $branch = $permissions['default_branch'];
        $index = is_int($size) && $size >= 0 && $size < self::REPOSITORY_BYTES && $branch !== ''
            ? $this->optionalIndex($url, $branch)
            : null;
        $next = $this->newState($repository, live: $index === null);
        if ($index !== null) {
            $next['permissions'] = $permissions;
            $next['indexes'] = [$branch => $index];
        }
        $this->update($project, $state, static fn (): array => $next);

        return $permissions;
    }

    /** @return array{items: list<array{name: string, sha: string, protected: bool}>, has_more: bool} */
    public function branches(Project $project, string $url, int $page): array
    {
        return $this->remember($project, $url, 'branches', (string) $page, 3, fn (): array => $this->github->listBranches($url, $page));
    }

    /** @return array{items: list<array{sha: string, message: string, author: string, authored_at: string}>, has_more: bool} */
    public function commits(Project $project, string $url, string $ref, int $page): array
    {
        $key = hash('sha256', $ref.':'.$page);

        return $this->remember($project, $url, 'commits', $key, 3, fn (): array => $this->github->listWorkspaceCommits($url, $ref, $page));
    }

    /** @return array{files: list<array>, truncated: bool} */
    public function pullFiles(Project $project, string $url, int $number): array
    {
        return $this->remember($project, $url, 'pulls', (string) $number, 1, fn (): array => $this->github->listPullRequestFiles($url, $number));
    }

    /** @return array{entries: list<array{path: string, name: string, type: 'file'|'dir', size: ?int}>, truncated: bool} */
    public function tree(Project $project, string $url, string $ref, string $directory = ''): array
    {
        $state = $this->eligibleState($project, $url);
        $index = $this->index($project, $url, $ref, $state);
        if ($index === null || ($directory !== '' && $this->entry($index, $directory, 'dir') === null)) {
            return $this->github->workspaceTree($url, $ref, $directory);
        }

        $prefix = $directory === '' ? '' : $directory.'/';
        $entries = [];
        foreach ($index['entries'] as $entry) {
            if (str_starts_with($entry['path'], $prefix) && ! str_contains($name = substr($entry['path'], strlen($prefix)), '/')) {
                $entries[] = ['path' => $entry['path'], 'name' => $name, 'type' => $entry['type'], 'size' => $entry['size']];
            }
        }
        $truncated = count($entries) > self::TREE_ENTRIES;
        $entries = array_slice($entries, 0, self::TREE_ENTRIES);
        usort($entries, static fn (array $first, array $second): int => strcmp($first['type'], $second['type']) ?: strnatcasecmp($first['name'], $second['name']));

        return ['entries' => $entries, 'truncated' => $truncated];
    }

    /** @return array{items: list<array{path: string, name: string}>, truncated: bool} */
    public function search(Project $project, string $url, string $ref, string $query): array
    {
        $state = $this->eligibleState($project, $url);
        $index = $this->index($project, $url, $ref, $state);

        return $index === null ? $this->github->searchWorkspaceFiles($url, $ref, $query)
            : GitHubAppClient::searchIndexedWorkspace($index['entries'], $query);
    }

    /** @return array{path: string, content: string, sha: string, editable: bool} */
    public function file(Project $project, string $url, string $ref, string $path): array
    {
        $immutable = preg_match('/\A[0-9a-f]{40}\z/i', $ref) === 1;
        $state = $this->eligibleState($project, $url, warm: ! $immutable);
        $index = $immutable
            ? ($state['indexes'][$ref] ?? null) : $this->index($project, $url, $ref, $state);
        $entry = $index === null ? null : $this->entry($index, $path, 'file');
        if (! is_int($entry['size'] ?? null)) {
            if ($immutable && $state !== null) {
                $key = hash('sha256', 'commit:'.strtolower($ref).':'.$path);

                return $this->remember($project, $url, 'files', $key, 12, fn (): array => $this->github->readWorkspaceFile($url, $ref, $path), warm: false);
            }

            return $this->github->readWorkspaceFile($url, $ref, $path);
        }

        $key = hash('sha256', 'blob:'.$entry['sha'].':'.$path);
        if (isset($state['files'][$key])) {
            return $state['files'][$key];
        }
        $file = $this->github->readWorkspaceIndexedFile($url, $ref, $path, $entry['sha'], $entry['size']);
        $this->saveValue($project, $state, 'files', $key, $file, 12);

        return $file;
    }

    public function forget(Project $project, bool $reconsiderSize = true): void
    {
        $repository = $project->repository_url ? $this->repository($project->repository_url) : '';
        $this->update($project, null, function (?array $current) use ($repository, $reconsiderSize): array {
            if (! $reconsiderSize && ($current['repository'] ?? null) === $repository && $current['live']) {
                return $current;
            }

            return $this->newState($repository);
        }, force: true);
    }

    private function remember(Project $project, string $url, string $field, string $key, int $limit, callable $fetch, bool $warm = true): array
    {
        $state = $this->eligibleState($project, $url, $warm);
        if (isset($state[$field][$key])) {
            return $state[$field][$key];
        }
        $value = $fetch();
        if ($state !== null) {
            $this->saveValue($project, $state, $field, $key, $value, $limit);
        }

        return $value;
    }

    private function saveValue(Project $project, array $state, string $field, string $key, array $value, int $limit): void
    {
        $this->update($project, $state, static function (array $current) use ($field, $key, $value, $limit): array {
            $current[$field] = array_slice(array_replace($current[$field] ?? [], [$key => $value]), -$limit, null, true);

            return $current;
        });
    }

    private function index(Project $project, string $url, string $ref, ?array $state): ?array
    {
        if ($state === null) {
            return null;
        }
        if (isset($state['indexes'][$ref])) {
            return $state['indexes'][$ref];
        }

        $index = $this->optionalIndex($url, $ref);
        if ($index === null) {
            $next = $this->newState($state['repository'], live: true);
            $this->update($project, $state, static fn (): array => $next);
        } else {
            $this->saveValue($project, $state, 'indexes', $ref, $index, 2);
        }

        return $index;
    }

    /** @return array{sha: string, entries: list<array{path: string, type: 'file'|'dir', sha: string, size: ?int}>}|null */
    private function optionalIndex(string $url, string $ref): ?array
    {
        try {
            return $this->github->workspaceIndex($url, $ref, self::REPOSITORY_BYTES);
        } catch (RuntimeException|InvalidArgumentException) {
            return null;
        }
    }

    private function entry(array $index, string $path, string $type): ?array
    {
        foreach ($index['entries'] as $entry) {
            if ($entry['path'] === $path && $entry['type'] === $type) {
                return $entry;
            }
        }

        return null;
    }

    private function eligibleState(Project $project, string $url, bool $warm = true): ?array
    {
        $state = $this->read($project);
        $repository = $this->repository($url);
        if (($state['repository'] ?? null) === $repository) {
            if (isset($state['permissions'])) {
                return $state;
            }
            if ($state['live']) {
                return null;
            }
        }

        if (! $warm) {
            return null;
        }

        try {
            $this->permissions($project, $url);
        } catch (RuntimeException|InvalidArgumentException) {
            return null;
        }
        $state = $this->read($project);

        return isset($state['permissions']) && $state['repository'] === $repository ? $state : null;
    }

    private function repository(string $url): string
    {
        return strtolower(RepositoryUrl::parse($url)['full_name']);
    }

    private function key(Project $project): string
    {
        return 'github-workspace:v1:'.$project->user_id.':'.$project->getKey();
    }

    private function cache(): Repository
    {
        return Cache::store('file');
    }

    private function read(Project $project): ?array
    {
        try {
            $encrypted = $this->cache()->get($this->key($project));
            $state = is_string($encrypted) ? json_decode(Crypt::decryptString($encrypted), associative: true, flags: JSON_THROW_ON_ERROR) : null;

            return is_array($state) && $state['expires'] > now()->getTimestamp() ? $state : null;
        } catch (Exception) {
            return null;
        }
    }

    /** @return array{repository: string, generation: string, live: bool, expires: int} */
    private function newState(string $repository, bool $live = false): array
    {
        return ['repository' => $repository, 'generation' => bin2hex(random_bytes(12)), 'live' => $live,
            'expires' => now()->getTimestamp() + self::TTL_SECONDS];
    }

    private function update(Project $project, ?array $observed, callable $change, bool $force = false): void
    {
        try {
            $key = $this->key($project);
            $this->cache()->lock($key.':lock', 10)->block(1, function () use ($project, $observed, $change, $force, $key): void {
                $current = $this->read($project);
                if (! $force && ($current['generation'] ?? null) !== ($observed['generation'] ?? null)) {
                    return;
                }

                $updated = $change($current);
                $payload = json_encode($updated, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
                if (strlen($payload) <= self::CACHE_BYTES) {
                    $this->cache()->put($key, Crypt::encryptString($payload), $updated['expires'] - now()->getTimestamp());
                }
            });
        } catch (Exception) {
            // Workspace reads still work when the optional cache or its lock is unavailable.
        }
    }
}
