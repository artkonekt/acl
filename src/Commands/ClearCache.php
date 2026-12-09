<?php

declare(strict_types=1);

/**
 * Contains the ClearCache class.
 *
 * @copyright   Copyright (c) 2018 Attila Fulop
 * @author      Attila Fulop
 * @license     MIT
 * @since       2018-11-01
 *
 */

namespace Konekt\Acl\Commands;

use Illuminate\Console\Command;
use Konekt\Acl\PermissionRegistrar;

class ClearCache extends Command
{
    protected $signature = 'acl:cache:clear';

    protected $description = 'Clear the ACL cache';

    public function handle(PermissionRegistrar $registrar)
    {
        $registrar->forgetCachedPermissions();

        $this->info('The ACL cache has been cleared.');
    }
}
