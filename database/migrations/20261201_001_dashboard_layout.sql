CREATE TABLE user_dashboard_layouts (
    user_id BIGINT UNSIGNED NOT NULL,
    layout_json TEXT NOT NULL,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_dashboard_layout_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
