<?php

use App\Models\Agent;
use App\Models\Company;
use App\Models\User;
use Database\Seeders\DemoOfficeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders the 3D office for a 2FA user with a Mac', function () {
    $me = member();
    pairedDevice($me);

    $this->actingAs($me)->get('/')->assertOk()
        ->assertSee('<script type="importmap">', false)
        ->assertSee('three@0.160.0', false)
        ->assertSee('<script type="module" src="/js/office/main.js?v='.config('office.revision').'"></script>', false)
        ->assertSee('3D office: Leads, Dev floor', false)
        ->assertDontSee('Senior devs')
        ->assertSee('<meta name="csrf-token"', false)
        ->assertDontSee('cdn.jsdelivr.net', false)
        ->assertDontSee('unpkg.com', false);
});

it('still sends people without a Mac to /connect', function () {
    $this->actingAs(member())->get('/')->assertRedirect('/connect');
});

function importMap(string $html): array
{
    expect(preg_match('#<script type="importmap">(.*?)</script>#s', $html, $m))->toBe(1);

    return json_decode($m[1], true, flags: JSON_THROW_ON_ERROR)['imports'];
}

it('versions every office module and three.js file in the import map', function () {
    $me = member();
    pairedDevice($me);
    $rev = config('office.revision');
    expect($rev)->toBeString()->not->toBe('');

    foreach (['/', '/settings/avatar'] as $page) {
        $imports = importMap($this->actingAs($me)->get($page)->assertOk()->getContent());
        $files = glob(public_path('js/office/*.js'));
        expect($files)->not->toBeEmpty();
        foreach ($files as $file) {
            $url = '/js/office/'.basename($file);
            expect($imports[$url] ?? null)->toBe("$url?v=$rev");
        }
        expect($imports['three'])->toBe('/vendor/three/three.module.js?v=0.160.0')
            ->and($imports['three/addons/controls/OrbitControls.js'])->toBe('/vendor/three/addons/controls/OrbitControls.js?v=0.160.0')
            ->and($imports['three/addons/renderers/CSS2DRenderer.js'])->toBe('/vendor/three/addons/renderers/CSS2DRenderer.js?v=0.160.0');
    }
});

it('stamps the office with the deployed REVISION when there is one', function () {
    $file = base_path('REVISION');
    expect(file_exists($file))->toBeFalse();
    file_put_contents($file, "abc1234\n");
    try {
        $config = require config_path('office.php');
    } finally {
        unlink($file);
    }
    expect($config['revision'])->toBe('abc1234')
        ->and((require config_path('office.php'))['revision'])->toMatch('/^[0-9a-f]{10}$/');
});

it('serves the vendored three.js r160 files unmodified', function () {
    $source = file_get_contents(base_path('helper/local/vendor/three/SOURCE.txt'));
    foreach (['three.module.js', 'addons/controls/OrbitControls.js', 'addons/renderers/CSS2DRenderer.js'] as $file) {
        $path = public_path("vendor/three/$file");
        expect(file_exists($path))->toBeTrue()
            ->and($source)->toContain($file."\n")
            ->and($source)->toContain(hash_file('sha256', $path));
    }
});

it('imports three only through the import map', function () {
    $specifiers = [];
    foreach (glob(public_path('js/office/*.js')) as $file) {
        preg_match_all('/from\s+["\']([^"\']+)["\']/', file_get_contents($file), $m);
        $specifiers = array_merge($specifiers, $m[1]);
    }
    foreach (array_unique($specifiers) as $spec) {
        expect($spec)->toMatch('#^(three|three/addons/(controls/OrbitControls|renderers/CSS2DRenderer)\.js|\./[a-z]+\.js)$#');
    }
});

it('seeds no users from the default seeder (no stock test login)', function () {
    $this->seed();
    expect(User::count())->toBe(0);
});

it('does not register /demo-login outside the local environment', function () {
    expect(app()->isLocal())->toBeFalse();
    $this->get('/demo-login')->assertNotFound();
});

it('refuses to seed the demo office outside the local environment', function () {
    expect(fn () => $this->seed(DemoOfficeSeeder::class))->toThrow(RuntimeException::class, 'only runs in the local environment');
    expect(User::count())->toBe(0);
});

