<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Support\SalesCustomerAssignments;

trait AssignsSalesCustomers
{
    /** Exercise the real assignment policy and both indexes without switching the signed-in actor. */
    private function assignSalesCustomer(User $seller, string $customerId): void
    {
        $admin = User::firstOrCreate(['id' => 'fixture-assignment-admin'], [
            'username' => 'fixture-assignment-admin', 'name' => 'Assignment admin', 'role_id' => 'role_admin',
            'department' => 'الإدارة', 'password' => 'Fixture-only12!', 'active' => true, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => [],
        ]);
        $rows = SalesCustomerAssignments::listing($admin)['assignments'];
        $current = array_column($rows, null, 'customerId')[$customerId] ?? [];
        SalesCustomerAssignments::save($admin, [
            'customerId' => $customerId, 'version' => $current['version'] ?? 0,
            'employeeIds' => [...($current['employeeIds'] ?? []), $seller->employee_id],
        ]);
    }
}
