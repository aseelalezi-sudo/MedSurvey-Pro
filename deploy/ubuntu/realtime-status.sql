-- Aggregate metrics only. Run with a restricted account against the verified application database.
SELECT COUNT(*) AS depth,
       COALESCE(GREATEST(0, UNIX_TIMESTAMP()-MIN(created_at)), 0) AS oldest_seconds,
       COUNT(CASE WHEN reserved_at IS NOT NULL THEN 1 END) AS reserved,
       COUNT(CASE WHEN attempts > 0 THEN 1 END) AS retried
  FROM jobs WHERE queue='medsurvey-live';

SELECT COUNT(*) AS failed_total,
       COUNT(CASE WHEN failed_at >= CURRENT_TIMESTAMP - INTERVAL 5 MINUTE THEN 1 END) AS failed_5m
  FROM failed_jobs WHERE queue='medsurvey-live' AND connection='database';
