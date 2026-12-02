<?php
declare(strict_types=1);
require_once __DIR__.'/../../includes/auth.php';
require_once __DIR__.'/../../includes/registration_staff.php';
require_tournament_operations();
try {
    if ($_SERVER['REQUEST_METHOD']!=='POST' || !csrf_verify()) throw new RegistrationError('Operazione non autorizzata.');
    $id=(int)($_POST['id'] ?? 0); $pdo=db();
    registration_transaction($pdo,function () use($pdo,$id) {
        $stmt=$pdo->prepare('SELECT id_squadra FROM giocatori WHERE id=?'); $stmt->execute([$id]); $teamId=(int)$stmt->fetchColumn();
        [$team]=registration_lock_team($pdo,$teamId); registration_withdraw_locked($pdo,$team,$id); registration_refresh_team($pdo,$teamId);
    });
    $_SESSION['flash']=['type'=>'success','text'=>'Giocatore ritirato; storico conservato.'];
} catch (Throwable $e) { $_SESSION['flash']=['type'=>'error','text'=>registration_error($e)]; }
header('Location: index.php'); exit;
