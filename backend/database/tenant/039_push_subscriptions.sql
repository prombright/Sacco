-- Devices that have turned on push alerts (a short notice on the phone even when the app is closed).
-- One row per browser/device per member. The endpoint is the browser's push address; p256dh and
-- auth are the keys the message is encrypted to. endpoint_hash keeps it unique without a long index.
CREATE TABLE push_subscriptions (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id       INT UNSIGNED NOT NULL,
    endpoint      TEXT NOT NULL,
    endpoint_hash CHAR(64) NOT NULL,
    p256dh        VARCHAR(140) NOT NULL,
    auth          VARCHAR(48) NOT NULL,
    user_agent    VARCHAR(190) NULL,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at  DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_endpoint (endpoint_hash),
    KEY idx_user (user_id),
    CONSTRAINT fk_push_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
