<?php

namespace App\Services;

use App\Models\User;
use App\Services\GitHub\GitHubAccount;
use App\Services\GitHub\RepositoryUrl;
use Exception;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

class RepositoryAccess
{
    private const WORKSPACE_GRANT_SECONDS = 45;

    public function __construct(private GitHubAccount $github) {}

    public function assertAllowed(User $user, string $url): void
    {
        if (! $this->canView($user, $url)) {
            throw new AuthorizationException(__('repository-access.denied'));
        }
    }

    public function canView(User $user, string $url): bool
    {
        return $this->hasGrant($user, $url, 'repository-access.grants')
            || $this->github->repositoryPermissions($user, $url)['read'];
    }

    public function canWrite(User $user, string $url): bool
    {
        return ($this->hasGrant($user, $url, 'repository-access.grants') && $this->hasGrant($user, $url, 'repository-access.write_grants'))
            || $this->github->repositoryPermissions($user, $url)['write'];
    }

    public function assertCanWrite(User $user, string $url): void
    {
        if (! $this->canWrite($user, $url)) {
            throw new AuthorizationException(__('repository-access.write_denied'));
        }
    }

    /** @return array{read: bool, write: bool} */
    public function workspaceGrants(User $user, string $url, bool $refresh = false): array
    {
        $manualRead = $this->hasGrant($user, $url, 'repository-access.grants');
        $manualWrite = $manualRead && $this->hasGrant($user, $url, 'repository-access.write_grants');
        $credentials = $user->getRawOriginal('github_credentials');
        if ($manualWrite || $user->github_id === null || ! is_string($credentials) || ! GitHubAccount::hasOAuthCredentials()) {
            return ['read' => $manualRead, 'write' => $manualWrite];
        }

        try {
            $repository = RepositoryUrl::parse($url)['full_name'];
        } catch (InvalidArgumentException) {
            return ['read' => false, 'write' => false];
        }
        $key = 'repository-workspace-grant:'.$user->getKey().':'.hash('sha256', strtolower($repository));
        $identity = hash('sha256', serialize([$user->github_id, $credentials, config('github.app_id'), config('github.client_id'), config('github.installation_id')]));
        try {
            $cached = $refresh ? null : Cache::get($key);
        } catch (Exception) {
            $cached = null;
        }
        if (($cached['identity'] ?? null) === $identity) {
            return $cached['grants'];
        }

        $github = $this->github->repositoryPermissions($user, $url);
        try {
            if ($github['read']) {
                Cache::put($key, ['identity' => $identity, 'grants' => $github], self::WORKSPACE_GRANT_SECONDS);
            } elseif ($refresh) {
                Cache::forget($key);
            }
        } catch (Exception) {
            // The live decision still applies if the short-lived cache is unavailable.
        }

        return ['read' => $manualRead || $github['read'], 'write' => $github['write']];
    }

    private function hasGrant(User $user, string $url, string $configKey): bool
    {
        $grants = config($configKey, []);
        $repositories = $user->exists && is_array($grants) && ! array_is_list($grants) ? ($grants[$user->getKey()] ?? []) : [];
        if (is_array($repositories) && array_is_list($repositories)) {
            try {
                $requested = strtolower(RepositoryUrl::parse($url)['full_name']);
                foreach ($repositories as $repository) {
                    if (! is_string($repository)) {
                        continue;
                    }
                    try {
                        $allowed = strtolower(RepositoryUrl::parse('https://github.com/'.$repository)['full_name']);
                    } catch (InvalidArgumentException) {
                        continue;
                    }
                    if ($requested === $allowed) {
                        return true;
                    }
                }
            } catch (InvalidArgumentException) {
            }
        }

        return false;
    }
}
