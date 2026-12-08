CREATE DATABASE IF NOT EXISTS deadstock
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;
USE deadstock;

CREATE TABLE roles (
    id      INT         NOT NULL PRIMARY KEY,
    name    VARCHAR(20) NOT NULL UNIQUE
);
INSERT INTO roles (id, name) VALUES
    (1, 'user'),
    (2, 'moderator'),
    (3, 'owner');

CREATE TABLE users (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    username        VARCHAR(30)  NOT NULL UNIQUE,
    email           VARCHAR(190) NOT NULL UNIQUE,
    password_hash   VARCHAR(255) NOT NULL,
    bio             TEXT         NULL,
    avatar          VARCHAR(255) NOT NULL DEFAULT 'default.png',
    role_id         INT          NOT NULL DEFAULT 1,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (role_id) REFERENCES roles(id)
);

CREATE TABLE user_bans (
    user_id    INT          NOT NULL PRIMARY KEY,
    reason     VARCHAR(255) NULL,
    banned_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE posts (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    user_id             INT          NOT NULL,
    filename            VARCHAR(255) NOT NULL,
    title               VARCHAR(150) NOT NULL,
    caption             TEXT         NULL,
    created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    front_pinned_at     DATETIME     NULL,
    profile_pinned_at   DATETIME     NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE likes (
    user_id     INT      NOT NULL,
    post_id     INT      NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, post_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
);

CREATE TABLE comments (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    post_id     INT          NOT NULL,
    user_id     INT          NOT NULL,
    content     VARCHAR(500) NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE follows (
    follower_id     INT      NOT NULL,
    following_id    INT      NOT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (follower_id, following_id),
    FOREIGN KEY (follower_id)  REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (following_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE blocks (
    blocker_id      INT      NOT NULL,
    blocked_id      INT      NOT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (blocker_id, blocked_id),
    FOREIGN KEY (blocker_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (blocked_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE report_reasons (
    id      INT         NOT NULL PRIMARY KEY,
    name    VARCHAR(50) NOT NULL UNIQUE
);
INSERT INTO report_reasons (id, name) VALUES
    (1, 'Spam'),
    (2, 'Counterfeit or fake item'),
    (3, 'Harassment or hate'),
    (4, 'Inappropriate content'),
    (5, 'Other');

CREATE TABLE reports (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    reporter_id     INT          NULL,
    target_user_id  INT          NULL,
    target_post_id  INT          NULL,
    target_comment_id INT        NULL,
    reason_id       INT          NOT NULL,
    details         TEXT         NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_reports_single_target CHECK (
        (target_user_id IS NOT NULL)
        + (target_post_id IS NOT NULL)
        + (target_comment_id IS NOT NULL) = 1
    ),
    UNIQUE KEY uq_reports_reporter_user (reporter_id, target_user_id),
    UNIQUE KEY uq_reports_reporter_post (reporter_id, target_post_id),
    UNIQUE KEY uq_reports_reporter_comment (reporter_id, target_comment_id),
    CONSTRAINT fk_reports_reporter
    FOREIGN KEY (reporter_id) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (reason_id) REFERENCES report_reasons(id),
    FOREIGN KEY (target_user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (target_post_id) REFERENCES posts(id) ON DELETE CASCADE,
    FOREIGN KEY (target_comment_id) REFERENCES comments(id) ON DELETE CASCADE
);

CREATE TABLE action_rate_limits (
    bucket_key       CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    action           VARCHAR(32) NOT NULL,
    window_started_at DATETIME NOT NULL,
    attempt_count    INT UNSIGNED NOT NULL,
    PRIMARY KEY (bucket_key, action),
    KEY idx_action_rate_limits_window (window_started_at)
);

CREATE TABLE moderation_report_checks (
    user_id         INT         NOT NULL,
    category        VARCHAR(20) NOT NULL,
    last_checked_at DATETIME    NOT NULL,
    PRIMARY KEY (user_id, category),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE site_settings (
    setting_key     VARCHAR(50) NOT NULL PRIMARY KEY,
    setting_value   TEXT        NOT NULL
);
INSERT INTO site_settings (setting_key, setting_value) VALUES
    ('description',  ''),
    ('rules',        ''),
    ('contact',      ''),
    ('color_primary',     '#FF5A1F'),
    ('color_secondary',   '#D6FF3F');

CREATE OR REPLACE VIEW post_engagement AS
SELECT posts.id AS post_id,
       (SELECT COUNT(*)
        FROM likes
        WHERE likes.post_id = posts.id) AS like_count,
       (SELECT COUNT(*)
        FROM comments
        JOIN users AS commenters ON commenters.id = comments.user_id
        WHERE comments.post_id = posts.id
          AND NOT EXISTS (
              SELECT 1 FROM user_bans WHERE user_id = commenters.id
          )) AS comment_count
FROM posts;

CREATE OR REPLACE VIEW comment_feed AS
SELECT comments.id,
       comments.post_id,
       comments.user_id,
       comments.content,
       comments.created_at,
       posts.user_id AS post_user_id,
       posts.title,
       post_users.username AS post_username,
       comment_users.username,
       comment_users.avatar
FROM comments
JOIN posts ON posts.id = comments.post_id
JOIN users AS post_users ON post_users.id = posts.user_id
JOIN users AS comment_users ON comment_users.id = comments.user_id
WHERE NOT EXISTS (
          SELECT 1 FROM user_bans WHERE user_id = post_users.id
      )
  AND NOT EXISTS (
          SELECT 1 FROM user_bans WHERE user_id = comment_users.id
      );
