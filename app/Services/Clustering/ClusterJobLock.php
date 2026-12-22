<?php

namespace App\Services\Clustering;

use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Connection-scoped mutex shared by manual and scheduled public writers. */
final class ClusterJobLock
{
    public static function run(int $waitSeconds, Closure $job): bool
    {
        $db = DB::connection();
        $key = 'olm:clusters:'.sha1($db->getDatabaseName());
        $lock = $db->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$key, $waitSeconds], false);
        if ($lock->acquired === null) {
            throw new RuntimeException('Could not acquire the public clustering lock.');
        }
        if (! $lock->acquired) {
            return false;
        }

        try {
            $job();

            return true;
        } finally {
            $db->selectOne('SELECT RELEASE_LOCK(?)', [$key], false);
        }
    }
}
