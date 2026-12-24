-- "AMEN" ON THE WORD, PRAYERS AND SERVICE SUMMARIES
-- Run once. It is safe to re-run. Members can say Amen to today's Word, a prayer or a service summary;
-- everyone sees how many did, never who. Without this table the Amen button is simply not shown.

CREATE TABLE IF NOT EXISTS member_amens (
    item_type VARCHAR(20) NOT NULL,
    item_key VARCHAR(40) NOT NULL,
    member_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (item_type, item_key, member_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
