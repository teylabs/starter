<?php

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

test('repeated two-factor challenges are throttled', function () {
    foreach (range(1, 5) as $attempt) {
        $this->post('/two-factor-challenge', ['code' => '000000'])->assertStatus(302);
    }

    $this->post('/two-factor-challenge', ['code' => '000000'])->assertStatus(429);
});
