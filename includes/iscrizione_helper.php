<?php
// includes/iscrizione_helper.php

declare(strict_types=1);

require_once __DIR__ . '/registration_workflow.php';

function get_active_torneo_start_date(PDO $pdo): ?string
{
    $stmt = $pdo->query('SELECT data_inizio FROM tornei WHERE attivo = 1 ORDER BY id DESC LIMIT 1');
    $row = $stmt->fetch();
    return $row['data_inizio'] ?? null;
}

function is_minorenne(?string $dataNascita, ?string $dataInizio): bool
{
    if (empty($dataNascita)) {
        return false;
    }
    $dataInizio = $dataInizio ?: date('Y-m-d');

    try {
        $birth = new DateTimeImmutable($dataNascita);
        $start = new DateTimeImmutable($dataInizio);
        $diff = $start->diff($birth);
        return (int) $diff->format('%y') < 18;
    } catch (Exception $e) {
        return false;
    }
}

function ricalcola_stato_pagamento(PDO $pdo, int $idSquadra): void
{
    $stmt = $pdo->prepare('SELECT quota_iscrizione FROM squadre WHERE id = ? LIMIT 1');
    $stmt->execute([$idSquadra]);
    $squadra = $stmt->fetch();
    if (!$squadra) {
        return;
    }

    $quota = (float) ($squadra['quota_iscrizione'] ?? 0);
    $sumStmt = $pdo->prepare('SELECT COALESCE(SUM(importo), 0) AS totale FROM transazioni WHERE id_squadra = ? AND stato = "confermata"');
    $sumStmt->execute([$idSquadra]);
    $totale = (float) ($sumStmt->fetchColumn() ?: 0);

    if ($totale <= 0.0) {
        $stato = 'non_pagato';
    } elseif ($totale < $quota) {
        $stato = 'parziale';
    } else {
        $stato = 'pagato';
    }

    $upd = $pdo->prepare('UPDATE squadre SET stato_pagamento = ? WHERE id = ?');
    $upd->execute([$stato, $idSquadra]);
    registration_refresh_team($pdo,$idSquadra);
}

function ricalcola_stato_squadra(PDO $pdo, int $idSquadra): void
{
    registration_refresh_team($pdo,$idSquadra);
}

function avanza_stato_giocatore(PDO $pdo, int $idGiocatore): void
{
    registration_refresh_player($pdo,$idGiocatore);
    $stmt=$pdo->prepare('SELECT id_squadra FROM giocatori WHERE id=?'); $stmt->execute([$idGiocatore]);
    if ($id=$stmt->fetchColumn()) registration_refresh_team($pdo,(int)$id);
}

function registra_consenso(PDO $pdo, string $codiceDocumento, string $soggetto, int $idSoggetto, string $ip, string $userAgent): void
{
    $stmt = $pdo->prepare('SELECT d.id FROM documenti d JOIN tipi_documento t ON t.id = d.id_tipo WHERE t.codice = ? ORDER BY d.versione DESC LIMIT 1');
    $stmt->execute([$codiceDocumento]);
    $idDocumento = $stmt->fetchColumn();
    if (!$idDocumento) {
        return;
    }
    $colonna = in_array($soggetto, ['id_capitano', 'id_giocatore', 'id_genitore'], true) ? $soggetto : null;
    if ($colonna === null) {
        return;
    }
    $sql = 'INSERT INTO consensi (id_documento, ' . $colonna . ', concesso, ip_address, user_agent) '
        . 'SELECT ?, ?, 1, ?, ? WHERE NOT EXISTS '
        . '(SELECT 1 FROM consensi WHERE id_documento = ? AND ' . $colonna . ' = ?)';
    $pdo->prepare($sql)->execute([(int) $idDocumento, $idSoggetto, $ip ?: null, substr($userAgent, 0, 255), (int) $idDocumento, $idSoggetto]);
}

function etichetta_stato_iscrizione(string $stato): string
{
    return [
        'completo' => 'Iscrizione confermata', 'in_attesa_genitore' => 'In attesa del genitore',
        'email_da_verificare' => 'Email da verificare', 'invitato' => 'Invito inviato',
        'non_registrato' => 'Da completare', 'annullato' => 'Annullato',
    ][$stato] ?? ucfirst(str_replace('_', ' ', $stato));
}

function etichetta_stato_pagamento(string $stato): string
{
    return ['non_pagato' => 'Da pagare', 'parziale' => 'Pagamento parziale', 'pagato' => 'Pagato'][$stato] ?? ucfirst(str_replace('_', ' ', $stato));
}
