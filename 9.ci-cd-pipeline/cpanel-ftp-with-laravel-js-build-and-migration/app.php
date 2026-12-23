<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Deploy Token
    |--------------------------------------------------------------------------
    |
    | The bearer token the staging deploy sends to POST /deploy/migrate, which
    | runs migrations on hosts without SSH. Empty turns the endpoint off (404).
    | Use a long random value, the same as the DEPLOY_TOKEN GitHub secret.
    |
    */

    'deploy_token' => env('DEPLOY_TOKEN'),

];
