-- Shares are counted by the price they were bought at, not today's price: a share bought for 20,000
-- before the price rose is still one whole share. This keeps the price on each date, and each member's
-- true share count (worked out from their dated purchases, kept in step as shares change).

-- The price of one share from a date onward (in cents, like the share_price setting). The newest row
-- on or before a purchase date is the price it was bought at.
CREATE TABLE share_prices (
    effective_from DATE NOT NULL,
    price          BIGINT UNSIGNED NOT NULL,
    note           VARCHAR(120) NULL,
    PRIMARY KEY (effective_from)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- Start every SACCO with its current price reaching back to the beginning, so counts work at once.
-- A SACCO whose price has changed adds the earlier prices (and their dates) afterwards.
INSERT INTO share_prices (effective_from, price, note)
SELECT '2000-01-01', ROUND(CAST(NULLIF(`value`, '') AS DECIMAL(18, 2)) * 100), 'Opening price'
FROM settings WHERE `key` = 'share_price' AND NULLIF(`value`, '') IS NOT NULL AND `value` <> '0';

-- How many whole shares each member holds. Kept up to date as shares are bought or sold, and rebuilt
-- from the dated purchase history by bin/rebuild-shares.php.
ALTER TABLE users ADD COLUMN shares_count INT NOT NULL DEFAULT 0 AFTER status;
