<?php

namespace App\Policies;

use App\Models\User;

class ContractSemesterPolicy extends HrRecordPolicy
{
    /**
     * A closed semester is the archive; only a System Admin opens it again.
     */
    public function reopen(User $user): bool
    {
        return $user->isSystemAdmin();
    }

    /**
     * Only an empty semester can go, and only a System Admin removes it.
     */
    public function delete(User $user): bool
    {
        return $user->isSystemAdmin();
    }
}
