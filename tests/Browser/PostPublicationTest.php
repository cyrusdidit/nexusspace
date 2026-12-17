<?php

test('a user can create and publish a post from the dashboard', function () {
    $account = nexusCreateBrowserTestUser('post');
    $title = 'Pest browser post ' . bin2hex(random_bytes(4));
    $content = 'Published through the NexusSpace post composer.';

    $page = visit(nexusBrowserTestUrl('pages/login.php'));
    $page->fill('#identity', $account['username']);
    $page->fill('#password', $account['password']);
    $page->click('button[type="submit"]');
    $page->assertPathEndsWith('/index.php');
    $page->click('[data-post-composer-expand]');
    $page->fill('#post-title', $title);
    $page->fill('#post-content', $content);
    $page->click('[data-post-composer] button[type="submit"]');
    $page->script('new Promise(resolve => setTimeout(resolve, 900))');
    $page->assertSee($title);
    $page->assertSee($content);

    $connection = nexusBrowserTestDatabase();
    $statement = mysqli_prepare($connection, 'SELECT title, content FROM posts WHERE user_id = ? AND title = ? LIMIT 1');
    mysqli_stmt_bind_param($statement, 'is', $account['id'], $title);
    mysqli_stmt_execute($statement);
    $post = mysqli_fetch_assoc(mysqli_stmt_get_result($statement));
    mysqli_stmt_close($statement);

    expect($post)->not->toBeNull()
        ->and($post['content'])->toBe($content);
});
