<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Listeners;

use Illuminate\Support\Facades\DB;
use Modules\Infrastructure\Application\Background;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Domain\Connection;
use Modules\Organizations\Events\ProjectDeleting;
use Throwable;

/**
 * Deletes the clouds' projects of a deleted (empty) portal project, after the response. Without cleanup: a project
 * still holding something made outside the portal is refused by the cloud and left as it is (only reported).
 */
final readonly class DeleteCloudProjects
{
    public function __construct(private Connections $connections) {}

    public function handle(ProjectDeleting $event): void
    {
        // Read now: the rows go with the portal project.
        $rows = DB::table('cloud_projects')->where('project_id', $event->projectId)->get(['connection_id', 'provider_project_id'])->all();
        Background::run(function () use ($rows): void {
            foreach ($rows as $row) {
                try {
                    $connection = Connection::query()->with('provider')->whereKey((string) $row->connection_id)->firstOrFail();
                    $this->connections->for($connection)->deleteProject((string) $row->provider_project_id);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });
    }
}
