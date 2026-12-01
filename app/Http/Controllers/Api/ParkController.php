<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use Illuminate\Http\Request;

class ParkController extends Controller
{
    public function park(Request $request, string $agent)
    {
        $found = $this->own($request, $agent);
        $found->update(['parked_state' => $found->state]);

        return response()->noContent();
    }

    public function unpark(Request $request, string $agent)
    {
        $this->own($request, $agent)->update(['parked_state' => null]);

        return response()->noContent();
    }

    /** Only the owner's live agents; everything else is a 404. */
    private function own(Request $request, string $id): Agent
    {
        return Agent::where('user_id', $request->user()->id)->whereNull('gone_at')->findOrFail($id);
    }
}
