-- Numero del capitano, separato dai nove giocatori della rosa.
ALTER TABLE squadre ADD COLUMN numero_maglia_capitano TINYINT UNSIGNED NULL DEFAULT NULL AFTER id_capitano;
