<!-- three.js r160 (npm three@0.160.0), vendored: public/vendor/three/SOURCE.txt -->
@php
    // Every URL carries ?v= so nginx can cache it for a year; a deploy changes the office stamp.
    $threeV = '0.160.0';
    $rev = config('office.revision');
    $imports = ['three' => "/vendor/three/three.module.js?v={$threeV}"];
    foreach (glob(public_path('vendor/three/addons/*/*.js')) ?: [] as $file) {
        $path = substr($file, strlen(public_path('vendor/three/addons/')));
        $imports["three/addons/{$path}"] = "/vendor/three/addons/{$path}?v={$threeV}";
    }
    // Office modules import each other relatively (./scene.js); these keys catch those URLs.
    foreach (glob(public_path('js/office/*.js')) ?: [] as $file) {
        $url = '/js/office/'.basename($file);
        $imports[$url] = "{$url}?v={$rev}";
    }
@endphp
<script type="importmap">@json(['imports' => $imports], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)</script>
