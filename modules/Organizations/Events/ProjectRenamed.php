<?php

declare(strict_types=1);

namespace Modules\Organizations\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A project has a new name; clouds that keep a project of their own for it rename theirs. */
final class ProjectRenamed
{
    use Dispatchable;

    public function __construct(public readonly string $projectId) {}
}
