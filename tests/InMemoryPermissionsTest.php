<?php

declare(strict_types=1);

namespace Konekt\Acl\Test;

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Konekt\Acl\Models\Permission;
use Konekt\Acl\Models\PermissionProxy;
use Konekt\Acl\PermissionRegistrar;
use Konekt\Acl\Test\Concerns\InteractsWithAclCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class InMemoryPermissionsTest extends TestCase
{
    use InteractsWithAclCache;

    private int $cacheReads = 0;

    public function setUp(): void
    {
        parent::setUp();

        $this->setUpCacheTest();

        Event::listen([CacheHit::class, CacheMissed::class], function (CacheHit|CacheMissed $event) {
            if (PermissionRegistrar::CACHE_KEY === $event->key) {
                $this->cacheReads++;
            }
        });
    }

    #[Test] public function the_registrar_is_a_singleton()
    {
        $this->assertSame(app(PermissionRegistrar::class), app(PermissionRegistrar::class));
    }

    #[Test] public function the_cache_store_is_only_read_once_when_getting_the_permissions_repeatedly()
    {
        $this->registrar->getPermissions();
        $this->registrar->getPermissions();
        $this->registrar->getPermissions();

        $this->assertEquals(1, $this->cacheReads);
    }

    #[Test] public function permission_checks_only_read_the_cache_store_once()
    {
        $this->testUser->givePermissionTo('edit-articles');
        $this->cacheReads = 0;

        $this->assertTrue($this->testUser->can('edit-articles'));
        $this->assertFalse($this->testUser->can('edit-news'));
        $this->assertTrue($this->testUser->hasPermissionTo('edit-articles'));
        $this->assertNotNull(Permission::findByName('edit-news'));

        $this->assertEquals(1, $this->cacheReads);
    }

    #[Test] public function local_permission_changes_are_reflected_immediately()
    {
        $this->assertCount(3, $this->registrar->getPermissions());

        PermissionProxy::create(['name' => 'publish-articles']);

        $this->assertCount(4, $this->registrar->getPermissions());
        $this->assertNotNull(Permission::findByName('publish-articles'));
    }

    #[Test] public function the_cache_clear_command_drops_the_in_memory_permissions_as_well()
    {
        $this->registrar->getPermissions();

        $this->artisan('acl:cache:clear');
        $this->registrar->getPermissions();

        $this->assertEquals(2, $this->cacheReads);
    }

    #[Test] public function forgetting_the_loaded_permissions_keeps_the_cache_store_intact()
    {
        $this->registrar->getPermissions();
        $this->resetQueryCount();

        $this->registrar->forgetLoadedPermissions();
        $this->registrar->getPermissions();

        $this->assertEquals(2, $this->cacheReads);
        $this->assertQueryCount(0);
    }

    #[Test] #[DataProvider('operationStartEvents')]
    public function the_in_memory_permissions_are_reloaded_when_a_long_running_process_starts_a_new_operation(\Closure $event)
    {
        $this->assertCount(3, $this->registrar->getPermissions());

        // Simulate another process (eg. another Octane worker) having changed the permissions
        Cache::forever(PermissionRegistrar::CACHE_KEY, collect());
        $this->assertCount(3, $this->registrar->getPermissions());

        event($event($this));

        $this->assertCount(0, $this->registrar->getPermissions());
    }

    public static function operationStartEvents(): array
    {
        return [
            'Octane request' => [fn () => 'Laravel\Octane\Events\RequestReceived'],
            'Octane task' => [fn () => 'Laravel\Octane\Events\TaskReceived'],
            'Octane tick' => [fn () => 'Laravel\Octane\Events\TickReceived'],
            'Queue job' => [fn (self $test) => new JobProcessing('sync', $test->createStub(Job::class))],
        ];
    }
}
