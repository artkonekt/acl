<?php

declare(strict_types=1);

namespace Konekt\Acl;

use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Konekt\Acl\Contracts\Permission as PermissionContract;
use Konekt\Acl\Exceptions\PermissionDoesNotExist;
use Konekt\Acl\Models\PermissionProxy;

class PermissionRegistrar
{
    public const CACHE_KEY = 'konekt.acl.cache';

    /** @var \Illuminate\Contracts\Auth\Access\Gate */
    protected $gate;

    /** @var CacheManager */
    protected $cache;

    /**
     * In-memory copy of the cached permissions, so that the cache store
     * is only hit (and the result unserialized) once per request/job
     */
    protected ?Collection $permissions = null;

    /**
     * The loaded permissions indexed by guard and name, for fast lookups
     *
     * @var array<string, array<string, PermissionContract>>|null
     */
    protected ?array $index = null;

    public function __construct(Gate $gate, CacheManager $cache)
    {
        $this->gate = $gate;
        $this->cache = $cache;
    }

    public function registerPermissions(): bool
    {
        $this->gate->before(function (Authenticatable $user, string $ability) {
            try {
                if (method_exists($user, 'hasPermissionTo')) {
                    return $user->hasPermissionTo($ability) ?: null;
                }
            } catch (PermissionDoesNotExist $e) {
            }
        });

        return true;
    }

    public function forgetCachedPermissions()
    {
        $this->forgetLoadedPermissions();
        $this->cache->forget(static::CACHE_KEY);
    }

    /**
     * Drops the in-memory copy of the permissions, but leaves the cache store intact.
     * Long-running processes (Octane, queue workers) call this before each operation.
     */
    public function forgetLoadedPermissions(): void
    {
        $this->permissions = null;
        $this->index = null;
    }

    public function getPermissions(): Collection
    {
        return $this->permissions ??= $this->cache->remember(static::CACHE_KEY, config('konekt.acl.cache_expiration_time'), function () {
            return PermissionProxy::with('roles')->get();
        });
    }

    public function findPermission(string $name, string $guardName): ?PermissionContract
    {
        if (null === $this->index) {
            $this->index = [];
            foreach ($this->getPermissions() as $permission) {
                // The first one wins, in case of (unlikely) duplicates
                $this->index[$permission->guard_name][$permission->name] ??= $permission;
            }
        }

        return $this->index[$guardName][$name] ?? null;
    }
}
