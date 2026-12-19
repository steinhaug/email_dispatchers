ALTER TABLE mail_log MODIFY category ENUM('transactional','internal','broadcast') NOT NULL;
UPDATE mail_log SET category='broadcast', updated_at=updated_at WHERE `function`='broadcast' AND category<>'broadcast';
