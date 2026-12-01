<?php

use App\Support\PairingCodes;

test('normalise strips the VO prefix from 10-char input and the old RVO prefix from 11-char input', function () {
    foreach (['rvak7f3k', 'RVAK 7F3K', 'vo rvak 7f3k', 'VO-RVAK-7F3K', 'rvo rvak 7f3k', 'RVO-RVAK-7F3K'] as $raw) {
        expect(PairingCodes::normalise($raw))->toBe('VO-RVAK-7F3K');
    }
});

test('normalise accepts loose input', function () {
    expect(PairingCodes::normalise('vo 7f3k 9qpa'))->toBe('VO-7F3K-9QPA')
        ->and(PairingCodes::normalise('rvo 7f3k 9qpa'))->toBe('VO-7F3K-9QPA')
        ->and(PairingCodes::normalise('7F3K9QPA'))->toBe('VO-7F3K-9QPA')
        ->and(PairingCodes::normalise('nope'))->toBeNull()
        ->and(PairingCodes::normalise('VO-0O1I-0O1I'))->toBeNull()
        ->and(PairingCodes::normalise('RVO-0O1I-0O1I'))->toBeNull()
        ->and(PairingCodes::normalise(''))->toBeNull();
});
