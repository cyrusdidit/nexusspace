<?php

test('a user can send a private message and their friend can receive it', function () {
    $sender = nexusCreateBrowserTestUser('sender');
    $receiver = nexusCreateBrowserTestUser('receiver');
    $connection = nexusBrowserTestDatabase();
    $friendship = mysqli_prepare($connection, 'INSERT INTO friends (user_id, friend_id) VALUES (?, ?), (?, ?)');
    mysqli_stmt_bind_param($friendship, 'iiii', $sender['id'], $receiver['id'], $receiver['id'], $sender['id']);
    mysqli_stmt_execute($friendship);
    mysqli_stmt_close($friendship);
    $message = 'Private browser message ' . bin2hex(random_bytes(5));

    $senderPage = visit(nexusBrowserTestUrl('pages/login.php'));
    $senderPage->fill('#identity', $sender['username']);
    $senderPage->fill('#password', $sender['password']);
    $senderPage->click('button[type="submit"]');
    $senderPage->navigate(nexusBrowserTestUrl('pages/messages.php?user=' . $receiver['id']));
    $senderPage->fill('#message-content', $message);
    $senderPage->click('[data-message-form] button[type="submit"]');
    $senderPage->script('new Promise(resolve => setTimeout(resolve, 700))');
    $senderPage->assertSee($message);

    $receiverPage = visit(nexusBrowserTestUrl('pages/login.php'));
    $receiverPage->fill('#identity', $receiver['username']);
    $receiverPage->fill('#password', $receiver['password']);
    $receiverPage->click('button[type="submit"]');
    $receiverPage->navigate(nexusBrowserTestUrl('pages/messages.php?user=' . $sender['id']));
    $receiverPage->assertSee($message);

    $statement = mysqli_prepare($connection, 'SELECT sender_id, receiver_id, content FROM messages WHERE sender_id = ? AND receiver_id = ? AND content = ? LIMIT 1');
    mysqli_stmt_bind_param($statement, 'iis', $sender['id'], $receiver['id'], $message);
    mysqli_stmt_execute($statement);
    $storedMessage = mysqli_fetch_assoc(mysqli_stmt_get_result($statement));
    mysqli_stmt_close($statement);

    expect($storedMessage)->not->toBeNull()
        ->and((int) $storedMessage['sender_id'])->toBe($sender['id'])
        ->and((int) $storedMessage['receiver_id'])->toBe($receiver['id']);
});
