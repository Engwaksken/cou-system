-- DAILY PRAYER TIME REMINDERS
-- Back up the database first, then run this file once. It is safe to re-run.
-- Each member's prayer times, shared by the website popup, the app and phone notifications.
-- A missing row means the defaults: 6:30 am and 8:00 pm every day, with the popup on.
-- Phone notifications also need database/member_notifications.sql and cron/member_notifications.php.
-- Without this table no prayer reminders are shown.

CREATE TABLE IF NOT EXISTS member_prayer_reminders (
    member_id INT NOT NULL PRIMARY KEY,
    popup TINYINT(1) NOT NULL DEFAULT 1,
    times VARCHAR(60) NOT NULL DEFAULT '06:30,20:00',
    days VARCHAR(13) NOT NULL DEFAULT '0,1,2,3,4,5,6',
    last_slot CHAR(16) NULL,
    snooze_until DATETIME NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
