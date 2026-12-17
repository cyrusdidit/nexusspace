<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/env.php';

if (!nexusspaceIsDevelopment()) {
    fwrite(STDERR, "Refusing to seed demo data unless NEXUSSPACE_ENV is development/local.\n");
    exit(1);
}

$dbHost = strtolower(trim((string) nexusspaceGetenv('DB_HOST')));
$dbName = (string) nexusspaceGetenv('DB_NAME');
if (!in_array($dbHost, ['localhost', '127.0.0.1', '::1'], true) || $dbName !== 'nexusspace') {
    fwrite(STDERR, "Refusing to seed: expected the local nexusspace database.\n");
    exit(1);
}

$ownerUsername = trim((string) ($argv[1] ?? ''));
if ($ownerUsername === '') {
    fwrite(STDERR, "Usage: php scripts/seed-screenshot-demo.php <your-username>\n");
    exit(2);
}

require_once __DIR__ . '/../includes/db_connect.php';

$demoUsers = [
    ['username' => 'pixelmoth', 'email' => 'pixelmoth@screenshot-demo.nexusspace.invalid', 'avatar' => 'assets/images/demo-avatars/daydreamjpg-reference.png', 'bio' => 'collecting tiny joys ✦ pixel art, late night playlists, and too many tabs open.', 'status' => 'making a tiny web shrine', 'color' => '#f4c8dd'],
    ['username' => 'softstatic', 'email' => 'softstatic@screenshot-demo.nexusspace.invalid', 'avatar' => 'assets/images/demo-avatars/starrybyte-reference.png', 'bio' => 'soft skies, loud music, and the world’s most specific playlists.', 'status' => 'currently daydreaming', 'color' => '#d9c9f5'],
    ['username' => 'mintcondition', 'email' => 'mintcondition@screenshot-demo.nexusspace.invalid', 'avatar' => 'assets/images/demo-avatars/mintcondition-reference.png', 'bio' => 'internet scrapbook enthusiast • probably looking at clouds rn', 'status' => 'online-ish ☁', 'color' => '#bcebd7'],
    ['username' => 'starrybyte', 'email' => 'starrybyte@screenshot-demo.nexusspace.invalid', 'avatar' => 'assets/images/demo-avatars/starrybyte-reference.png', 'bio' => 'a little bit space, a little bit nostalgia, entirely too much glitter.', 'status' => 'listening to the same song again', 'color' => '#b8dcff'],
    ['username' => 'velvetwave', 'email' => 'velvetwave@screenshot-demo.nexusspace.invalid', 'avatar' => 'assets/images/demo-avatars/pixelpetal-reference.png', 'bio' => 'sunsets saved to my camera roll and songs saved for a rainy day.', 'status' => 'on the last page of a good book', 'color' => '#f4bfd0'],
    ['username' => 'cloudbunny', 'email' => 'cloudbunny@screenshot-demo.nexusspace.invalid', 'avatar' => 'assets/images/demo-avatars/mintcondition-reference.png', 'bio' => 'soft little thoughts from somewhere between the clouds and the sea.', 'status' => 'saving cute things for later', 'color' => '#c6e7f7'],
    ['username' => 'pixelpetal', 'email' => 'pixelpetal@screenshot-demo.nexusspace.invalid', 'avatar' => 'assets/images/demo-avatars/pixelpetal-reference.png', 'bio' => 'pressed flowers, old websites, and making my own little corner of the web.', 'status' => 'making a scrapbook page', 'color' => '#f3d0e7'],
    ['username' => 'daydreamjpg', 'email' => 'daydreamjpg@screenshot-demo.nexusspace.invalid', 'avatar' => 'assets/images/demo-avatars/daydreamjpg-reference.png', 'bio' => 'a camera roll full of sunsets and absolutely no storage left.', 'status' => 'out looking for the moon', 'color' => '#d4d9f6'],
];

