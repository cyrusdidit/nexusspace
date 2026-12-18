<?php

test('a friend sees when the user is typing and the indicator clears when typing stops', function () {
    $sender = nexusCreateBrowserTestUser('ts');
    $receiver = nexusCreateBrowserTestUser('tr');
    $connection = nexusBrowserTestDatabase();
    $friendship = mysqli_prepare($connection, 'INSERT INTO friends (user_id, friend_id) VALUES (?, ?), (?, ?)');
    mysqli_stmt_bind_param($friendship, 'iiii', $sender['id'], $receiver['id'], $receiver['id'], $sender['id']);
    mysqli_stmt_execute($friendship);
    mysqli_stmt_close($friendship);

    $receiverPage = visit(nexusBrowserTestUrl('pages/login.php'));
    $receiverPage->fill('#identity', $receiver['username']);
    $receiverPage->fill('#password', $receiver['password']);
    $receiverPage->click('button[type="submit"]');
    $receiverPage->navigate(nexusBrowserTestUrl('pages/messages.php?user=' . $sender['id']));

    $senderPage = visit(nexusBrowserTestUrl('pages/login.php'));
    $senderPage->fill('#identity', $sender['username']);
    $senderPage->fill('#password', $sender['password']);
    $senderPage->click('button[type="submit"]');
    $senderPage->navigate(nexusBrowserTestUrl('pages/messages.php?user=' . $receiver['id']));
    $senderPage->type('#message-content', 'A private draft in progress');
    $senderPage->script('document.querySelector("#message-content").dispatchEvent(new Event("input", {bubbles: true}))');

    $receiverPage->wait(3.2);
    $receiverPage->assertVisible('.message-typing-indicator');
    $receiverPage->assertSee($sender['username'] . ' is typing');

    $senderPage->fill('#message-content', '');
    $receiverPage->wait(3.2);
    $receiverPage->assertMissing('.message-typing-indicator');
});
