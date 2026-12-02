-- Eseguire dopo 20261105_registration_workflow.sql e 20261201_team_settings.sql.
-- Una tantum: prima controllare lo schema e provare su copia isolata.
-- La precedente migrazione legacy aggiungeva sostituisce_id senza il relativo FK.
SET @tb_has_replacement_fk = (SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='giocatori' AND COLUMN_NAME='sostituisce_id' AND REFERENCED_TABLE_NAME='giocatori');
SET @tb_replacement_sql = IF(@tb_has_replacement_fk=0, 'ALTER TABLE giocatori ADD CONSTRAINT fk_giocatori_sostituisce FOREIGN KEY (sostituisce_id) REFERENCES giocatori(id) ON DELETE SET NULL', 'SELECT 1');
PREPARE tb_replacement_stmt FROM @tb_replacement_sql;
EXECUTE tb_replacement_stmt;
DEALLOCATE PREPARE tb_replacement_stmt;
ALTER TABLE tornei ADD COLUMN iscrizioni_chiuse TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE squadre ADD COLUMN iscrizione_eccezione_fino DATETIME NULL DEFAULT NULL;
ALTER TABLE giocatori
  ADD COLUMN id_capitano_account INT UNSIGNED NULL DEFAULT NULL,
  ADD COLUMN eta_iscrizione TINYINT UNSIGNED NULL DEFAULT NULL,
  ADD COLUMN identita_verificata_at DATETIME NULL DEFAULT NULL,
  ADD COLUMN identita_verificata_da INT UNSIGNED NULL DEFAULT NULL,
  ADD UNIQUE KEY uq_giocatori_capitano_account (id_capitano_account),
  ADD CONSTRAINT fk_giocatori_capitano_account FOREIGN KEY (id_capitano_account) REFERENCES capitani(id) ON DELETE SET NULL;
ALTER TABLE documenti ADD COLUMN sha256 CHAR(64) CHARACTER SET ascii NULL DEFAULT NULL;
ALTER TABLE token_verifica MODIFY COLUMN tipo ENUM('email_verifica','reset_password','invito_giocatore','consenso_genitore','gestione_iscrizione') NOT NULL;
ALTER TABLE autorizzazioni_cartacee
  ADD COLUMN dati_hash CHAR(64) CHARACTER SET ascii NULL DEFAULT NULL,
  ADD COLUMN foto_consentita TINYINT(1) NULL DEFAULT NULL,
  ADD COLUMN canale_ricezione VARCHAR(20) NULL DEFAULT NULL;

-- Workflow iscrizioni: inviti eccezionali e invio email dopo il commit.
CREATE TABLE IF NOT EXISTS `inviti_squadra` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `id_torneo` TINYINT UNSIGNED NOT NULL,
  `email` VARCHAR(190) NOT NULL,
  `token_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `creato_da` INT UNSIGNED NOT NULL,
  `scadenza` DATETIME NOT NULL,
  `usato_at` DATETIME NULL,
  `invalidato_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_inviti_squadra_token` (`token_hash`),
  KEY `idx_inviti_squadra_email` (`id_torneo`,`email`),
  CONSTRAINT `fk_inviti_squadra_torneo` FOREIGN KEY (`id_torneo`) REFERENCES `tornei` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_inviti_squadra_staff` FOREIGN KEY (`creato_da`) REFERENCES `admin` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `iscrizioni_outbox` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `destinatario` VARCHAR(190) NOT NULL,
  `oggetto` VARCHAR(190) NOT NULL,
  `corpo` MEDIUMTEXT NOT NULL,
  `id_cartaceo` BIGINT UNSIGNED NULL,
  `stato` ENUM('in_attesa','invio','inviata','errore') NOT NULL DEFAULT 'in_attesa',
  `tentativi` INT UNSIGNED NOT NULL DEFAULT 0,
  `ultimo_errore` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `inviata_at` DATETIME NULL,
  KEY `idx_iscrizioni_outbox_stato` (`stato`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `iscrizioni_rate_limit` (
  `chiave` CHAR(64) CHARACTER SET ascii PRIMARY KEY,
  `tentativi` INT UNSIGNED NOT NULL DEFAULT 1,
  `finestra` DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TRIGGER IF EXISTS trg_giocatori_max_nove_insert;
DROP TRIGGER IF EXISTS trg_giocatori_max_nove_update;
DROP TRIGGER IF EXISTS trg_giocatori_max_dieci_insert;
DROP TRIGGER IF EXISTS trg_giocatori_max_dieci_update;
DELIMITER //
CREATE TRIGGER `trg_giocatori_max_dieci_insert`
BEFORE INSERT ON `giocatori`
FOR EACH ROW
BEGIN
  DECLARE player_count INT UNSIGNED DEFAULT 0;
  IF NEW.`stato_iscrizione` <> 'annullato' THEN
    SELECT COUNT(*) INTO player_count FROM `giocatori` WHERE `id_squadra` = NEW.`id_squadra` AND `stato_iscrizione` <> 'annullato';
    IF player_count >= 10 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Una squadra puo avere al massimo 10 partecipanti attivi';
    END IF;
  END IF;
END//
CREATE TRIGGER `trg_giocatori_max_dieci_update`
BEFORE UPDATE ON `giocatori`
FOR EACH ROW
BEGIN
  DECLARE player_count INT UNSIGNED DEFAULT 0;
  IF NEW.`stato_iscrizione` <> 'annullato' AND (NEW.`id_squadra` <> OLD.`id_squadra` OR OLD.`stato_iscrizione` = 'annullato') THEN
    SELECT COUNT(*) INTO player_count FROM `giocatori` WHERE `id_squadra` = NEW.`id_squadra` AND `id` <> OLD.`id` AND `stato_iscrizione` <> 'annullato';
    IF player_count >= 10 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Una squadra puo avere al massimo 10 partecipanti attivi';
    END IF;
  END IF;
END//
DELIMITER ;