$demoPosts = [
    ['user' => 'pixelmoth', 'title' => 'tiny corner of the internet', 'content' => 'finally finished my little pixel-art garden 🌱 it has absolutely no practical use and that is exactly why i love it.', 'days' => 0],
    ['user' => 'softstatic', 'title' => 'playlist weather report', 'content' => 'today’s forecast: dreamy synths, a 90% chance of staring out the window, and scattered feelings after 10pm ☁', 'days' => 0],
    ['user' => 'mintcondition', 'title' => 'found this in my old bookmarks', 'content' => 'remember decorating your whole profile like it was a bedroom wall? honestly we were onto something.', 'days' => 1],
    ['user' => 'starrybyte', 'title' => 'currently obsessed', 'content' => 'blue hour, little twinkly lights, and songs that sound like the end credits of a coming-of-age movie ✧', 'days' => 1],
    ['user' => 'velvetwave', 'title' => 'weekend postcard', 'content' => 'no big plans. just a long walk, something sweet from the bakery, and pretending my inbox doesn’t exist.', 'days' => 2],
    ['user' => 'pixelmoth', 'title' => 'small reminder', 'content' => 'you are allowed to make things just because they make you happy. that’s the whole reason. ♡', 'days' => 2],
    ['user' => 'softstatic', 'title' => 'late night question', 'content' => 'what song instantly takes you back to a very specific year? mine is probably hiding on a burned cd somewhere.', 'days' => 3],
    ['user' => 'mintcondition', 'title' => 'camera roll archaeology', 'content' => 'found 14 nearly identical photos of the sky from last month. would take all 14 again.', 'days' => 4],
    ['user' => 'starrybyte', 'title' => 'little wins count too', 'content' => 'closed every tab i opened this week. 43 tabs. the browser asked if i was sure.', 'days' => 5],
    ['user' => 'velvetwave', 'title' => 'good evening, space friends', 'content' => 'hope something unexpectedly nice finds you this week. leaving a little sparkle here just in case ✨', 'days' => 6],
    ['user' => 'cloudbunny', 'title' => 'cloud report', 'content' => 'the sky looked like a desktop wallpaper today so obviously i took twelve pictures of it ☁', 'days' => 1],
    ['user' => 'pixelpetal', 'title' => 'tiny scrapbook update', 'content' => 'added another page to my little digital scrapbook. stickers are a valid form of self expression.', 'days' => 3],
    ['user' => 'daydreamjpg', 'title' => 'moon check', 'content' => 'the moon is doing that thing where it looks close enough to wave at. hi moon 🌙', 'days' => 4],
    ['user' => 'pixelmoth', 'title' => 'a tiny garden update', 'content' => 'i spent the whole afternoon adding little details to the pixel garden: a crooked stone path, a tiny pond, and one very dramatic mushroom. the best part is that the flowers change color when you click them, which took way longer than it should have.' . "\n\n" . 'making a quiet little place on the internet feels really nice. maybe next i will add a sleepy cat who refuses to move from the sunny patch.', 'days' => 0],
    ['user' => 'softstatic', 'title' => 'notes from the bus window', 'content' => 'the sky went pink for about six minutes on the ride home, and every window turned into a little movie screen. someone had an old headphones playlist leaking softly into the aisle, and for once nobody seemed in a hurry.' . "\n\n" . 'i wrote down three song titles before i forgot them and then immediately forgot where i put the note. if you have a song for a dusky ride home, please tell me because i am building the worlds most specific playlist.', 'days' => 1],
    ['user' => 'cloudbunny', 'title' => 'a very serious cloud study', 'content' => "today's clouds looked like someone kept changing the wallpaper before it could finish loading. first there were long feathery streaks, then a huge soft mountain shape, and finally the whole sky turned into peach colored cotton candy." . "\n\n" . 'i stayed outside until the light faded and took far too many photos. none of them look quite like being there, but i like having a little record of a day that asked me to slow down.', 'days' => 2],
    ['user' => 'daydreamjpg', 'title' => 'postcards i never sent', 'content' => 'i found a folder of photos from last summer: a blue door, a paper cup sweating in the sun, a blurry train platform, and the moon caught between two buildings. they are not important pictures, which might be why i like them so much.' . "\n\n" . 'i think i want to make a tiny web page for them, like a stack of postcards from nowhere in particular. no big story or perfect layout, just a few images and the feeling of remembering where i was when i took them.', 'days' => 3],
];

$commentsByTitle = [
    'tiny corner of the internet' => [
        ['user' => 'softstatic', 'content' => 'this is so cute omg, the tiny details!!'],
        ['user' => 'mintcondition', 'content' => 'the internet really is better when people make little things just for fun ♡'],
    ],
    'playlist weather report' => [
        ['user' => 'starrybyte', 'content' => '100% accurate forecast, no notes'],
        ['user' => 'pixelmoth', 'content' => 'adding this to my emotional weather app immediately ☁'],
    ],
    'found this in my old bookmarks' => [
        ['user' => 'velvetwave', 'content' => 'my profile had a tiled background and a cursor trail. peak design honestly'],
    ],
    'weekend postcard' => [
        ['user' => 'mintcondition', 'content' => 'that sounds like the perfect weekend tbh'],
    ],
];

mysqli_begin_transaction($conn);

