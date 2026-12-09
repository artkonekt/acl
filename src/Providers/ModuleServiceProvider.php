<?php

declare(strict_types=1);

namespace Konekt\Acl\Providers;

use Illuminate\Queue\Events\JobProcessing;
use Illuminate\View\Compilers\BladeCompiler;
use Konekt\Acl\Commands\ClearCache;
use Konekt\Acl\Commands\CreatePermission;
use Konekt\Acl\Commands\CreateRole;
use Konekt\Acl\Models\Permission;
use Konekt\Acl\Models\Role;
use Konekt\Acl\PermissionRegistrar;
use Konekt\Concord\BaseModuleServiceProvider;

class ModuleServiceProvider extends BaseModuleServiceProvider
{
    /**
     * Events that mark the beginning of a new operation in a long-running process.
     * The in-memory permissions must be reloaded from the cache store, since another
     * process may have changed them. Strings are used to avoid hard dependencies.
     */
    protected const OPERATION_START_EVENTS = [
        'Laravel\\Octane\\Events\\RequestReceived',
        'Laravel\\Octane\\Events\\TaskReceived',
        'Laravel\\Octane\\Events\\TickReceived',
        JobProcessing::class,
    ];

    protected $models = [
        Permission::class,
        Role::class
    ];

    protected PermissionRegistrar $permissionLoader;

    public function boot(): void
    {
        parent::boot();

        if ($this->app->runningInConsole()) {
            $this->commands([
                CreateRole::class,
                CreatePermission::class,
                ClearCache::class
            ]);
        }

        $this->permissionLoader = $this->app->make(PermissionRegistrar::class);

        $this->permissionLoader->registerPermissions();

        $this->app['events']->listen(self::OPERATION_START_EVENTS, function () {
            $this->app->make(PermissionRegistrar::class)->forgetLoadedPermissions();
        });
    }

    public function register(): void
    {
        parent::register();

        $this->app->singleton(PermissionRegistrar::class);

        $this->registerBladeExtensions();
    }

    protected function registerBladeExtensions()
    {
        $this->app->afterResolving('blade.compiler', function (BladeCompiler $bladeCompiler) {
            $bladeCompiler->directive('role', function ($arguments) {
                [$role, $guard] = explode(',', $arguments . ',');

                return "<?php if(auth({$guard})->check() && auth({$guard})->user()->hasRole({$role})): ?>";
            });
            $bladeCompiler->directive('endrole', function () {
                return '<?php endif; ?>';
            });

            $bladeCompiler->directive('hasrole', function ($arguments) {
                [$role, $guard] = explode(',', $arguments . ',');

                return "<?php if(auth({$guard})->check() && auth({$guard})->user()->hasRole({$role})): ?>";
            });
            $bladeCompiler->directive('endhasrole', function () {
                return '<?php endif; ?>';
            });

            $bladeCompiler->directive('hasanyrole', function ($arguments) {
                [$roles, $guard] = explode(',', $arguments . ',');

                return "<?php if(auth({$guard})->check() && auth({$guard})->user()->hasAnyRole({$roles})): ?>";
            });
            $bladeCompiler->directive('endhasanyrole', function () {
                return '<?php endif; ?>';
            });

            $bladeCompiler->directive('hasallroles', function ($arguments) {
                [$roles, $guard] = explode(',', $arguments . ',');

                return "<?php if(auth({$guard})->check() && auth({$guard})->user()->hasAllRoles({$roles})): ?>";
            });
            $bladeCompiler->directive('endhasallroles', function () {
                return '<?php endif; ?>';
            });
        });
    }
}
