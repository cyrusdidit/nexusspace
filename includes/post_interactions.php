<?php

declare(strict_types=1);

require_once __DIR__ . '/post_media.php';
require_once __DIR__ . '/output.php';

function postInteractionTimestamp(string $value): string
{
    $date = new DateTimeImmutable($value);
    $today = new DateTimeImmutable('today');
    if ($date->format('Y-m-d') === $today->format('Y-m-d')) return 'Today at ' . $date->format('H:i');
    if ($date->format('Y-m-d') === $today->modify('-1 day')->format('Y-m-d')) return 'Yesterday at ' . $date->format('H:i');
    return $date->format('M j, Y') . ' at ' . $date->format('H:i');
}

function loadPostInteractions(mysqli $conn, array $postIds, int $viewerId): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $postIds), static fn (int $id): bool => $id > 0)));
    if (!$ids) return [];
    $result = [];
    foreach ($ids as $id) $result[$id] = ['comments' => []];

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $statement = mysqli_prepare($conn, "SELECT c.id, c.post_id, c.user_id, c.parent_id, c.content, c.created_at, c.edited_at, c.deleted_at, c.pinned_at, u.username, u.avatar_path FROM post_comments c JOIN users u ON u.id = c.user_id WHERE c.post_id IN ({$placeholders}) AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = c.user_id) OR (b.blocker_id = c.user_id AND b.blocked_id = ?)) ORDER BY c.created_at, c.id");
    $parameters = [...$ids, $viewerId, $viewerId];
    $types = str_repeat('i', count($parameters));
    $bindArguments = [$statement, $types];
    foreach ($parameters as &$parameter) $bindArguments[] = &$parameter;
    unset($parameter);
    call_user_func_array('mysqli_stmt_bind_param', $bindArguments);
    mysqli_stmt_execute($statement);
    $comments = mysqli_stmt_get_result($statement);
    $byPost = [];
    while ($comment = mysqli_fetch_assoc($comments)) $byPost[(int) $comment['post_id']][] = $comment;
    mysqli_stmt_close($statement);
    foreach ($byPost as $postId => $commentsForPost) {
        $topLevel = [];
        $replies = [];
        foreach ($commentsForPost as $comment) {
            if ($comment['parent_id'] === null) $topLevel[] = $comment;
            else $replies[(int) $comment['parent_id']][] = $comment;
        }
        usort($topLevel, static function (array $a, array $b): int {
            if ($a['pinned_at'] && $b['pinned_at']) return strcmp($a['pinned_at'], $b['pinned_at']);
            if ($a['pinned_at']) return -1;
            if ($b['pinned_at']) return 1;
            return ((int) $a['id']) <=> ((int) $b['id']);
        });
        foreach ($topLevel as &$comment) $comment['replies'] = $replies[(int) $comment['id']] ?? [];
        unset($comment);
        $result[$postId]['comments'] = $topLevel;
    }
    return $result;
}