try {
    $ownerStatement = mysqli_prepare($conn, 'SELECT id FROM users WHERE username = ? LIMIT 1');
    mysqli_stmt_bind_param($ownerStatement, 's', $ownerUsername);
    mysqli_stmt_execute($ownerStatement);
    $owner = mysqli_fetch_assoc(mysqli_stmt_get_result($ownerStatement));
    mysqli_stmt_close($ownerStatement);
    if (!$owner) {
        throw new RuntimeException("Account '{$ownerUsername}' was not found.");
    }
    $ownerId = (int) $owner['id'];

    $userIds = [];
    $collisionStatement = mysqli_prepare($conn, 'SELECT username, email FROM users WHERE username = ? OR email = ? LIMIT 1');
    foreach ($demoUsers as $demoUser) {
        mysqli_stmt_bind_param($collisionStatement, 'ss', $demoUser['username'], $demoUser['email']);
        mysqli_stmt_execute($collisionStatement);
        $collision = mysqli_fetch_assoc(mysqli_stmt_get_result($collisionStatement));
        if ($collision && ($collision['username'] !== $demoUser['username'] || $collision['email'] !== $demoUser['email'])) {
            throw new RuntimeException("Demo identity collision for {$demoUser['username']}; no existing account was changed.");
        }
    }
    mysqli_stmt_close($collisionStatement);

    $passwordHash = '!screenshot-demo-account-cannot-login!';
    $userStatement = mysqli_prepare($conn, 'INSERT INTO users (username, email, password_hash, avatar_path, bio, status_text, custom_status_audience, profile_background_color, activity_state, last_active_at) VALUES (?, ?, ?, ?, ?, ?, \'public\', ?, \'online\', NOW()) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), avatar_path = VALUES(avatar_path), bio = VALUES(bio), status_text = VALUES(status_text), custom_status_audience = \'public\', profile_background_color = VALUES(profile_background_color), activity_state = \'online\', last_active_at = NOW()');
    foreach ($demoUsers as $demoUser) {
        mysqli_stmt_bind_param($userStatement, 'sssssss', $demoUser['username'], $demoUser['email'], $passwordHash, $demoUser['avatar'], $demoUser['bio'], $demoUser['status'], $demoUser['color']);
        mysqli_stmt_execute($userStatement);
        $userIds[$demoUser['username']] = (int) mysqli_insert_id($conn);
    }
    mysqli_stmt_close($userStatement);

    $friendStatement = mysqli_prepare($conn, 'INSERT INTO friends (user_id, friend_id, top_eight_position) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE top_eight_position = VALUES(top_eight_position)');
    $reciprocalFriendStatement = mysqli_prepare($conn, 'INSERT IGNORE INTO friends (user_id, friend_id) VALUES (?, ?)');
    foreach ($demoUsers as $position => $demoUser) {
        $friendId = $userIds[$demoUser['username']];
        $topEightPosition = $position + 1;
        mysqli_stmt_bind_param($friendStatement, 'iii', $ownerId, $friendId, $topEightPosition);
        mysqli_stmt_execute($friendStatement);
        mysqli_stmt_bind_param($reciprocalFriendStatement, 'ii', $friendId, $ownerId);
        mysqli_stmt_execute($reciprocalFriendStatement);
    }
    mysqli_stmt_close($friendStatement);
    mysqli_stmt_close($reciprocalFriendStatement);

    $postStatement = mysqli_prepare($conn, 'SELECT id FROM posts WHERE user_id = ? AND title = ? AND content = ? LIMIT 1');
    $insertPostStatement = mysqli_prepare($conn, 'INSERT INTO posts (user_id, title, content, visibility, created_at) VALUES (?, ?, ?, \'public\', DATE_SUB(NOW(), INTERVAL ? DAY))');
    $postIds = [];
    foreach ($demoPosts as $demoPost) {
        $authorId = $userIds[$demoPost['user']];
        mysqli_stmt_bind_param($postStatement, 'iss', $authorId, $demoPost['title'], $demoPost['content']);
        mysqli_stmt_execute($postStatement);
        $existing = mysqli_fetch_assoc(mysqli_stmt_get_result($postStatement));
        if ($existing) {
            $postIds[$demoPost['title']] = (int) $existing['id'];
            continue;
        }
        mysqli_stmt_bind_param($insertPostStatement, 'issi', $authorId, $demoPost['title'], $demoPost['content'], $demoPost['days']);
        mysqli_stmt_execute($insertPostStatement);
        $postIds[$demoPost['title']] = (int) mysqli_insert_id($conn);
    }
    mysqli_stmt_close($postStatement);
    mysqli_stmt_close($insertPostStatement);

    $commentStatement = mysqli_prepare($conn, 'INSERT INTO post_comments (post_id, user_id, content) SELECT ?, ?, ? WHERE NOT EXISTS (SELECT 1 FROM post_comments WHERE post_id = ? AND user_id = ? AND content = ?)');
    foreach ($commentsByTitle as $title => $comments) {
        if (!isset($postIds[$title])) continue;
        $postId = $postIds[$title];
        foreach ($comments as $comment) {
            $commenterId = $userIds[$comment['user']];
            mysqli_stmt_bind_param($commentStatement, 'iisiis', $postId, $commenterId, $comment['content'], $postId, $commenterId, $comment['content']);
            mysqli_stmt_execute($commentStatement);
        }
    }
    mysqli_stmt_close($commentStatement);

    mysqli_commit($conn);
    fwrite(STDOUT, "Screenshot demo data is ready for {$ownerUsername}: " . count($demoUsers) . " friends, " . count($demoPosts) . " public posts, and seeded comments.\n");
} catch (Throwable $exception) {
    mysqli_rollback($conn);
    fwrite(STDERR, 'Seeding failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
