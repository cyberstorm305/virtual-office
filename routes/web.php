<?php

use App\Http\Controllers\Admin\DeviceController;
use App\Http\Controllers\Admin\MusicController;
use App\Http\Controllers\Admin\OfficeSettingsController;
use App\Http\Controllers\Admin\PeopleController;
use App\Http\Controllers\Admin\SpotifyController;
use App\Http\Controllers\Api\OfficeController;
use App\Http\Controllers\Api\ParkController;
use App\Http\Controllers\AvatarController;
use App\Http\Controllers\ConnectController;
use App\Http\Controllers\HelperDownloadController;
use App\Http\Controllers\HistoryController;
use App\Http\Controllers\LeaderboardController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\MusicQrController;
use App\Http\Controllers\MyMacsController;
use App\Http\Controllers\OfficePageController;
use App\Http\Controllers\ProfileController;
use App\Models\User;
use Database\Seeders\DemoOfficeSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

// Signed-in people see their office; visitors are sent to sign in (HomeController).
Route::get('/', HomeController::class)->name('office');
Route::get('/2d', [OfficePageController::class, 'show2d'])->middleware(['auth', '2fa'])->name('office.2d');

Route::middleware(['auth', '2fa'])->group(function () {
    Route::get('/api/v1/office', OfficeController::class)->name('api.office');
    Route::post('/api/v1/agents/{agent}/park', [ParkController::class, 'park'])->whereNumber('agent')->name('api.agents.park');
    Route::post('/api/v1/agents/{agent}/unpark', [ParkController::class, 'unpark'])->whereNumber('agent')->name('api.agents.unpark');
    Route::get('/download/helper.zip', HelperDownloadController::class)->name('download.helper');
    Route::get('/connect', [ConnectController::class, 'show'])->name('connect');
    Route::post('/connect/code', [ConnectController::class, 'code'])->name('connect.code');
    Route::get('/settings/macs', [MyMacsController::class, 'index'])->name('settings.macs');
    Route::delete('/settings/macs/{device}', [MyMacsController::class, 'destroy'])->whereNumber('device')->name('settings.macs.destroy');
    Route::get('/settings/avatar', [AvatarController::class, 'show'])->name('settings.avatar');
    Route::put('/settings/avatar', [AvatarController::class, 'update'])->name('settings.avatar.update');
    Route::get('/settings/profile', [ProfileController::class, 'show'])->name('settings.profile');
    Route::put('/settings/profile', [ProfileController::class, 'update'])->name('settings.profile.update');
    Route::post('/settings/recovery-codes', [ProfileController::class, 'showRecoveryCodes'])->middleware('throttle:6,1')->name('settings.recovery-codes');
    Route::post('/settings/recovery-codes/regenerate', [ProfileController::class, 'regenerateRecoveryCodes'])->middleware('throttle:6,1')->name('settings.recovery-codes.regenerate');
    Route::get('/history', [HistoryController::class, 'show'])->name('history');
    Route::get('/leaderboard', [LeaderboardController::class, 'show'])->name('leaderboard');
    Route::get('/music/qr.svg', MusicQrController::class)->name('music.qr');
    Route::get('/connect/status', [ConnectController::class, 'status'])->name('connect.status');
});

// Local screenshots only: sign in as the DemoOfficeSeeder director. Never registered outside `local`.
if (app()->isLocal()) {
    Route::get('/demo-login', function (Request $request) {
        $user = User::where('email', DemoOfficeSeeder::LOGIN_EMAIL)->firstOrFail();
        Auth::login($user);
        $request->session()->regenerate();
        // Screenshot hints only: ?cam= ?theme= ?spin= ?coffee= (lowercase words) and ?time=HH:MM.
        $query = array_filter($request->only(['cam', 'theme', 'spin', 'coffee']), fn ($v) => is_string($v) && preg_match('/^[a-z]{1,16}$/', $v));
        if (is_string($request->query('time')) && preg_match('/^\d{2}:\d{2}$/', $request->query('time'))) {
            $query['time'] = $request->query('time');
        }

        return redirect()->route('office', $query);
    })->name('demo-login');
}

Route::get('/user/two-factor-setup', function () {
    $user = request()->user();

    if ($user->two_factor_confirmed_at !== null) {
        return redirect()->route('office');
    }

    return view('auth.two-factor-setup', [
        'user' => $user,
        'enabled' => $user->two_factor_secret !== null,
    ]);
})->middleware(['auth', 'verified'])->name('two-factor.setup');

Route::get('/invite/{token}', [InvitationController::class, 'show'])->name('invite.show');
Route::post('/invite/{token}', [InvitationController::class, 'accept'])->middleware('throttle:invite')->name('invite.accept');

Route::prefix('admin')->name('admin.')->middleware(['auth', '2fa', 'admin'])->group(function () {
    Route::get('people', [PeopleController::class, 'index'])->name('people');
    Route::post('invites', [PeopleController::class, 'invite'])->name('invites.store');
    Route::delete('invites/{invitation}', [PeopleController::class, 'cancelInvite'])->name('invites.destroy');
    Route::patch('people/{user}/name', [PeopleController::class, 'rename'])->name('people.rename');
    Route::delete('people/{user}', [PeopleController::class, 'destroy'])->name('people.destroy');
    Route::delete('devices/{device}', [DeviceController::class, 'destroy'])->name('devices.destroy');
    Route::post('people/{user}/reset-link', [PeopleController::class, 'resetLink'])->name('people.reset-link');
    Route::get('music', [MusicController::class, 'show'])->name('music');
    Route::put('music', [MusicController::class, 'update'])->name('music.update');
    Route::delete('music', [MusicController::class, 'destroy'])->name('music.destroy');
    Route::get('music/spotify/connect', [SpotifyController::class, 'connect'])->name('music.spotify.connect');
    Route::get('music/spotify/callback', [SpotifyController::class, 'callback'])->name('music.spotify.callback');
    Route::delete('music/spotify', [SpotifyController::class, 'destroy'])->name('music.spotify.destroy');
    Route::post('people/{user}/reset-2fa', [PeopleController::class, 'resetTwoFactor'])->name('people.reset-2fa');

    // Office settings: name, timezone, teams, admins, ownership.
    Route::get('office', [OfficeSettingsController::class, 'show'])->name('office');
    Route::put('office', [OfficeSettingsController::class, 'update'])->name('office.update');
    Route::post('office/transfer', [OfficeSettingsController::class, 'transfer'])->name('office.transfer');
    Route::post('teams', [OfficeSettingsController::class, 'storeTeam'])->name('teams.store');
    Route::patch('teams/{team}', [OfficeSettingsController::class, 'updateTeam'])->name('teams.update');
    Route::delete('teams/{team}', [OfficeSettingsController::class, 'destroyTeam'])->name('teams.destroy');
    Route::patch('people/{user}/admin', [OfficeSettingsController::class, 'setAdmin'])->name('people.admin');
    Route::patch('people/{user}/team', [OfficeSettingsController::class, 'moveTeam'])->name('people.team');
});
