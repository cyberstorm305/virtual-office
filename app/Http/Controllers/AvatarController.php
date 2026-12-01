<?php

namespace App\Http\Controllers;

use App\Support\AvatarLook;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AvatarController extends Controller
{
    public function show(Request $request)
    {
        return view('settings.avatar', [
            'look' => AvatarLook::forFeed($request->user()->avatar) ?? AvatarLook::DEFAULT,
            'enums' => AvatarLook::ENUMS,
        ]);
    }

    public function update(Request $request)
    {
        abort_unless($request->isJson(), 415);

        $data = $request->json()->all();
        if ($data === [] || array_is_list($data) || array_intersect(array_keys($data), [...array_keys(AvatarLook::ENUMS), ...AvatarLook::BOOLS]) === []) {
            throw ValidationException::withMessages(['avatar' => 'Send a JSON object with at least one avatar field.']);
        }

        try {
            $look = AvatarLook::validate($data);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['avatar' => $e->getMessage()]);
        }

        $request->user()->forceFill(['avatar' => $look])->save();

        return response()->json(['avatar' => $look]);
    }
}
