<?php

declare(strict_types=1);

namespace Modules\Organizations\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Project;
use Modules\Organizations\Events\ProjectDeleting;
use Modules\Organizations\Events\ProjectRenamed;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Projects group an organization's resources (CloudStack projects, docs/CUSTOMER_PLAN.md §7). Every organization keeps
 * one default project; others can be added, renamed, given an icon, and deleted once empty.
 */
final class Projects
{
    /** Resource tables that belong to projects, with the statuses that no longer count (gone). */
    public const array RESOURCES = ['machines' => ['destroyed', 'failed'], 'volumes' => ['deleted', 'failed'], 'networks' => ['deleted']];

    public function defaultFor(Organization $organization, ?string $createdBy = null): Project
    {
        return Project::query()->where('organization_id', $organization->id)->where('is_default', true)->first()
            ?? Project::query()->create(['organization_id' => $organization->id, 'name' => 'Default', 'is_default' => true, 'created_by' => $createdBy]);
    }

    /**
     * The project a new resource goes into: the one asked for (it must be the organization's), else the member's
     * current one, else the default.
     */
    public function resolve(Organization $organization, ?string $projectId, ?Member $member = null): Project
    {
        // A member limited to some projects works only in those (docs/OPEN_ITEMS.md #7c).
        $allowed = $member?->projectIds();
        if ($allowed !== null) {
            if ($projectId !== null && ! in_array($projectId, $allowed, true)) {
                throw ValidationException::withMessages(['project_id' => 'Choose one of the projects you work in.']);
            }
            $id = $projectId ?? (in_array($member->current_project_id, $allowed, true) ? $member->current_project_id : ($allowed[0] ?? null));

            return Project::query()->where('organization_id', $organization->id)->whereKey($id)->first()
                ?? throw ValidationException::withMessages(['project_id' => 'You are not in any project yet: ask an admin to add you to one.']);
        }
        $id = $projectId ?? $member?->current_project_id;
        if ($id !== null) {
            $project = Project::query()->where('organization_id', $organization->id)->find($id);
            if ($project !== null) {
                return $project;
            }
            if ($projectId !== null) {
                throw ValidationException::withMessages(['project_id' => 'Choose one of your organization\'s projects.']);
            }
        }

        return $this->defaultFor($organization);
    }

    /** @param  array{name: string, description?: string|null, purpose?: string|null, icon?: string, color?: string}  $input */
    public function create(Organization $organization, User $user, array $input): Project
    {
        $this->assertFreeName($organization, $input['name']);

        return Project::query()->create(['organization_id' => $organization->id, 'name' => $input['name'], 'description' => $input['description'] ?? null, 'purpose' => $input['purpose'] ?? null,
            'icon' => $input['icon'] ?? 'folder', 'color' => $input['color'] ?? 'teal', 'created_by' => $user->id]);
    }

    /** @param  array{name?: string, description?: string|null, purpose?: string|null, icon?: string, color?: string}  $input */
    public function update(Project $project, array $input): Project
    {
        if (isset($input['name']) && mb_strtolower($input['name']) !== mb_strtolower($project->name)) {
            $this->assertFreeName($project->organization, $input['name'], $project->id);
        }
        $renamed = isset($input['name']) && $input['name'] !== $project->name;
        $project->fill($input)->save();
        if ($renamed) {
            ProjectRenamed::dispatch($project->id);
        }

        return $project;
    }

    /** Deletes an empty project (not the default one); members working in it move to all projects. */
    public function delete(Project $project): void
    {
        if ($project->is_default) {
            throw new ConflictHttpException('The default project stays. Rename it if you like.');
        }
        $left = array_sum($this->counts($project));
        if ($left > 0) {
            throw new ConflictHttpException("The project still has {$left} ".($left === 1 ? 'resource' : 'resources').'. Destroy or delete them first.');
        }
        if ($project->icon_path !== null) {
            Storage::disk('public')->delete($project->icon_path);
        }
        ProjectDeleting::dispatch($project->id);
        // Kept (soft-deleted) for the records of what it held; what used to go with it still goes.
        DB::transaction(function () use ($project): void {
            DB::table('organization_members')->where('current_project_id', $project->id)->update(['current_project_id' => null]);
            foreach (['member_projects', 'project_quotas', 'ssh_keys', 'cloud_projects'] as $table) {
                DB::table($table)->where('project_id', $project->id)->delete();
            }
            $project->delete();
        });
    }

    /**
     * Live resources in a project, by kind.
     *
     * @return array{machines: int, volumes: int, networks: int}
     */
    public function counts(Project $project): array
    {
        // shortcut: reads the other modules' tables directly; move behind a contract if they ever leave this database.
        $counts = [];
        foreach (self::RESOURCES as $table => $gone) {
            $counts[$table] = DB::table($table)->where('project_id', $project->id)->whereNotIn('status', $gone)->count();
        }

        /** @var array{machines: int, volumes: int, networks: int} $counts */
        return $counts;
    }

    private function assertFreeName(Organization $organization, string $name, ?string $except = null): void
    {
        $taken = Project::query()->where('organization_id', $organization->id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => 'You already have a project with this name.']);
        }
    }
}
