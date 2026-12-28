<?php

use App\Providers\AppServiceProvider;
use Carbon\CarbonImmutable;
use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;

test('dates are immutable', function () {
    expect(now())->toBeInstanceOf(CarbonImmutable::class);
});

test('production gets strict passwords and blocks destructive commands', function () {
    app()->detectEnvironment(fn () => 'production');
    (new AppServiceProvider(app()))->boot();

    expect(Password::default()->appliedRules())
        ->toMatchArray(['min' => 12, 'mixedCase' => true, 'symbols' => true, 'uncompromised' => true]);

    $prohibited = new ReflectionProperty(FreshCommand::class, 'prohibitedFromRunning');
    expect($prohibited->getValue())->toBeTrue();

    DB::prohibitDestructiveCommands(false);
});
