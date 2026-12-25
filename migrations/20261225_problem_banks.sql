-- Select the DOJ database, back it up and pause problem writes before applying once.
-- Do not run this on the card-game database. MySQL DDL commits implicitly.
-- Internal problems.id and all foreign keys, submission records, and data paths stay unchanged.
ALTER TABLE problems ADD COLUMN bank_no INT NULL;

-- Preserve existing ordinary URLs, including any historical gaps.
UPDATE problems SET bank_no = id
WHERE bank_no IS NULL AND COALESCE(assigned_to_judger, 'any') <> 'gpu';

-- Only pre-existing GPU rows receive G1, G2, ... in original creation order.
CREATE TEMPORARY TABLE doj_gpu_number_seed (
    seq INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    original_id BIGINT UNSIGNED NOT NULL UNIQUE
);
INSERT INTO doj_gpu_number_seed (original_id)
    SELECT id FROM problems
    WHERE bank_no IS NULL AND assigned_to_judger = 'gpu' ORDER BY id;
UPDATE problems p INNER JOIN doj_gpu_number_seed s ON s.original_id = p.id
    SET p.bank_no = -s.seq;
DROP TEMPORARY TABLE doj_gpu_number_seed;

-- One signed unique key. Ordinary 17 is 17, G17 is -17.
ALTER TABLE problems
    MODIFY COLUMN bank_no INT NOT NULL,
    ADD UNIQUE KEY uq_problems_bank_no (bank_no),
    ADD CONSTRAINT ck_problems_bank_no CHECK (
        bank_no BETWEEN -999999999 AND 999999999 AND bank_no <> 0
        AND ((bank_no < 0) = (COALESCE(assigned_to_judger, 'any') = 'gpu'))
    );

SELECT COUNT(*) AS total, COUNT(DISTINCT bank_no) AS distinct_numbers,
       COALESCE(MAX(IF(bank_no > 0, bank_no, NULL)), 0) + 1 AS next_regular,
       CONCAT('G', COALESCE(-MIN(IF(bank_no < 0, bank_no, NULL)), 0) + 1) AS next_gpu
FROM problems;
