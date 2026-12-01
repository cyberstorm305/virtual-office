<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\PairingCode;
use App\Support\PairingCodes;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PairController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'device_name' => ['required', 'string', 'max:100'],
        ]);

        $code = PairingCodes::normalise($data['code']);
        abort_if($code === null, 422, "That code isn't valid. Check it on the Connect page.");

        $result = DB::transaction(function () use ($code, $data) {
            // No one is signed in yet: the code itself says which workspace this Mac joins.
            $workspace = app(CurrentWorkspace::class);
            $pairing = $workspace->acrossAll(
                fn () => PairingCode::where('code_hash', PairingCodes::hash($code))->lockForUpdate()->first(),
            );

            abort_if($pairing === null, 422, "That code isn't valid. Check it on the Connect page.");
            abort_if($pairing->used_at !== null, 422, 'That code has already been used. Make a new one on the Connect page.');
            abort_if($pairing->expires_at->isPast(), 422, 'That code has expired. Make a new one on the Connect page.');

            $workspace->set($pairing->workspace_id);
            $pairing->forceFill(['used_at' => now()])->save();

            // Re-installing on the same Mac replaces its device: tokens and agents go with the old one.
            Device::where('user_id', $pairing->user_id)->where('name', $data['device_name'])->get()
                ->each(fn (Device $old) => $old->delete());

            $device = new Device(['name' => $data['device_name']]);
            $device->user_id = $pairing->user_id;
            $device->save();

            return [$device->createToken('helper', ['report'])->plainTextToken, $device->id];
        });

        return response()->json(['token' => $result[0], 'device_id' => $result[1]], 201);
    }
}
