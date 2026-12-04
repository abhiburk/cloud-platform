<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Listeners;

use Illuminate\Support\Facades\DB;
use Modules\Infrastructure\Application\Background;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Domain\Connection;
use Modules\Organizations\Events\ProjectRenamed;
use Throwable;

/** Renames the clouds' projects of a renamed portal project, after the response (a cloud's error only gets reported). */
final readonly class RenameCloudProjects
{
    public function __construct(private Connections $connections) {}

    public function handle(ProjectRenamed $event): void
    {
        Background::run(function () use ($event): void {
            $name = (string) DB::table('projects')->where('id', $event->projectId)->value('name');
            foreach (DB::table('cloud_projects')->where('project_id', $event->projectId)->get(['connection_id', 'provider_project_id']) as $row) {
                try {
                    $connection = Connection::query()->with('provider')->whereKey((string) $row->connection_id)->firstOrFail();
                    $this->connections->for($connection)->renameProject($row->provider_project_id, Connections::projectName($name, $event->projectId), $name);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });
    }
}
