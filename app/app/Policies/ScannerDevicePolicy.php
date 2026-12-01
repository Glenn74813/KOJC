<?php

namespace App\Policies;

use App\Models\ScannerDevice;
use App\Models\User;

class ScannerDevicePolicy
{
    public function view(User $user, ScannerDevice $device): bool
    {
        return $user->can('devices.view');
    }

    public function update(User $user, ScannerDevice $device): bool
    {
        return $user->can('devices.manage');
    }
}
