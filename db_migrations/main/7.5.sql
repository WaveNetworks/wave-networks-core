-- Migration 7.5 for Main Database
-- user.locale: the language to write to this person in when it is not their own request (an alert, a sign-in someone
-- else made). NULL = not known: English. Written by wn_user_locale_save() from the app; read by wn_user_locale().
SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";

ALTER TABLE `user` ADD COLUMN `locale` VARCHAR(20) NULL DEFAULT NULL;
