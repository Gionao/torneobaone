<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/auth_capitano.php';
require_once __DIR__.'/../includes/registration_actions.php';
capitano_session_start_secure(); header('Cache-Control: no-store');
$pdo=db(); $errors=[]; $success=''; $person=null; $paper=null;
$token=trim((string)($_POST['token'] ?? $_GET['token'] ?? ''));
try {
    $access=get_valid_token($pdo,$token);
    if (!$access || $access['tipo']!=='gestione_iscrizione') throw new RegistrationError('Link non valido o scaduto. Chiedi al capitano o allo staff un nuovo riepilogo.');
    $stmt=$pdo->prepare('SELECT * FROM giocatori WHERE id=? AND stato_iscrizione<>"annullato"'); $stmt->execute([$access['id_giocatore']]); $person=$stmt->fetch();
    if (!$person) throw new RegistrationError('Iscrizione non disponibile.');
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!capitano_csrf_verify()) throw new RegistrationError('Token di sicurezza non valido.');
        registration_rate_limit($pdo,'status:'.$person['id'],5,600);
        registration_transaction($pdo,function () use($pdo,$person) {
            if (($_POST['action'] ?? '')==='revoke_photo') registration_revoke_photo($pdo,(int)$person['id']);
            elseif (($_POST['action'] ?? '')==='regenerate_paper' && $person['eta_iscrizione']!==null && (int)$person['eta_iscrizione']<18) {
                [$team,$t]=registration_lock_team($pdo,(int)$person['id_squadra']); registration_assert_open($t,$team);
                $paper=registration_make_paper($pdo,$person,registration_documents($pdo)); registration_invalidate_approval($pdo,(int)$team['id']); registration_refresh_team($pdo,(int)$team['id']); registration_receipt($pdo,$person,$paper['id']);
            } else throw new RegistrationError('Azione non disponibile.');
        });
        registration_dispatch_outbox($pdo); $success='Richiesta completata.';
    }
    $stmt=$pdo->prepare("SELECT * FROM autorizzazioni_cartacee WHERE id_giocatore=? AND stato<>'sostituita' ORDER BY id DESC LIMIT 1"); $stmt->execute([$person['id']]); $paper=$stmt->fetch();
} catch (Throwable $e) { $errors[]=registration_error($e); }
ob_start(); if ($person): ?>
<h2><?= htmlspecialchars($person['nome'].' '.$person['cognome']) ?></h2><p>Stato: <?= htmlspecialchars($person['stato_iscrizione']) ?>.</p>
<?php foreach (registration_latest_consents($pdo,(int)$person['id']) as $code=>$event): ?><p><?= htmlspecialchars($code.': '.$event['valore'].' — documento #'.$event['id_documento']) ?></p><?php endforeach; ?>
<?php if ($paper): ?><p><a class="btn btn-gold" href="<?= SITE_URL ?>/iscrizione/modulo-genitore.php?token=<?= urlencode($token) ?>">Scarica modulo per il genitore</a></p><p>Il genitore puo consegnare il modulo firmato anche tramite WhatsApp agli organizzatori. La validazione compete allo staff.</p><?php endif; ?>
<form method="post"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(capitano_csrf_token()) ?>"><input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>"><button class="btn btn-outline" name="action" value="revoke_photo">Revoca consenso foto e video</button><?php if ($paper): ?> <button class="btn btn-outline" name="action" value="regenerate_paper">Rigenera e reinvia modulo</button><?php endif; ?></form>
<?php endif; $content=ob_get_clean(); $pageTitle='La tua iscrizione'; require __DIR__.'/../shared/registration_page.php';
