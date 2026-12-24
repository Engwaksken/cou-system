-- DAILY WORD READING
-- Run once. It is safe to re-run. Remembers the days on which each member read the Word for Today,
-- so the website and the app can show their week and encourage them to come back. Without it, the
-- "I have read it" button is simply not shown.

CREATE TABLE IF NOT EXISTS member_word_reads (
    member_id INT NOT NULL,
    read_on DATE NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (member_id, read_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
