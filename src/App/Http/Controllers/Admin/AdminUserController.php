<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Rules\EcuadorianNationalId;
use Domain\Auth\Actions\CreateUserAccountAction;
use Domain\Auth\Actions\UpdateUserAction;
use Domain\Auth\Models\Driver;
use Domain\Auth\Models\Role;
use Domain\Auth\Models\SystemLog;
use Domain\Auth\Models\User;
use Domain\Auth\Support\AdminAccountRules;
use Domain\Auth\Support\RoleCatalog;
use Domain\Workshop\Models\DeliveryReceptionAct;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AdminUserController extends Controller
{
    public function index(Request $request)
    {
        $admin = $request->user();
        if (! $admin || ! $admin->hasPermission('usuarios.gestionar')) {
            return $this->permissionDenied();
        }

        $summary = [
            'total' => User::count(),
            'activos' => User::where('is_active', true)->count(),
        ];

        $query = User::with(['role', 'roles'])->orderBy('last_name')->orderBy('id');

        // Cada palabra debe aparecer en nombre, correo o cédula, sin importar tildes ni mayúsculas.
        $plain = fn (string $sql) => "translate(lower({$sql}), 'áéíóúüñ', 'aeiouun')";
        foreach (preg_split('/\s+/', trim((string) $request->query('search')), -1, PREG_SPLIT_NO_EMPTY) as $term) {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $query->where(function ($q) use ($plain, $like) {
                foreach (["concat(first_name, ' ', last_name)", 'email', "coalesce(national_id, '')"] as $field) {
                    $q->orWhereRaw($plain($field).' like '.$plain('?'), [$like]);
                }
            });
        }

        if ($role = $request->query('role')) {
            $query->where(fn ($q) => $q
                ->whereHas('role', fn ($r) => $r->where('name', $role))
                ->orWhereHas('roles', fn ($r) => $r->where('roles.name', $role)));
        }

        if (in_array($status = $request->query('status'), ['activos', 'bloqueados'], true)) {
            $query->where('is_active', $status === 'activos');
        }

        if ($faculty = $request->query('faculty')) {
            $query->where('faculty_institution', $faculty);
        }

        $users = $query->paginate($this->resolvePerPage($request))
            ->through(fn (User $user) => $this->present($user));

        return response()->json($users->toArray() + ['summary' => $summary]);
    }

    public function show(Request $request, $id)
    {
        $admin = $request->user();
        if (! $admin || ! $admin->hasPermission('usuarios.gestionar')) {
            return $this->permissionDenied();
        }

        $user = User::with(['role', 'roles'])->findOrFail($id);

        return response()->json($this->present($user));
    }

    public function store(Request $request, CreateUserAccountAction $createUser)
    {
        $admin = $request->user();
        if (! $admin || ! $admin->hasPermission('usuarios.gestionar')) {
            return $this->permissionDenied();
        }

        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $validated = $request->validate([
            'name' => 'required|string|max:200',
            'email' => 'required|email|max:100|unique:users,email',
            'password' => ['required', 'string', Password::defaults()],
            'roles' => 'required|array|min:1',
            'roles.*' => ['required', 'string', Rule::in(RoleCatalog::knownNames())],
            'national_id' => ['sometimes', 'nullable', 'string', 'size:10', 'unique:users,national_id', new EcuadorianNationalId],
            'faculty_institution' => 'sometimes|nullable|string|max:150',
            'job_title' => 'required|string|max:150',
        ], [
            'email.unique' => 'El correo electrónico ya está registrado.',
            'national_id.unique' => 'La cédula ingresada ya está registrada.',
            'national_id.size' => 'La cédula debe tener exactamente 10 caracteres.',
            'password.min' => 'La contraseña debe tener al menos 12 caracteres, con letras y números.',
        ]);

        $roleNames = RoleCatalog::canonicalizeMany($validated['roles']);

        $assignError = AdminAccountRules::cannotAssignMessage([], $roleNames);
        if ($assignError !== null) {
            return response()->json(['message' => $assignError], 422);
        }

        $user = $createUser->execute($validated, $roleNames);

        SystemLog::create([
            'user_id' => $admin->id,
            'action' => "CREÓ_USUARIO: {$user->first_name} {$user->last_name} ({$user->email})",
            'affected_table' => 'users',
            'record_id' => $user->id,
            'ip_address' => $request->ip(),
        ]);

        return response()->json([
            'message' => 'Usuario creado con éxito.',
            'user' => $this->present($user),
        ], 201);
    }

    public function update(Request $request, $id, UpdateUserAction $updateUser)
    {
        $admin = $request->user();
        if (! $admin || ! $admin->hasPermission('usuarios.gestionar')) {
            return $this->permissionDenied();
        }

        $user = User::with(['role', 'roles'])->findOrFail($id);

        if ($request->has('email')) {
            $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        }
        $request->validate([
            'national_id' => array_merge(['sometimes', 'required', 'string', 'size:10', Rule::unique('users', 'national_id')->ignore($user->id)],
                // Seeded data uses fictitious cédulas: the check digit is enforced only when it changes.
                $request->has('national_id') && $request->input('national_id') !== $user->national_id ? [new EcuadorianNationalId] : []),
            'first_name' => 'sometimes|required|string|max:100',
            'last_name' => 'sometimes|required|string|max:100',
            'email' => ['sometimes', 'required', 'email', 'max:100', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['sometimes', 'nullable', 'string', Password::defaults()],
            'faculty_institution' => 'sometimes|required|string|max:150',
            'job_title' => 'sometimes|required|string|max:150',
            'role_id' => 'sometimes|required|exists:roles,id',
            'roles' => 'sometimes|required|array|min:1',
            'roles.*' => ['required', 'string', Rule::in(RoleCatalog::knownNames())],
            'is_active' => 'sometimes|required|boolean',
        ], [
            'national_id.unique' => 'La cédula ingresada ya está registrada.',
            'email.unique' => 'El correo electrónico ya está registrado.',
            'password.min' => 'La contraseña debe tener al menos 12 caracteres, con letras y números.',
        ]);

        $currentNames = $user->roleNames();
        $currentPrimary = RoleCatalog::canonicalize($user->role?->name);

        if ($request->has('roles')) {
            $nextNames = RoleCatalog::canonicalizeMany($request->input('roles'));
            $primaryName = in_array($currentPrimary, $nextNames, true) ? $currentPrimary : $nextNames[0];
        } elseif ($request->has('role_id')) {
            $primaryName = RoleCatalog::canonicalize(Role::query()->findOrFail((int) $request->input('role_id'))->name);
            $nextNames = RoleCatalog::replacePrimaryRole($currentNames, $currentPrimary, $primaryName);
        } else {
            $nextNames = $currentNames;
            $primaryName = $currentPrimary ?? ($nextNames[0] ?? null);
        }

        $isActive = $request->has('is_active') ? $request->boolean('is_active') : (bool) $user->is_active;

        $assignError = AdminAccountRules::cannotAssignMessage($currentNames, $nextNames);
        if ($assignError !== null) {
            return response()->json(['message' => $assignError], 422);
        }

        $lockoutError = AdminAccountRules::selfLockoutViolation($admin->id, $user->id, $nextNames, $isActive);
        if ($lockoutError !== null) {
            return response()->json(['message' => $lockoutError], 422);
        }

        if ($primaryName === null) {
            return response()->json(['message' => 'El usuario debe conservar al menos un rol.'], 422);
        }

        $attributes = $request->only(['national_id', 'first_name', 'last_name', 'email', 'faculty_institution', 'job_title']);

        if ($request->filled('password')) {
            $attributes['password'] = Hash::make($request->input('password'));
        }

        $primaryRoleId = (int) Role::query()->where('name', $primaryName)->value('id');

        $user = $updateUser->execute($user, $attributes, $primaryRoleId, $isActive, $nextNames);

        SystemLog::create([
            'user_id' => $admin->id,
            'action' => "ACTUALIZÓ_USUARIO: {$user->first_name} {$user->last_name} ({$user->email})",
            'affected_table' => 'users',
            'record_id' => $user->id,
            'ip_address' => $request->ip(),
        ]);

        return response()->json([
            'message' => 'Usuario actualizado con éxito.',
            'user' => $this->present($user),
        ]);
    }

    private function present(User $user): array
    {
        return array_merge($user->toArray(), [
            'name' => trim("{$user->first_name} {$user->last_name}"),
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $admin = $request->user();
        if (! $admin || ! $admin->hasPermission('usuarios.gestionar')) {
            return $this->permissionDenied();
        }

        $user = User::findOrFail($id);

        if ((int) $user->id === (int) $admin->id) {
            return response()->json(['message' => 'No puede eliminar ni desactivar su propia cuenta.'], 422);
        }

        // Check if user has associated records (solicitudes, hojas de ruta, actas, combustible, taller)
        $hasRequests = MobilizationRequest::where('requester_id', $user->id)
            ->orWhere('management_approver_id', $user->id)
            ->orWhere('secretaria_approver_id', $user->id)
            ->exists();

        $driverId = Driver::where('user_id', $user->id)->value('id');
        $hasRouteSheets = RouteSheet::where('transport_chief_id', $user->id)
            ->when($driverId, fn ($query) => $query->orWhere('driver_id', $driverId))
            ->exists();

        $hasActs = DeliveryReceptionAct::where('mechanic_or_guard_id', $user->id)->exists();
        $hasFuelOrders = \Domain\Fuel\Models\FuelOrder::where('transport_chief_id', $user->id)->exists();
        $hasWorkOrders = \Domain\Workshop\Models\WorkshopWorkOrder::where('responsible_mechanic_id', $user->id)
            ->orWhere('supervisor_id', $user->id)
            ->exists();

        if ($hasRequests || $hasRouteSheets || $hasActs || $hasFuelOrders || $hasWorkOrders) {
            // Soft deactivation (is_active = false)
            $user->update(['is_active' => false]);

            SystemLog::create([
                'user_id' => $admin->id,
                'action' => "DESACTIVÓ_USUARIO: {$user->first_name} {$user->last_name} (Desactivado por tener historial de comisiones/firmas)",
                'affected_table' => 'users',
                'record_id' => $user->id,
                'ip_address' => $request->ip(),
            ]);

            return response()->json([
                'message' => 'El usuario tiene solicitudes o viajes asociados. Se ha desactivado en lugar de eliminar.',
                'user' => $user->load('role'),
                'soft_deleted' => true,
            ]);
        }

        // Hard delete: borrado y bitácora juntos, para no perder la traza si algo falla.
        DB::transaction(function () use ($user, $admin, $id, $request) {
            $user->delete();

            SystemLog::create([
                'user_id' => $admin->id,
                'action' => "ELIMINÓ_USUARIO_FISICO: {$user->first_name} {$user->last_name} ({$user->email})",
                'affected_table' => 'users',
                'record_id' => $id,
                'ip_address' => $request->ip(),
            ]);
        });

        return response()->json([
            'message' => 'Usuario eliminado físicamente con éxito.',
            'soft_deleted' => false,
        ]);
    }
}