it('seeds a demo office with every state, both companies, a lead, a parked agent and a stale Mac', function () {
    app()['env'] = 'local';
    $this->seed(DemoOfficeSeeder::class);

    $people = User::where('email', 'like', '%@example.test')->get();
    expect($people)->toHaveCount(3)
        ->and($people->pluck('company_id')->unique())->toHaveCount(2)
        ->and($people->whereNotNull('avatar'))->toHaveCount(1)
        ->and($people->whereNull('two_factor_confirmed_at'))->toHaveCount(0)
        ->and(Company::where('slug', 'globex')->first()->users)->toHaveCount(1);

    $states = Agent::pluck('state')->unique()->sort()->values()->all();
    expect($states)->toBe(['blocked', 'busy', 'done', 'idle', 'stopped', 'waiting'])
        ->and(Agent::where('subagents', 3)->where('state', 'busy')->count())->toBe(1)
        ->and(Agent::whereNotNull('parked_state')->count())->toBe(1);

    $me = $people->firstWhere('email', 'director@example.test');
    $feed = $this->actingAs($me)->getJson('/api/v1/office')->assertOk()->json();
    expect(collect($feed['people'])->where('online', false))->toHaveCount(1)
        ->and(collect($feed['agents'])->where('offline', true)->count())->toBeGreaterThan(0)
        ->and(collect($feed['agents'])->where('mine', true)->count())->toBeGreaterThan(0)
        ->and(collect($feed['doneToday'])->pluck('name')->all())->toBe(['<img src=x onerror=alert(1)>', 'migrate-db', 'invoice-pdf-fonts'])
        ->and(collect($feed['agents'])->firstWhere('name', 'fix-login-redirect')['stateSince'])->toBeLessThan(now()->subMinutes(20)->getTimestampMs())
        ->and(collect($feed['agents'])->firstWhere('name', 'pdf-export')['startedAt'])->toBeLessThan(now()->subHours(3)->getTimestampMs());

    // Running it twice does not duplicate the demo.
    $this->seed(DemoOfficeSeeder::class);
    expect(User::where('email', 'like', '%@example.test')->count())->toBe(3);
});

it('gives the avatar page a 3D preview built from the office modules, keeping the SVG fallback', function () {
    $this->actingAs(member())->get('/settings/avatar')->assertOk()
        ->assertSee('<script type="importmap">', false)
        ->assertSee('<script type="module" src="/js/office/preview.js?v='.config('office.revision').'"></script>', false)
        ->assertSee('id="preview3d"', false)
        ->assertSee('id="preview"', false)
        ->assertSee("dispatchEvent(new CustomEvent('avatar:change'", false);
    expect(file_get_contents(public_path('js/office/preview.js')))->toContain("from './dev.js'");
});

it('has the whiteboard list and the sound toggle on the office page', function () {
    $me = member();
    pairedDevice($me);
    $this->actingAs($me)->get('/')->assertOk()
        ->assertSee('id="mute"', false)
        ->assertSee('id="board-dlg"', false)
        ->assertSee('Done today ✓');
});

it('serves the 2D view behind auth and 2FA', function () {
    $this->get('/2d')->assertRedirect('/login');

    $nofa = User::factory()->create();
    $this->actingAs($nofa)->get('/2d')->assertRedirect();
});

it('sends people without a Mac from /2d to /connect unless they chose to look around', function () {
    $me = member();
    $this->actingAs($me)->get('/2d')->assertRedirect('/connect');
    $this->actingAs($me)->get('/2d?look=1')->assertOk();
    $this->actingAs($me)->get('/2d')->assertOk();   // the choice sticks for the session
});

it('renders the 2D page with the versioned import map, module and both nav links', function () {
    $me = member();
    pairedDevice($me);

    $html = $this->actingAs($me)->get('/2d')->assertOk()
        ->assertSee('<script type="importmap">', false)
        ->assertSee('<script type="module" src="/js/office/office-2d.js?v='.config('office.revision').'"></script>', false)
        ->assertSee('href="'.route('office').'"', false)
        ->assertSee('3D view')
        ->assertSee('Done today')
        ->assertSee('id="dlg"', false)
        ->assertDontSee('/vendor/three/three.module.js"', false)
        ->getContent();
    expect(importMap($html)['/js/office/office-2d.js'])->toBe('/js/office/office-2d.js?v='.config('office.revision'));

    $this->actingAs($me)->get('/')->assertOk()->assertSee('href="'.route('office.2d').'"', false)->assertSee('2D view');
});

