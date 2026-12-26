<?php

return [

    /*
    | One-time password for `php artisan bookcat:create-admin --password-from-config`.
    | Laravel Cloud's Commands tab cannot show a hidden prompt, so on a live server the password
    | is passed through this setting instead. Set BOOKCAT_ADMIN_PASSWORD, redeploy, run the command,
    | then DELETE the variable and redeploy again. Leave it unset the rest of the time.
    */
    'bootstrap_password' => env('BOOKCAT_ADMIN_PASSWORD'),

];
