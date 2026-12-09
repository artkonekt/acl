<?php

declare(strict_types=1);

namespace Konekt\Acl\Test;

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Konekt\Acl\Exceptions\PermissionAlreadyExists;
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

    #[Test] public function permissions_can_be_found_by_name_and_guard()
    {
        $this->assertEquals('edit-articles', Permission::findByName('edit-articles')->name);
        $this->assertEquals('admin-permission', Permission::findByName('admin-permission', 'admin')->name);
        $this->assertEquals('admin', Permission::findByName('admin-permission', 'admin')->guard_name);

        $this->assertNull(Permission::findByName('admin-permission'));
        $this->assertNull(Permission::findByName('edit-articles', 'admin'));
        $this->assertNull(Permission::findByName('no-such-permission'));
    }

    #[Test] public function newly_created_permissions_can_be_found_by_name()
    {
        $this->assertNull(Permission::findByName('publish-articles'));

        PermissionProxy::create(['name' => 'publish-articles']);

        $this->assertEquals('publish-articles', Permission::findByName('publish-articles')->name);
    }

    #[Test] public function the_name_lookup_is_rebuilt_when_a_long_running_process_starts_a_new_operation()
    {
        $this->assertNotNull(Permission::findByName('edit-articles'));

        Cache::forever(PermissionRegistrar::CACHE_KEY, collect());
        $this->assertNotNull(Permission::findByName('edit-articles'));

        event('Laravel\Octane\Events\RequestReceived');

        $this->assertNull(Permission::findByName('edit-articles'));
    }

    #[Test] public function in_case_of_duplicate_names_the_first_permission_is_found()
    {
        $original = Permission::findByName('edit-news');
        Permission::query()->create(['name' => 'edit-news']); // Bypasses the duplicate check
        $this->registrar->forgetCachedPermissions();

        $this->assertCount(2, $this->registrar->getPermissions()->where('name', 'edit-news'));
        $this->assertEquals($original->id, Permission::findByName('edit-news')->id);
    }

    #[Test] public function a_permission_cannot_be_created_twice_with_the_same_name_and_guard()
    {
        $this->expectException(PermissionAlreadyExists::class);

        PermissionProxy::create(['name' => 'edit-news']);
    }

    #[Test] public function the_same_permission_name_can_be_created_for_another_guard()
    {
        PermissionProxy::create(['name' => 'edit-news', 'guard_name' => 'admin']);

        $this->assertEquals('admin', Permission::findByName('edit-news', 'admin')->guard_name);
        $this->assertEquals('web', Permission::findByName('edit-news')->guard_name);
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
