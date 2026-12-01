<?php

return [

    /*
    | Whether invitation emails are sent. The invite link is always shown to
    | the inviter regardless of this setting.
    */
    'mail_enabled' => (bool) env('OFFICE_MAIL_ENABLED', false),

    /*
    | The office a fresh install starts with. Admins can rename it later in
    | Office settings; this is only read by the first migration.
    */
    'name' => env('OFFICE_NAME', 'Our office'),

    /*
    | The office's day boundary: "Done today" on the whiteboard starts at
    | midnight in this timezone. Admins can change it in Office settings; this is
    | only the starting value for a fresh install.
    */
    'timezone' => env('OFFICE_TIMEZONE', 'Europe/London'),

    /*
    | true: the team shares ONE Claude plan, so plan usage % is shown once (the
    | "Claude Max" gauge). false (default): everyone has their own Claude Max,
    | and each person's 5h/weekly bars are shown to the whole team for
    | transparency. Tokens today are always per person.
    | Admins can change it in Office settings; this is only the starting value.
    */
    'shared_plan' => (bool) env('OFFICE_SHARED_PLAN', false),

    /*
    | Cache-busting stamp for the office JavaScript (?v=...): the deployed
    | commit from a REVISION file if your deploy writes one, or else a short hash of
    | the newest office module's modification time.
    */
    'revision' => (function (): string {
        $file = base_path('REVISION');
        if (is_file($file) && ($rev = trim((string) file_get_contents($file))) !== '') {
            return $rev;
        }
        $times = array_map('filemtime', glob(public_path('js/office/*.js')) ?: []);

        return substr(sha1((string) max([0, ...$times])), 0, 10);
    })(),

];
