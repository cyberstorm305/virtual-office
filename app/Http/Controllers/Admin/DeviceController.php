<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;

class DeviceController extends Controller
{
    public function destroy(Device $device)
    {
        $device->delete();

        return redirect()->route('admin.people')->with('status', 'Revoked '.$device->name.'.');
    }
}
