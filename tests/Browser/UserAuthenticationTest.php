<?php

test('a registered user can authenticate using their username', function () {
    $account = nexusCreateBrowserTestUser('auth');

    $page = visit(nexusBrowserTestUrl('pages/login.php'));
    $page->assertSee('Log in');
    $page->fill('#identity', $account['username']);
    $page->fill('#password', $account['password']);
    $page->click('button[type="submit"]');

    $page->assertPathEndsWith('/index.php');
    $page->assertSee($account['username']);
});
