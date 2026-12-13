<?php

use Laravel\Fortify\Features;

return [
    'guard' => 'web',
    'middleware' => ['web', 'throttle:auth-requests'],
    'passwords' => 'users',
    'username' => 'email',
    'email' => 'email',
    'lowercase_usernames' => true,
    'home' => '/account',
    'prefix' => 'api/v1/auth',
    'views' => false,
    'limiters' => ['login' => 'login'],
    'features' => [
        Features::registration(),
        Features::resetPasswords(),
        Features::emailVerification(),
    ],
];
