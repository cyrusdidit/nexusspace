<?php

test('a guest can register and is signed in to the new account', function () {
    $username = 'pest' . gmdate('ymdHis') . bin2hex(random_bytes(5)) . 'register';
    $email = $username . '@example.invalid';
    $password = 'NexusSpace!4862';
    nexusQueueBrowserTestIdentity($username, $email);

    $page = visit(nexusBrowserTestUrl('pages/register.php'));
    $page->assertSee('Join NexusSpace');
    $page->fill('#username', $username);
    $page->fill('#email', $email);
    $page->fill('#password', $password);
    $page->fill('#confirm_password', $password);
    $page->click('Create account');

    $page->assertPathEndsWith('/index.php');
    $page->assertSee($username);

    $connection = nexusBrowserTestDatabase();
    $statement = mysqli_prepare($connection, 'SELECT id, username, email FROM users WHERE username = ? AND email = ? LIMIT 1');
    mysqli_stmt_bind_param($statement, 'ss', $username, $email);
    mysqli_stmt_execute($statement);
    $registered = mysqli_fetch_assoc(mysqli_stmt_get_result($statement));
    mysqli_stmt_close($statement);

    expect($registered)->not->toBeNull()
        ->and($registered['username'])->toBe($username)
        ->and($registered['email'])->toBe($email);
});
