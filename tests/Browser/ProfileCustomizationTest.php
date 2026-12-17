<?php

test('a user can customize their profile bio', function () {
    $account = nexusCreateBrowserTestUser('profile');
    $bio = 'Pest browser profile customization ' . bin2hex(random_bytes(4));

    $page = visit(nexusBrowserTestUrl('pages/login.php'));
    $page->fill('#identity', $account['username']);
    $page->fill('#password', $account['password']);
    $page->click('button[type="submit"]');
    $page->assertPathEndsWith('/index.php');

    $page->navigate(nexusBrowserTestUrl('pages/profile.php?id=' . $account['id']));
    $page->assertSee($account['username']);
    $page->click('[aria-label="Edit bio"]');
    $page->fill('#profile-bio-input', $bio);
    $page->click('[aria-label="Save bio"]');
    $page->assertSee($bio);

    $connection = nexusBrowserTestDatabase();
    $statement = mysqli_prepare($connection, 'SELECT bio FROM users WHERE id = ? LIMIT 1');
    mysqli_stmt_bind_param($statement, 'i', $account['id']);
    mysqli_stmt_execute($statement);
    $savedBio = mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['bio'] ?? null;
    mysqli_stmt_close($statement);

    expect($savedBio)->toBe($bio);
});
