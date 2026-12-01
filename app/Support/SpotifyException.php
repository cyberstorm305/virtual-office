<?php

namespace App\Support;

use RuntimeException;

/** A Spotify sign-in / token failure whose message is safe to show an admin (status codes only, never tokens). */
class SpotifyException extends RuntimeException {}