function renderPostComment(array $comment, int $viewerId, int $postOwnerId, string $assetPrefix, bool $reply = false): void
{
    $deleted = $comment['deleted_at'] !== null;
    if ($deleted && $viewerId !== $postOwnerId) {
        if (!$reply && !empty($comment['replies'])) {
            ?><div class="post-comment-replies is-orphaned" data-profile-style="comment.replies-thread"><?php foreach ($comment['replies'] as $child) renderPostComment($child, $viewerId, $postOwnerId, $assetPrefix, true); ?></div><?php
        }
        return;
    }
    $avatar = safeLocalAvatarPath(is_string($comment['avatar_path'] ?? null) ? $comment['avatar_path'] : null, $assetPrefix);
    $name = htmlspecialchars($comment['username'], ENT_QUOTES, 'UTF-8');
    ?>
    <article class="post-comment<?= $reply ? ' is-reply' : '' ?><?= $comment['pinned_at'] ? ' is-pinned' : '' ?><?= $deleted ? ' is-deleted' : '' ?>" data-profile-style="comment.card" data-comment-id="<?= (int) $comment['id'] ?>">
        <header data-profile-style="comment.header">
            <span class="post-avatar" data-profile-style="comment.avatar" aria-hidden="true"><span><?= htmlspecialchars(mb_strtoupper(mb_substr($comment['username'], 0, 1)), ENT_QUOTES, 'UTF-8') ?></span><?php if ($avatar): ?><img src="<?= htmlspecialchars($avatar, ENT_QUOTES, 'UTF-8') ?>" alt="" loading="lazy"><?php endif; ?></span>
            <strong data-profile-style="comment.author"><?= $name ?></strong>
            <time data-profile-style="comment.timestamp" datetime="<?= htmlspecialchars(str_replace(' ', 'T', $comment['created_at']), ENT_QUOTES, 'UTF-8') ?>"><?= postInteractionTimestamp($comment['created_at']) ?></time>
            <?php if ($comment['pinned_at']): ?><span class="post-comment-pinned" data-profile-style="comment.pinned">Pinned</span><?php endif; ?>
        </header>
        <p data-profile-style="comment.body" data-comment-content><?= $deleted ? '<em>Comment deleted</em>' : htmlspecialchars($comment['content'], ENT_QUOTES, 'UTF-8') ?><?php if (!$deleted && $comment['edited_at']): ?> <small>(edited)</small><?php endif; ?></p>
        <?php if ($deleted): ?>
            <div class="post-comment-actions" data-profile-style="comment.actions"><button type="button" data-profile-style="comment.purge-control" data-comment-purge>Remove</button></div>
        <?php else: ?>
            <div class="post-comment-actions" data-profile-style="comment.actions">
                <?php if (!$reply): ?><button type="button" data-profile-style="comment.reply-control" data-comment-reply>Reply</button><?php endif; ?>
                <?php if ((int) $comment['user_id'] === $viewerId): ?><button type="button" data-profile-style="comment.edit-control" data-comment-edit>Edit</button><button type="button" data-profile-style="comment.delete-control" data-comment-delete>Delete</button><?php endif; ?>
                <?php if (!$reply && $postOwnerId === $viewerId): ?><button type="button" data-profile-style="comment.pin-control" data-comment-pin><?= $comment['pinned_at'] ? 'Unpin' : 'Pin' ?></button><?php endif; ?>
            </div>
            <form class="post-comment-edit" data-profile-style="comment.edit-form" data-comment-edit-form hidden>
                <textarea data-character-limit="1000" required data-profile-style="comment.edit-field"><?= htmlspecialchars($comment['content'], ENT_QUOTES, 'UTF-8') ?></textarea>
                <span class="comment-character-count" data-comment-character-count aria-label="<?= mb_strlen($comment['content'], 'UTF-8') ?> of 1000 characters"><?= mb_strlen($comment['content'], 'UTF-8') ?>/1000</span>
                <button type="submit" data-profile-style="comment.save-control">Save</button><button type="button" data-profile-style="comment.cancel-control" data-comment-edit-cancel>Cancel</button>
            </form>
            <?php if (!$reply): ?>
                <form class="post-reply-form" data-profile-style="comment.reply-form" data-comment-reply-form hidden>
                    <input type="hidden" name="parent_id" value="<?= (int) $comment['id'] ?>">
                    <textarea name="content" data-character-limit="1000" placeholder="Write a reply..." required data-profile-style="comment.reply-field"></textarea>
                    <span class="comment-character-count" data-comment-character-count aria-label="0 of 1000 characters">0/1000</span>
                    <button type="submit" data-profile-style="comment.reply-submit">Reply</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
        <?php if (!$reply && !empty($comment['replies'])): ?><div class="post-comment-replies" data-profile-style="comment.replies-thread"><?php foreach ($comment['replies'] as $child) renderPostComment($child, $viewerId, $postOwnerId, $assetPrefix, true); ?></div><?php endif; ?>
    </article>
    <?php
}

