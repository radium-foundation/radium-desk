<?php

namespace App\Console\Commands;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class ManageWhatsAppAutoRepliesAccessCommand extends Command
{
    protected $signature = 'whatsapp:auto-replies-access
                            {--grant=* : User IDs to grant whatsapp.auto-replies.manage}
                            {--revoke=* : User IDs to revoke whatsapp.auto-replies.manage}';

    protected $description = 'Grant or revoke WhatsApp Q&A auto-reply admin access (Spatie permission)';

    public function handle(): int
    {
        $permissionName = RolePermissionSeeder::PERMISSION_WHATSAPP_AUTO_REPLIES_MANAGE;

        Permission::findOrCreate($permissionName, 'web');

        $superadminRole = Role::findOrCreate(RolePermissionSeeder::ROLE_SUPERADMIN, 'web');
        if (! $superadminRole->hasPermissionTo($permissionName)) {
            $superadminRole->givePermissionTo($permissionName);
            $this->line('Ensured '.$permissionName.' on superadmin role.');
        }

        $grantIds = $this->normalizeUserIds((array) $this->option('grant'));
        $revokeIds = $this->normalizeUserIds((array) $this->option('revoke'));

        foreach ($grantIds as $userId) {
            $user = User::query()->find($userId);
            if ($user === null) {
                $this->warn('Grant skipped: user #'.$userId.' not found.');

                continue;
            }

            if (! $user->hasDirectPermission($permissionName) && ! $user->hasPermissionTo($permissionName)) {
                $user->givePermissionTo($permissionName);
            }

            $this->line('Granted '.$permissionName.' to #'.$user->id.' '.$user->email);
        }

        foreach ($revokeIds as $userId) {
            $user = User::query()->find($userId);
            if ($user === null) {
                $this->warn('Revoke skipped: user #'.$userId.' not found.');

                continue;
            }

            if ($user->hasDirectPermission($permissionName)) {
                $user->revokePermissionTo($permissionName);
                $this->line('Revoked direct '.$permissionName.' from #'.$user->id.' '.$user->email);
            } elseif ($user->hasPermissionTo($permissionName) && $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)) {
                $this->warn('User #'.$userId.' retains access via superadmin role.');
            } elseif ($user->can($permissionName)) {
                $this->warn('User #'.$userId.' still has '.$permissionName.' via a role; revoke the role assignment separately.');
            } else {
                $this->line('User #'.$userId.' did not have direct '.$permissionName.'.');
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return self::SUCCESS;
    }

    /**
     * @param  list<mixed>  $ids
     * @return list<int>
     */
    private function normalizeUserIds(array $ids): array
    {
        $flat = [];
        foreach ($ids as $value) {
            if (is_string($value) && str_contains($value, ',')) {
                foreach (explode(',', $value) as $piece) {
                    $flat[] = $piece;
                }

                continue;
            }

            $flat[] = $value;
        }

        return collect($flat)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }
}