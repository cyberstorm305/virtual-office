<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('redirects guests to login', function () {
    $this->get('/download/helper.zip')->assertRedirect('/login');
});

it('sends a 2FA user the helper zip with the hub url in config.json', function () {
    config(['app.url' => 'https://office.example.test']);

    $response = $this->actingAs(member())->get('/download/helper.zip')->assertOk();
    expect($response->headers->get('content-disposition'))->toContain('virtual-office-helper.zip');

    $zip = new ZipArchive;
    expect($zip->open($response->baseResponse->getFile()->getPathname()))->toBeTrue();
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }

    foreach (['rivo_helper.py', 'rivo_local.py', 'rivo_usage.py', 'rivo_statusline.py', 'install.sh', 'config.json', 'local/office3d.html',
        'local/index.html', 'local/vendor/three/three.module.js', 'local/vendor/three/SOURCE.txt'] as $entry) {
        expect($names)->toContain("virtual-office-helper/$entry");
    }
    foreach ($names as $name) {
        expect($name)->toStartWith('virtual-office-helper/')
            ->not->toContain('__pycache__')
            ->not->toContain('tests/')
            ->not->toContain('test_');
    }
    expect(json_decode($zip->getFromName('virtual-office-helper/config.json'), true))
        ->toBe(['hub' => 'https://office.example.test']);
    $zip->close();
    @unlink($response->baseResponse->getFile()->getPathname());
});

it('refuses a user who has not finished 2FA', function () {
    $this->actingAs(User::factory()->create())->get('/download/helper.zip')->assertRedirect();
});

it('leaves .DS_Store, .pyc files and dotfiles out of the zip', function () {
    $junk = [base_path('helper/local/.DS_Store'), base_path('helper/local/stale.pyc'), base_path('helper/local/.hidden')];
    foreach ($junk as $f) {
        file_put_contents($f, 'x');
    }

    try {
        $response = $this->actingAs(member())->get('/download/helper.zip')->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $zip->open($path);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        @unlink($path);

        expect($names)->toContain('virtual-office-helper/local/index.html')
            ->not->toContain('virtual-office-helper/local/.DS_Store')
            ->not->toContain('virtual-office-helper/local/stale.pyc')
            ->not->toContain('virtual-office-helper/local/.hidden');
    } finally {
        array_map('unlink', $junk);
    }
});

it('keeps product branding out of user-facing names and comments', function () {
    expect(file_get_contents(app_path('Http/Middleware/NoIndex.php')))->not->toContain('marketing');
});