function renderPostInteractions(array $post, array $interaction, int $viewerId, string $assetPrefix = '', bool $allowPostPin = false): void
{
    $postId = (int) $post['id'];
    $ownerId = (int) $post['user_id'];
    $comments = $interaction['comments'] ?? [];
    $commentCount = 0;
    foreach ($comments as $comment) {
        if ($comment['deleted_at'] === null || $ownerId === $viewerId) $commentCount++;
        foreach ($comment['replies'] ?? [] as $reply) {
            if ($reply['deleted_at'] === null || $ownerId === $viewerId) $commentCount++;
        }
    }
    $version = substr(hash('sha256', json_encode([$post['title'] ?? '', $post['content'] ?? '', $post['media'] ?? [$post['media_path'] ?? null, $post['media_type'] ?? null], $post['edited_at'] ?? null, $post['pinned_at'] ?? null, $post['pinned_post_count'] ?? 0, $interaction])), 0, 16);
    ?>
    <div class="post-interactions" data-profile-style="post.interactions" data-post-interactions data-post-version="<?= $version ?>">
        <?php if ($ownerId === $viewerId): ?><div class="post-owner-actions" data-profile-style="post.owner-actions"><?php if ($allowPostPin): $isPinned = !empty($post['pinned_at']); $pinLimitReached = !$isPinned && (int) ($post['pinned_post_count'] ?? 0) >= 3; ?><button type="button" data-post-pin-toggle aria-pressed="<?= $isPinned ? 'true' : 'false' ?>"<?= $pinLimitReached ? ' disabled title="You can pin up to three posts."' : '' ?>><?= $isPinned ? 'Unpin' : 'Pin' ?></button><?php endif; ?><button type="button" data-profile-style="post.edit-control" data-post-edit>Edit</button><button type="button" data-profile-style="post.delete-control" data-post-delete>Delete</button></div><?php endif; ?>
        <div class="post-action-bar" data-profile-style="post.action-bar">
            <?php if ($commentCount > 0): ?><button type="button" data-profile-style="post.comment-control" data-comments-toggle aria-expanded="false" aria-controls="post-comments-<?= $postId ?>"><span data-comments-toggle-label>View comments</span></button><?php endif; ?>
            <button type="button" data-profile-style="comment.open-control" data-comment-compose-open aria-controls="post-comment-form-<?= $postId ?>">Comment</button>
        </div>
        <form id="post-comment-form-<?= $postId ?>" class="post-comment-form" data-profile-style="comment.composer" data-post-comment-form hidden>
            <textarea name="content" data-character-limit="1000" placeholder="Write a comment..." required data-profile-style="comment.composer-field"></textarea>
            <span class="comment-character-count" data-comment-character-count aria-label="0 of 1000 characters">0/1000</span>
            <button type="submit" data-profile-style="comment.composer-submit">Post</button>
            <button type="button" data-profile-style="comment.cancel-control" data-comment-compose-cancel aria-label="Cancel comment" title="Cancel">&times;</button>
        </form>
        <p class="post-interaction-status" data-profile-style="comment.status" data-post-interaction-status role="status" hidden></p>
        <div id="post-comments-<?= $postId ?>" class="post-comments" data-profile-style="comment.list" data-post-comments hidden>
            <?php foreach ($comments as $comment) renderPostComment($comment, $viewerId, $ownerId, $assetPrefix); ?>
        </div>
    </div>
    <?php
}

function renderLivePostCard(array $post, array $interaction, int $viewerId, string $context): void
{
    $profileContext = $context === 'profile';
    $assetPrefix = $profileContext ? '../' : '';
    $profileLink = $profileContext ? 'profile.php?id=' : 'pages/profile.php?id=';
    $owned = (int) $post['user_id'] === $viewerId;
    $avatar = safeLocalAvatarPath(is_string($post['avatar_path'] ?? null) ? $post['avatar_path'] : null, $assetPrefix);
    ?>
    <article id="post-<?= (int) $post['id'] ?>" class="post-card<?= $owned ? ' is-owned' : '' ?>" data-profile-style="post.card" data-post-card data-post-id="<?= (int) $post['id'] ?>" data-post-created="<?= htmlspecialchars($post['created_at'], ENT_QUOTES, 'UTF-8') ?>" data-post-pinned="<?= !empty($post['pinned_at']) ? 'true' : 'false' ?>"<?= $profileContext && $owned ? ' data-profile-post-pins' : '' ?>>
        <header class="post-header" data-profile-style="post.header">
            <a class="post-author" data-profile-style="post.author" href="<?= $profileLink . (int) $post['user_id'] ?>">
                <span class="post-avatar" data-profile-style="post.avatar" aria-hidden="true"><span><?= htmlspecialchars(mb_strtoupper(mb_substr($post['username'], 0, 1)), ENT_QUOTES, 'UTF-8') ?></span><?php if ($avatar): ?><img src="<?= htmlspecialchars($avatar, ENT_QUOTES, 'UTF-8') ?>" alt="" loading="lazy"><?php endif; ?></span>
                <span><?= htmlspecialchars($post['username'], ENT_QUOTES, 'UTF-8') ?></span>
            </a>
            <div class="post-meta" data-profile-style="post.metadata"><time datetime="<?= htmlspecialchars(str_replace(' ', 'T', $post['created_at']), ENT_QUOTES, 'UTF-8') ?>"><?= postInteractionTimestamp($post['created_at']) ?></time><?php if (!empty($post['edited_at'])): ?> &middot; <span data-post-edited>Edited</span><?php endif; ?><?php if ($owned): ?> &middot; <span data-post-visibility-label><?= $post['visibility'] === 'public' ? 'Public' : 'Friends Only' ?></span><?php endif; ?></div>
        </header>
        <?php if (($post['title'] ?? '') !== ''): ?><h3 class="post-title" data-profile-style="post.title" data-post-title><?= htmlspecialchars($post['title'], ENT_QUOTES, 'UTF-8') ?></h3><?php endif; ?>
        <p class="post-content" data-profile-style="post.body" data-post-content><?= htmlspecialchars($post['content'], ENT_QUOTES, 'UTF-8') ?></p>
        <?php renderPostMedia($post, $assetPrefix, $owned); ?>
        <?php if ($owned) renderPostEditForm($post); ?>
        <?php renderPostInteractions($post, $interaction, $viewerId, $assetPrefix, $profileContext && $owned); ?>
    </article>
    <?php
}
