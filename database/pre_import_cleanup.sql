-- Run once on the server BEFORE importing a full phpMyAdmin dump that included routines.
-- Safe on Hostinger / shared MySQL (no DEFINER needed).

DROP PROCEDURE IF EXISTS `sp_resequence_all_ids`;
