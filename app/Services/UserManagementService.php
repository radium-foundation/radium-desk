<?php

namespace App\Services;

use App\Models\User;
use App\Support\UserAccessPermissionCatalog;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class UserManagementService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * @param  array{first_name: string, last_name: string, email: string, password: string, roles: list<string>, is_active: bool, bonvoice_extension?: string|null, permissions?: list<string>}  $data
     */
    public function createUser(array $data, User $actor): User
    {
        $roles = $this->normalizedRoleNamesFromArray($data['roles']);
        $permissions = $this->normalizedPermissionNamesFromArray($data['permissions'] ?? []);
        $this->ensureAssignableRoles($actor, $roles);

        return DB::transaction(function () use ($data, $actor, $roles, $permissions): User {
            $user = User::query()->create([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'email' => $data['email'],
                'password' => $data['password'],
                'is_active' => $data['is_active'],
                'bonvoice_extension' => $data['bonvoice_extension'] ?? null,
                ...$this->dateOfBirthAttributes($data),
            ]);

            $user->syncRoles($roles);
            $user->syncPermissions($permissions);

            $this->auditLogService->log(
                userId: $actor->id,
                event: 'user.created',
                auditable: $user,
                newValues: $this->auditSnapshot($user, $roles, $permissions),
            );

            return $user->fresh(['roles', 'permissions']);
        });
    }

    /**
     * @param  array{first_name: string, last_name: string, email: string, roles: list<string>, is_active: bool, bonvoice_extension?: string|null, permissions?: list<string>}  $data
     */
    public function updateUser(User $user, array $data, User $actor): User
    {
        $roles = $this->normalizedRoleNamesFromArray($data['roles']);
        $permissions = $this->normalizedPermissionNamesFromArray($data['permissions'] ?? []);
        $this->ensureAssignableRoles($actor, $roles);
        $this->ensureSuperadminRoleRetained($user, $roles, $actor);
        $this->ensureActiveSuperadminRetained($user, $data['is_active']);

        return DB::transaction(function () use ($user, $data, $actor, $roles, $permissions): User {
            $oldValues = $this->auditSnapshot(
                $user,
                $this->roleNamesFromUser($user),
                $this->directPermissionNamesFromUser($user),
            );

            $wasActive = $user->is_active;

            $user->update([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'email' => $data['email'],
                'is_active' => $data['is_active'],
                'bonvoice_extension' => $data['bonvoice_extension'] ?? null,
                ...$this->dateOfBirthAttributes($data),
            ]);

            $user->syncRoles($roles);
            $user->syncPermissions($permissions);

            $freshUser = $user->fresh(['roles', 'permissions']);
            $newValues = $this->auditSnapshot(
                $freshUser,
                $this->roleNamesFromUser($freshUser),
                $this->directPermissionNamesFromUser($freshUser),
            );

            if ($oldValues !== $newValues) {
                $this->auditLogService->log(
                    userId: $actor->id,
                    event: 'user.updated',
                    auditable: $freshUser,
                    oldValues: $oldValues,
                    newValues: $newValues,
                );
            }

            if ($wasActive && ! $freshUser->is_active) {
                $this->auditLogService->log(
                    userId: $actor->id,
                    event: 'user.deactivated',
                    auditable: $freshUser,
                    oldValues: ['is_active' => true],
                    newValues: ['is_active' => false],
                );
            } elseif (! $wasActive && $freshUser->is_active) {
                $this->auditLogService->log(
                    userId: $actor->id,
                    event: 'user.activated',
                    auditable: $freshUser,
                    oldValues: ['is_active' => false],
                    newValues: ['is_active' => true],
                );
            }

            return $freshUser;
        });
    }

    public function updateStatus(User $user, bool $isActive, User $actor): User
    {
        if ($user->is_active === $isActive) {
            return $user;
        }

        $this->ensureActiveSuperadminRetained($user, $isActive);

        return DB::transaction(function () use ($user, $isActive, $actor): User {
            $user->update(['is_active' => $isActive]);
            $freshUser = $user->fresh(['roles']);

            $this->auditLogService->log(
                userId: $actor->id,
                event: $isActive ? 'user.activated' : 'user.deactivated',
                auditable: $freshUser,
                oldValues: ['is_active' => ! $isActive],
                newValues: ['is_active' => $isActive],
            );

            return $freshUser;
        });
    }

    public function resetPassword(User $user, string $password, User $actor): User
    {
        return DB::transaction(function () use ($user, $password, $actor): User {
            $user->update(['password' => Hash::make($password)]);
            $freshUser = $user->fresh(['roles']);

            $this->auditLogService->log(
                userId: $actor->id,
                event: 'password.reset',
                auditable: $freshUser,
                newValues: ['password' => '[reset]'],
            );

            return $freshUser;
        });
    }

    public function deleteUser(User $user, User $actor): void
    {
        if ($actor->id === $user->id) {
            throw ValidationException::withMessages([
                'user' => 'You cannot delete your own account.',
            ]);
        }

        $this->ensureSuperadminDeletionAllowed($user);

        DB::transaction(function () use ($user, $actor): void {
            $this->auditLogService->log(
                userId: $actor->id,
                event: 'user.deleted',
                auditable: $user,
                oldValues: $this->auditSnapshot(
                    $user,
                    $this->roleNamesFromUser($user),
                    $this->directPermissionNamesFromUser($user),
                ),
            );

            $user->delete();
        });
    }

    /**
     * @return list<string>
     */
    public function assignableRoles(User $actor): array
    {
        if ($actor->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)) {
            return [
                RolePermissionSeeder::ROLE_AGENT,
                RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST,
                RolePermissionSeeder::ROLE_CUSTOMER_COORDINATOR,
                RolePermissionSeeder::ROLE_ESCALATION_SPECIALIST,
                RolePermissionSeeder::ROLE_HARDWARE_TEAM,
                RolePermissionSeeder::ROLE_EMPLOYEE,
                RolePermissionSeeder::ROLE_ADMIN,
                RolePermissionSeeder::ROLE_OPERATIONS_ADMIN,
                RolePermissionSeeder::ROLE_SUPERADMIN,
            ];
        }

        return [
            RolePermissionSeeder::ROLE_AGENT,
            RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST,
            RolePermissionSeeder::ROLE_CUSTOMER_COORDINATOR,
            RolePermissionSeeder::ROLE_ESCALATION_SPECIALIST,
            RolePermissionSeeder::ROLE_HARDWARE_TEAM,
            RolePermissionSeeder::ROLE_EMPLOYEE,
            RolePermissionSeeder::ROLE_ADMIN,
            RolePermissionSeeder::ROLE_OPERATIONS_ADMIN,
        ];
    }

    /**
     * @param  list<string>  $roles
     */
    private function ensureAssignableRoles(User $actor, array $roles): void
    {
        $assignable = $this->assignableRoles($actor);

        foreach ($roles as $role) {
            if (! in_array($role, $assignable, true)) {
                throw ValidationException::withMessages([
                    'roles' => 'You are not allowed to assign this role.',
                ]);
            }
        }
    }

    /**
     * @param  list<string>  $newRoles
     */
    private function ensureSuperadminRoleRetained(User $target, array $newRoles, User $actor): void
    {
        if (! $target->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)) {
            return;
        }

        if (in_array(RolePermissionSeeder::ROLE_SUPERADMIN, $newRoles, true)) {
            return;
        }

        if ($actor->id === $target->id) {
            throw ValidationException::withMessages([
                'roles' => 'You cannot remove your own superadmin role.',
            ]);
        }

        if ($target->is_active && $this->countActiveSuperadminsExcluding($target->id) === 0) {
            throw ValidationException::withMessages([
                'roles' => 'Cannot remove the last active superadmin.',
            ]);
        }
    }

    private function ensureActiveSuperadminRetained(User $target, bool $willBeActive): void
    {
        if ($willBeActive || ! $target->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN) || ! $target->is_active) {
            return;
        }

        if ($this->countActiveSuperadminsExcluding($target->id) === 0) {
            throw ValidationException::withMessages([
                'is_active' => 'Cannot deactivate the last active superadmin.',
            ]);
        }
    }

    private function ensureSuperadminDeletionAllowed(User $target): void
    {
        if (! $target->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN) || ! $target->is_active) {
            return;
        }

        if ($this->countActiveSuperadminsExcluding($target->id) === 0) {
            throw ValidationException::withMessages([
                'user' => 'Cannot delete the last active superadmin.',
            ]);
        }
    }

    private function countActiveSuperadminsExcluding(?int $userId = null): int
    {
        $query = User::query()
            ->where('is_active', true)
            ->role(RolePermissionSeeder::ROLE_SUPERADMIN);

        if ($userId !== null) {
            $query->where('id', '!=', $userId);
        }

        return $query->count();
    }

    /**
     * @return list<string>
     */
    private function roleNamesFromUser(User $user): array
    {
        return $this->normalizedRoleNamesFromArray(
            $user->roles->pluck('name')->all(),
        );
    }

    /**
     * @param  list<string>  $roles
     * @return list<string>
     */
    private function normalizedRoleNamesFromArray(array $roles): array
    {
        return collect($roles)
            ->filter(fn (mixed $role): bool => is_string($role) && $role !== '')
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return list<array{label: string, permissions: array<string, string>}>
     */
    public function assignablePermissionGroups(): array
    {
        return array_values(app(UserAccessPermissionCatalog::class)->groups());
    }

    /**
     * @return list<string>
     */
    public function assignablePermissionNames(): array
    {
        return app(UserAccessPermissionCatalog::class)->assignablePermissionNames();
    }

    /**
     * @return list<string>
     */
    public function directPermissionNamesFromUser(User $user): array
    {
        return $this->normalizedPermissionNamesFromArray(
            $user->permissions->pluck('name')->all(),
        );
    }

    /**
     * @param  list<string>  $roles
     * @param  list<string>  $permissions
     * @return array<string, mixed>
     */
    private function auditSnapshot(User $user, array $roles, array $permissions = []): array
    {
        return [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'roles' => $roles,
            'permissions' => $permissions,
            'is_active' => $user->is_active,
            'bonvoice_extension' => $user->bonvoice_extension,
            'date_of_birth' => $user->date_of_birth?->toDateString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function dateOfBirthAttributes(array $data): array
    {
        if (! array_key_exists('date_of_birth', $data)) {
            return [];
        }

        $value = $data['date_of_birth'];

        return [
            'date_of_birth' => is_string($value) && trim($value) !== '' ? trim($value) : null,
        ];
    }

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    private function normalizedPermissionNamesFromArray(array $permissions): array
    {
        $assignable = $this->assignablePermissionNames();

        return collect($permissions)
            ->filter(fn (mixed $permission): bool => is_string($permission) && in_array($permission, $assignable, true))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }
}
