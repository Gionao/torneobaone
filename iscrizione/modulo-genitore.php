<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/auth_capitano.php';
require_once __DIR__.'/../includes/registration_pdf.php';
capitano_session_start_secure(); header('Cache-Control: no-store'); header('Referrer-Policy: no-referrer');
$pdo=db(); $id=0;
try {
    if (!empty($_GET['token'])) {
        $row=get_valid_token($pdo,(string)$_GET['token']);
        if ($row && $row['tipo']==='gestione_iscrizione') $id=(int)$row['id_giocatore'];
    } elseif (is_capitano_logged()) {
        $stmt=$pdo->prepare('SELECT g.id FROM giocatori g JOIN squadre s ON s.id=g.id_squadra WHERE g.id=? AND s.id_capitano=? AND g.stato_iscrizione<>"annullato"'); $stmt->execute([(int)($_GET['id'] ?? 0),$_SESSION['capitano_id']]); $id=(int)$stmt->fetchColumn();
    }
    if (!$id) throw new RegistrationError('Accesso non autorizzato.');
    $stmt=$pdo->prepare("SELECT id FROM autorizzazioni_cartacee WHERE id_giocatore=? AND stato<>'sostituita' ORDER BY id DESC LIMIT 1"); $stmt->execute([$id]); $paperId=(int)$stmt->fetchColumn();
    $pdf=registration_paper_pdf($pdo,$paperId);
    header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="modulo-genitore.pdf"'); header('X-Content-Type-Options: nosniff'); echo $pdf;
} catch (Throwable $e) { http_response_code(403); echo htmlspecialchars(registration_error($e)); }
