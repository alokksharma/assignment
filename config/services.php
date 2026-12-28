<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'gmro_aa' => [
        'base_url' => env('AA_FEED_URL', 'http://gmroapi.globalmr-online.com/public/index.php/api/v1'),
        'token' => env('AA_FEED_TOKEN', '5|Pjj9ePHOguA6lBfrSEfsweIcrzI53fgKZMEhbTIHdbd4fff4'),
        'email' => env('AA_FEED_EMAIL', 'superadmin@example.com'),
        'password' => env('AA_FEED_PASSWORD', 'password'),
    ],

];
