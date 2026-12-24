<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

test('self-registration is closed', function () {
    $this->get('/register')->assertNotFound();
});

// PostgreSQL matches the email exactly, so a case variant finds no account. Keyed by the account, the plain email of a real one got a fresh bucket where an
// unknown one was refused, which told the two apart. Keyed by the typed email, folded, and the address, both end the same way.
test('a registered and an unknown email are throttled alike, whatever their case', function (string $email) {
    require dirname(__DIR__).'/database/fixture.php';
    foreach (range(1, 5) as $attempt) {
        $this->post('/login', ['email' => strtoupper($email), 'password' => 'wrong'])->assertStatus(302);
    }

    $this->post('/login', ['email' => $email, 'password' => 'wrong'])->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->post('/login', ['email' => $email, 'password' => 'wrong'])->assertStatus(302);
})->with(['registered' => 'actor99@example.test', 'unknown' => 'nobody@example.test']);

test('a typed account id does not use up that person\'s attempts', function () {
    require dirname(__DIR__).'/database/fixture.php';
    foreach (range(1, 5) as $attempt) {
        $this->post('/login', ['email' => 'user:99', 'password' => 'wrong']);
    }

    $this->post('/login', ['email' => 'actor99@example.test', 'password' => 'wrong'])->assertStatus(302);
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
