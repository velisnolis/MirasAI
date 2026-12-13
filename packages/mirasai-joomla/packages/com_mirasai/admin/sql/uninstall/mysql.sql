--
-- MirasAI — drop the layout snapshots on uninstall
--

DROP TABLE IF EXISTS `#__mirasai_layout_snapshots`;
DELETE FROM `#__user_profiles` WHERE `profile_key` = 'mirasai.access' OR `profile_key` LIKE 'mirasai.change.%';
