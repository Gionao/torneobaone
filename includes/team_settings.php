<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

function team_settings_open(?string $start, ?DateTimeImmutable $now = null): bool
{
    $now ??= new DateTimeImmutable('now', new DateTimeZone('Europe/Rome'));
    return !$start || $now < new DateTimeImmutable($start, new DateTimeZone('Europe/Rome'));
}

function team_captain_can_edit(PDO $pdo, array $team): bool
{
    if (!empty($team['id_torneo'])) {
        $stmt = $pdo->prepare('SELECT data_inizio FROM tornei WHERE id = ?');
        $stmt->execute([$team['id_torneo']]);
    } else {
        $stmt = $pdo->query('SELECT data_inizio FROM tornei WHERE attivo = 1 ORDER BY id DESC LIMIT 1');
    }
    return team_settings_open($stmt->fetchColumn() ?: null);
}

function team_jersey_number(mixed $value): ?int
{
    if ($value === '' || $value === null) return null;
    if (!is_scalar($value) || !preg_match('/^[1-9][0-9]?$/D', (string) $value)) {
        throw new RuntimeException('Il numero di maglia deve essere compreso tra 1 e 99.');
    }
    return (int) $value;
}

function team_check_number(PDO $pdo, int $teamId, ?int $number, int $playerId = 0): void
{
    if ($number === null) return;
    $stmt = $pdo->prepare('SELECT id FROM giocatori WHERE id_squadra = ? AND numero_maglia = ? AND id <> ? AND stato_iscrizione<>"annullato" LIMIT 1');
    $stmt->execute([$teamId, $number, $playerId]);
    $cap = $pdo->prepare('SELECT s.id FROM squadre s WHERE s.id = ? AND s.numero_maglia_capitano = ? AND NOT EXISTS (SELECT 1 FROM giocatori g WHERE g.id=? AND g.id_capitano_account=s.id_capitano)');
    $cap->execute([$teamId, $number, $playerId]);
    if ($stmt->fetchColumn() || $cap->fetchColumn()) {
        throw new RuntimeException('Numero di maglia già assegnato nella squadra.');
    }
}

function team_save_numbers(PDO $pdo, array $team, array $values): void
{
    $captain = team_jersey_number($values['capitano'] ?? '');
    $stmt = $pdo->prepare('SELECT id FROM giocatori WHERE id_squadra = ? AND id_capitano_account IS NULL AND stato_iscrizione<>"annullato" FOR UPDATE');
    $stmt->execute([$team['id']]);
    $numbers = [];
    if ($captain !== null) $numbers[] = $captain;
    $players = [];
    foreach ($stmt->fetchAll() as $row) {
        $number = team_jersey_number($values[$row['id']] ?? '');
        if ($number !== null && in_array($number, $numbers, true)) {
            throw new RuntimeException('Ogni numero di maglia deve essere unico nella squadra, incluso il capitano.');
        }
        if ($number !== null) $numbers[] = $number;
        $players[$row['id']] = $number;
    }
    $pdo->prepare('UPDATE squadre SET numero_maglia_capitano = ? WHERE id = ?')->execute([$captain, $team['id']]);
    $pdo->prepare('UPDATE giocatori SET numero_maglia=? WHERE id_squadra=? AND id_capitano_account IS NOT NULL')->execute([$captain,$team['id']]);
    $update = $pdo->prepare('UPDATE giocatori SET numero_maglia = ? WHERE id = ? AND id_squadra = ?');
    foreach ($players as $id => $number) $update->execute([$number, $id, $team['id']]);
}

function team_logo_upload(array $file): ?string
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) return null;
    if ($error !== UPLOAD_ERR_OK || ($file['size'] ?? 0) > 2 * 1024 * 1024) {
        throw new RuntimeException('Carica un logo PNG, JPG o WebP di massimo 2 MB.');
    }
    $tmp = $file['tmp_name'] ?? '';
    if (!is_uploaded_file($tmp)) throw new RuntimeException('Caricamento del logo non valido.');
    $info = @getimagesize($tmp);
    $extensions = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    if (!$info || !isset($extensions[$mime]) || ($info['mime'] ?? '') !== $mime) {
        throw new RuntimeException('Il logo deve essere un’immagine PNG, JPG o WebP.');
    }
    $directory = dirname(__DIR__) . '/uploads/team-logos';
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new RuntimeException('Impossibile creare la cartella dei loghi.');
    }
    $name = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($tmp, $directory . '/' . $name)) {
        throw new RuntimeException('Impossibile salvare il logo. Riprova.');
    }
    return SITE_URL . '/uploads/team-logos/' . $name;
}
