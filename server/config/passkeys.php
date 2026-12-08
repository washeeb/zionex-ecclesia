<?php

use App\Models\User;
use Spatie\LaravelPasskeys\Actions\ConfigureCeremonyStepManagerFactoryAction;
use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;
use Spatie\LaravelPasskeys\Actions\StorePasskeyAction;
use Spatie\LaravelPasskeys\Models\Passkey;
use ZionEX\Platform\Identity\Passkeys\AuthenticationOptions;
use ZionEX\Platform\Identity\Passkeys\RegisterOptions;

// Passkeys (spatie/laravel-passkeys). The platform's options make the device check the person (PIN, fingerprint,
// face) and keep the passkey on the device, so a passkey counts as both sign-in steps.
return [
    'redirect_to_after_login' => '/',

    'actions' => [
        'generate_passkey_register_options' => RegisterOptions::class,
        'store_passkey' => StorePasskeyAction::class,
        'generate_passkey_authentication_options' => AuthenticationOptions::class,
        'find_passkey' => FindPasskeyToAuthenticateAction::class,
        'configure_ceremony_step_manager_factory' => ConfigureCeremonyStepManagerFactoryAction::class,
    ],

    'relying_party' => [
        'name' => env('PRODUCT_NAME', 'ZionEX Ecclesia'),
        'id' => parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST),
        'icon' => null,
    ],

    'models' => [
        'passkey' => Passkey::class,
        'authenticatable' => User::class,
    ],
];
