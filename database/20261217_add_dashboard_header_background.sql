ALTER TABLE user_backgrounds
    MODIFY COLUMN region ENUM('messages', 'profile_cover', 'profile_posts', 'dashboard_feed', 'dashboard_header') NOT NULL,
    MODIFY COLUMN linked_region ENUM('messages', 'profile_cover', 'profile_posts', 'dashboard_feed', 'dashboard_header') DEFAULT NULL;
