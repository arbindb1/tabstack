<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('guests visiting home are redirected to login', function () {
    $this->get('/')->assertRedirect(route('login'));
});

test('verified users visiting home are redirected to connections', function () {
    $this->actingAs(User::factory()->create())
        ->get('/')
        ->assertRedirect(route('connections.index'));
});
