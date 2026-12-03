<?php

namespace Tests\Feature\Cases;

use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;

trait CreatesOpenServiceCase
{
    protected function seedDeskRoles(): void
    {
        $this->seed(RolePermissionSeeder::class);
    }

    protected function systemUser(): User
    {
        $user = User::factory()->create([
            'email' => 'superadmin@radium.local',
            'name' => 'System',
        ]);
        $user->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        return $user;
    }

    protected function staff(string $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $orderOverrides
     * @param  array<string, mixed>  $incidentOverrides
     * @return array{0: Order, 1: Incident}
     */
    protected function openCase(User $creator, array $orderOverrides = [], array $incidentOverrides = []): array
    {
        $businessId = $orderOverrides['order_id'] ?? ('RD'.random_int(100000, 999999));
        unset($orderOverrides['order_id']);

        $order = Order::query()->create([
            'order_id' => $businessId,
            'serial_number' => '6123456',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'transaction_id' => 'TXN-'.$businessId,
            'status' => 'active',
            'created_by' => $creator->id,
            ...$orderOverrides,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Call,
            'title' => 'Service case',
            'description' => 'Service case.',
            'status' => IncidentStatus::Open,
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
            ...$incidentOverrides,
        ]);

        return [$order, $incident->fresh()];
    }
}
