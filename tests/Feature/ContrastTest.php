<?php

/*
 * WCAG AA (4.5:1) for the light-theme text colours on the backgrounds they sit on. The tokens are read
 * straight from the views, so a later colour tweak that drops below AA fails here.
 */

function relLuminance(string $hex): float
{
    $hex = ltrim($hex, '#');
    $c = array_map(fn ($i) => hexdec(substr($hex, $i, 2)) / 255, [0, 2, 4]);
    $c = array_map(fn ($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);

    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
}

function contrast(string $a, string $b): float
{
    [$hi, $lo] = [max(relLuminance($a), relLuminance($b)), min(relLuminance($a), relLuminance($b))];

    return ($hi + 0.05) / ($lo + 0.05);
}

/** The first (light) value of each --token in a view file. */
function lightTokens(string $view): array
{
    preg_match_all('/--([a-z-]+):\s*(#[0-9a-fA-F]{6})/', file_get_contents(resource_path("views/$view")), $m, PREG_SET_ORDER);
    $tokens = [];
    foreach ($m as [, $name, $hex]) {
        $tokens[$name] ??= strtolower($hex);
    }

    return $tokens;
}

it('keeps muted text and text links at AA on the light pages', function () {
    $t = lightTokens('partials/brand-tokens.blade.php');
    expect(contrast($t['muted'], $t['bg']))->toBeGreaterThanOrEqual(4.5)
        ->and(contrast($t['muted'], $t['panel']))->toBeGreaterThanOrEqual(4.5)
        ->and(contrast($t['link'], $t['panel']))->toBeGreaterThanOrEqual(4.5)
        ->and(contrast($t['link'], $t['bg']))->toBeGreaterThanOrEqual(4.5);
});

it('uses the link colour, not the light teal, for text links on the sign-in pages', function () {
    $css = file_get_contents(resource_path('views/layouts/auth.blade.php'));
    expect($css)->toContain('.link { color: var(--link);')->toContain('summary { cursor: pointer; font-size: .85rem; color: var(--link); }');
});

it('keeps the office status chips at AA in light mode', function (string $view) {
    $t = lightTokens($view);
    expect(contrast($t['muted'], $t['bg']))->toBeGreaterThanOrEqual(4.5)
        ->and(contrast($t['muted'], $t['grey-bg']))->toBeGreaterThanOrEqual(4.5)
        ->and(contrast($t['red'], $t['red-bg']))->toBeGreaterThanOrEqual(4.5)
        ->and(contrast($t['amber'], $t['amber-bg']))->toBeGreaterThanOrEqual(4.5)
        ->and(contrast($t['green'], $t['green-bg']))->toBeGreaterThanOrEqual(4.5);
})->with(['office.blade.php', 'office-2d.blade.php']);

it('marks away people and offline or parked agents without fading their text below AA', function () {
    $twoD = file_get_contents(resource_path('views/office-2d.blade.php'));
    $threeD = file_get_contents(resource_path('views/office.blade.php'));
    expect($twoD)->not->toContain('.person.away { opacity')->not->toContain('.agent.parked, .agent.offline { opacity')
        ->and($threeD)->not->toContain('.tag.senior.away { opacity');
});