it('remembers "just look around" on the person, so a new session is not sent to /connect again', function () {
    $me = member();
    $this->actingAs($me)->get('/?look=1')->assertOk();
    expect($me->fresh()->office_look_at)->not->toBeNull();

    $this->flushSession();   // a new sign-in, a new session
    $this->actingAs($me->fresh())->get('/')->assertOk();
    $this->actingAs($me->fresh())->get('/2d')->assertOk();
});

it('points the Office nav link past /connect for someone with no Mac who has not chosen yet', function () {
    $me = member();
    $html = $this->actingAs($me)->get('/settings/profile')->assertOk()->getContent();
    expect($html)->toContain('href="'.route('office', ['look' => 1]).'"');

    $this->actingAs($me)->get(route('office', ['look' => 1]))->assertOk();

    // Someone with a Mac gets the plain link.
    $other = member();
    pairedDevice($other);
    $this->flushSession();
    expect($this->actingAs($other)->get('/settings/profile')->getContent())
        ->toContain('href="'.route('office').'"')->not->toContain('look=1');
});

it('gives the 3D and 2D office the same nav, in the same order, as every other page', function () {
    $me = member();
    $me->forceFill(['is_admin' => true])->save();
    pairedDevice($me);

    $order = fn (string $html, array $links) => collect($links)->map(fn ($l) => strpos($html, $l))->all();
    $links = [
        'href="'.route('history').'"', 'href="'.route('leaderboard').'"', 'href="'.route('settings.macs').'"',
        'href="'.route('settings.profile').'"', 'href="'.route('settings.avatar').'"', 'href="'.route('admin.people').'"',
        'href="'.route('admin.music').'"', 'href="'.route('admin.office').'"', 'action="'.route('logout').'"',
    ];

    foreach (['/', '/2d', '/history'] as $page) {
        $html = $this->actingAs($me)->get($page)->assertOk()->getContent();
        $at = $order($html, $links);
        expect($at)->each->toBeInt();
        expect($at)->toBe(collect($at)->sort()->values()->all());
    }

    \App\Models\OfficeSetting::put('leaderboard', ['enabled' => false]);
    foreach (['/', '/2d'] as $page) {
        $this->actingAs($me)->get($page)->assertOk()->assertDontSee('href="'.route('leaderboard').'"', false)
            ->assertSee('href="'.route('history').'"', false);
    }
});

it('keeps admin links out of a member\'s office menu', function () {
    $me = member();
    pairedDevice($me);
    foreach (['/', '/2d'] as $page) {
        $this->actingAs($me)->get($page)->assertOk()
            ->assertSee('href="'.route('settings.profile').'"', false)
            ->assertDontSee('href="'.route('admin.people').'"', false);
    }
});

it('names the front-row zone neutrally in the 3D scene', function () {
    foreach (['scene.js', 'main.js'] as $file) {
        $js = file_get_contents(public_path("js/office/$file"));
        expect($js)->not->toContain('Senior devs')->toContain('Leads');
    }
});

it('shows first-run guidance in 3D and 2D while nobody in the office has a Mac', function () {
    $admin = member();
    $admin->forceFill(['is_admin' => true, 'office_look_at' => now()])->save();
    $viewer = member();
    $viewer->forceFill(['office_look_at' => now()])->save();

    foreach (['/', '/2d'] as $page) {
        $this->actingAs($admin)->get($page)->assertOk()
            ->assertSee('id="first-run"', false)
            ->assertSee('Connect your Mac')->assertSee('href="'.route('connect').'"', false)
            ->assertSee('Invite your team')->assertSee('href="'.route('admin.people').'"', false);
        $this->actingAs($viewer)->get($page)->assertOk()
            ->assertSee('id="first-run"', false)->assertSee('Connect your Mac')->assertDontSee('Invite your team');
    }

    pairedDevice(member());   // someone has a Mac now
    foreach (['/', '/2d'] as $page) {
        $this->actingAs($viewer)->get($page)->assertOk()->assertDontSee('id="first-run"', false);
    }
});

it('offers phones a dismissible switch to the 2D list and hides per-agent labels on narrow screens', function () {
    $me = member();
    pairedDevice($me);
    $html = $this->actingAs($me)->get('/')->assertOk()
        ->assertSee('id="listview-tip"', false)
        ->assertSee('This office is easier to read as a list')
        ->assertSee('Switch to 2D')
        ->assertSee('(hover: none) and (pointer: coarse)', false)
        ->assertSee('vo.listTipDismissed', false)
        ->getContent();
    expect($html)->toMatch('/@media \(max-width: 600px\) \{[^}]*\.labels \.tag/');
});
