<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProjectRequest;
use App\Models\Project;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use TenantBase\Tenancy\Exceptions\PlanLimitExceeded;
use TenantBase\Tenancy\UsageMeter;

class ProjectController extends Controller
{
    public function __construct(private readonly UsageMeter $meter) {}

    public function index(): View
    {
        $projects = Project::query()->with('creator')->orderBy('name')->paginate(25);

        return view('projects.index', ['projects' => $projects]);
    }

    public function create(): View
    {
        return view('projects.create');
    }

    public function store(ProjectRequest $request): RedirectResponse
    {
        $project = new Project($request->validated());
        $project->created_by = $request->user()->getAuthIdentifier();

        try {
            // One savepoint around the slot and the row it pays for: a failed
            // insert must give the slot back, because the request itself still
            // commits when it ends in a redirect.
            DB::transaction(function () use ($project): void {
                $this->meter->increment('projects');
                $this->saveUnique($project);
            });
        } catch (PlanLimitExceeded $e) {
            return redirect('/projects')->with('error', $e->getMessage());
        }

        return redirect('/projects')->with('status', 'Project created.');
    }

    public function edit(Project $project): View
    {
        return view('projects.edit', ['project' => $project]);
    }

    public function update(ProjectRequest $request, Project $project): RedirectResponse
    {
        $project->fill($request->validated());
        $this->saveUnique($project);

        return redirect('/projects')->with('status', 'Project updated.');
    }

    public function destroy(Project $project): RedirectResponse
    {
        Gate::authorize('delete', $project);

        DB::transaction(function () use ($project): void {
            // The gauge first, like store() does: a create with the same name
            // takes the counter and then waits on the deleted row, so taking
            // the row first here would leave each request waiting for the other.
            $this->meter->lock('projects');

            // Lock the row before deleting it. Two requests can bind the same
            // project (a double-clicked Delete); the second one waits here and
            // then finds nothing, instead of deleting zero rows and handing the
            // slot back a second time, which would let the workspace exceed
            // its plan.
            $current = Project::query()->whereKey($project->getKey())->lockForUpdate()->first();

            if ($current === null) {
                return;
            }

            $current->delete();
            $this->meter->decrement('projects');
        });

        return redirect('/projects')->with('status', 'Project deleted.');
    }

    /** Two requests can pass validation with the same name; the unique index decides. */
    private function saveUnique(Project $project): void
    {
        try {
            $project->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => 'A project with that name already exists in this workspace.',
            ]);
        }
    }
}
