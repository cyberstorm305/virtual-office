<?php

use App\Support\PairingCodes;

test('normalise only strips the RVO prefix from 11-char input', function () {
    foreach (['rvak7f3k', 'RVAK 7F3K', 'rvo rvak 7f3k', 'RVO-RVAK-7F3K'] as $raw) {
        expect(PairingCodes::normalise($raw))->toBe('RVO-RVAK-7F3K');
    }
});

test('normalise accepts loose input', function () {
    expect(PairingCodes::normalise('rvo 7f3k 9qpa'))->toBe('RVO-7F3K-9QPA')
        ->and(PairingCodes::normalise('7F3K9QPA'))->toBe('RVO-7F3K-9QPA')
        ->and(PairingCodes::normalise('nope'))->toBeNull()
        ->and(PairingCodes::normalise('RVO-0O1I-0O1I'))->toBeNull()
        ->and(PairingCodes::normalise(''))->toBeNull();
});
