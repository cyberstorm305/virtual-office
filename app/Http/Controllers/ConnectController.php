<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\PairingCode;
use App\Support\PairingCodes;
use Illuminate\Http\Request;

class ConnectController extends Controller
{
    public function show()
    {
        return view('connect');
    }

    /**
     * The code to show. Only hashes are stored, so the plain code lives in this browser session:
     * a second tab gets the same code back (instead of killing the first tab's) while it is still
     * unused and unexpired. `fresh` ("Make a new code") always issues a new one.
     */
    public function code(Request $request)
    {
        $user = $request->user();
        $kept = $request->session()->get('connect.code');

        $current = ! $request->boolean('fresh') && is_string($kept)
            ? PairingCode::where('user_id', $user->id)
                ->where('code_hash', PairingCodes::hash($kept))
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->first()
            : null;

        if ($current === null) {
            $kept = PairingCodes::generate($user);
            $request->session()->put('connect.code', $kept);
            $current = PairingCode::where('code_hash', PairingCodes::hash($kept))->firstOrFail();
        }

        return response()->json([
            'code' => $kept,
            'expiresIn' => max(0, (int) now()->diffInSeconds($current->expires_at)),
        ]);
    }

    public function status(Request $request)
    {
        $userId = $request->user()->id;
        $issuedAt = PairingCode::where('user_id', $userId)->latest('id')->value('created_at');

        // Connected means a NEW connection: a device created at or after the current code that has reported.
        $connected = $issuedAt !== null
            && Device::where('user_id', $userId)->whereNotNull('last_seen_at')->where('created_at', '>=', $issuedAt)->exists();

        return response()->json(['connected' => $connected]);
    }
}
