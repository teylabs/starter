<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

test('self-registration is closed', function () {
    $this->get('/register')->assertNotFound();
});

test('repeated bad sign-ins are throttled', function () {
    require dirname(__DIR__).'/database/fixture.php';
    foreach (range(1, 5) as $attempt) {
        $this->post('/login', ['email' => 'nobody@example.test', 'password' => 'wrong'])->assertStatus(302);
    }

    $this->post('/login', ['email' => 'nobody@example.test', 'password' => 'wrong'])->assertStatus(429);
});

test('bad sign-ins to an account are throttled by the account and address', function () {
    require dirname(__DIR__).'/database/fixture.php';
    foreach (range(1, 5) as $attempt) {
        $this->post('/login', ['email' => 'actor99@example.test', 'password' => 'wrong'])->assertStatus(302);
    }

    $this->post('/login', ['email' => 'actor99@example.test', 'password' => 'wrong'])->assertStatus(429);
    expect(RateLimiter::tooManyAttempts(md5('login'.'user:99|127.0.0.1'), 5))->toBeTrue();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->post('/login', ['email' => 'actor99@example.test', 'password' => 'wrong'])->assertStatus(302);
});

test('repeated codes for a pending two-factor sign-in are throttled', function () {
    require dirname(__DIR__).'/database/fixture.php';
    User::findOrFail(99)->forceFill(['password' => Hash::make('secret-password'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
    $this->post('/login', ['email' => 'actor99@example.test', 'password' => 'secret-password'])->assertRedirect('/two-factor-challenge');

    foreach (range(1, 5) as $attempt) {
        $this->post('/two-factor-challenge', ['code' => '000000'])->assertStatus(302);
    }

    $this->post('/two-factor-challenge', ['code' => '000000'])->assertStatus(429);
});

test('challenges without a pending sign-in do not exhaust another client\'s limit', function () {
    foreach (range(1, 6) as $attempt) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->post('/two-factor-challenge', ['code' => '000000']);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.8'])->post('/two-factor-challenge', ['code' => '000000'])->assertStatus(302);
});
