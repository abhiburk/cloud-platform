<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Application;

use Closure;

use function Illuminate\Support\defer;

/**
 * Cloud work run after the response (Laravel's defer): a new organization's cloud account and project, then the
 * resource, can take minutes (QA CloudStack: over 30 s for an account). The request's own time limit would cut it off
 * half done, so the work gets its own limit and finishes even when the browser has gone.
 */
final class Background
{
    public const int SECONDS = 600;

    public static function run(Closure $work): void
    {
        defer(static function () use ($work): void {
            ignore_user_abort(true);
            set_time_limit(self::SECONDS);
            $work();
        });
    }
}
