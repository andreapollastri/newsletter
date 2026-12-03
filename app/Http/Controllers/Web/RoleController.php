<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Support\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()->can('roles.manage'), 403);

        $members = DB::table('model_has_roles')->selectRaw('role_id, COUNT(*) as total')->groupBy('role_id')->pluck('total', 'role_id');

        return Inertia::render('roles/index', [
            'catalogue' => Permissions::CATALOGUE,
            'roles' => Role::query()->with('permissions:id,name')->orderBy('id')->get()->map(fn (Role $role): array => [
                'id' => $role->id,
                'name' => $role->name,
                'description' => $role->description,
                'system' => Permissions::isSystemRole($role->name),
                'users' => (int) ($members[$role->id] ?? 0),
                'permissions' => $role->permissions->pluck('name')->all(),
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('roles.manage'), 403);

        $data = $this->validated($request);

        $role = Role::create(['name' => $data['name'], 'description' => $data['description'] ?? null, 'guard_name' => Permissions::GUARD]);
        $role->syncPermissions($data['permissions']);

        Audit::action('roles.created', $role, ['permissions' => $data['permissions']]);

        return back()->with('success', __('Role created.'));
    }

    public function update(Request $request, Role $role): RedirectResponse
    {
        abort_unless($request->user()->can('roles.manage'), 403);

        if (Permissions::isSystemRole($role->name)) {
            return back()->with('error', __('System roles cannot be changed. Create a custom role instead.'));
        }

        $data = $this->validated($request, $role);
        $before = $role->permissions->pluck('name')->all();

        $role->update(['name' => $data['name'], 'description' => $data['description'] ?? null]);
        $role->syncPermissions($data['permissions']);

        Audit::action('roles.updated', $role, [
            'added' => array_values(array_diff($data['permissions'], $before)),
            'removed' => array_values(array_diff($before, $data['permissions'])),
        ]);

        return back()->with('success', __('Role saved.'));
    }

    public function destroy(Request $request, Role $role): RedirectResponse
    {
        abort_unless($request->user()->can('roles.manage'), 403);

        if (Permissions::isSystemRole($role->name)) {
            return back()->with('error', __('System roles cannot be deleted.'));
        }

        if (DB::table('model_has_roles')->where('role_id', $role->id)->exists()) {
            return back()->with('error', __('This role is still assigned to someone.'));
        }

        Audit::action('roles.deleted', null, ['name' => $role->name]);

        $role->delete();

        return back()->with('success', __('Role deleted.'));
    }

    /**
     * @return array{name: string, description?: ?string, permissions: list<string>}
     */
    private function validated(Request $request, ?Role $role = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('roles', 'name')->ignore($role), Rule::notIn($role === null ? Permissions::systemRoles() : [])],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['array'],
            'permissions.*' => ['string', Rule::in(Permissions::all())],
        ]);

        $data['permissions'] = array_values(array_unique($data['permissions'] ?? []));

        return $data;
    }
}
