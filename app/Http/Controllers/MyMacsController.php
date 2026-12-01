<?php

namespace App\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\Request;

class MyMacsController extends Controller
{
    public function index(Request $request)
    {
        return view('settings.macs', ['devices' => $request->user()->devices()->orderBy('id')->get()]);
    }

    public function destroy(Request $request, Device $device)
    {
        abort_unless($device->user_id === $request->user()->id, 404);

        $device->delete(); // the deleting hook removes tokens; agents cascade

        return redirect()->route('settings.macs')->with('status', 'Mac revoked.');
    }
}
