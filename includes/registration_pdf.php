<?php
declare(strict_types=1);
require_once __DIR__ . '/registration_workflow.php';
require_once dirname(__DIR__) . '/vendor/autoload.php';

function registration_paper_pdf(PDO $pdo, int $paperId): string
{
    $stmt=$pdo->prepare('SELECT a.*,g.nome,g.cognome,g.data_nascita,g.codice_fiscale,g.email,g.telefono,g.indirizzo,g.stato_iscrizione,s.nome AS squadra FROM autorizzazioni_cartacee a JOIN giocatori g ON g.id=a.id_giocatore JOIN squadre s ON s.id=g.id_squadra WHERE a.id=?');
    $stmt->execute([$paperId]); $p=$stmt->fetch();
    if (!$p || $p['stato']==='sostituita' || $p['stato_iscrizione']==='annullato' || !$p['dati_hash'] || !hash_equals($p['dati_hash'],registration_player_hash($p))) throw new RegistrationError('Modulo non disponibile per i dati correnti.');
    $pdf=new FPDF('P','mm','A4'); $pdf->SetMargins(18,16,18); $pdf->SetAutoPageBreak(true,16); $pdf->AddPage();
    $text=static function (string $text, bool $heading=false) use($pdf): void {
        $pdf->SetFont('Helvetica',$heading ? 'B' : '',$heading ? 13 : 10);
        $pdf->MultiCell(0,$heading ? 7 : 5,iconv('UTF-8','Windows-1252//TRANSLIT',$text));
    };
    $pdf->SetTextColor(22,45,65); $text('Autorizzazione partecipante minorenne',true);
    $pdf->SetTextColor(0,0,0); $text('Torneo di Baone - Modulo da compilare e firmare a cura del genitore o tutore.'); $pdf->Ln(3);
    $text('Partecipante',true);
    foreach (['nome'=>'Nome','cognome'=>'Cognome','data_nascita'=>'Data di nascita','codice_fiscale'=>'Codice fiscale','squadra'=>'Squadra','email'=>'Email','telefono'=>'Telefono','indirizzo'=>'Indirizzo'] as $key=>$label) $text($label.': '.$p[$key]);
    $pdf->Ln(3); $text('Genitore o tutore',true);
    foreach (['Nome e cognome','Codice fiscale','Indirizzo','Telefono / email'] as $label) { $text($label.': __________________________________________________'); $pdf->Ln(3); }
    $text('Dichiaro di esercitare la responsabilita genitoriale o la tutela del partecipante sopra indicato.'); $pdf->Ln(2);
    $text('Documenti allegati e dichiarazioni',true);
    $docs=json_decode($p['versioni_documenti'],true,512,JSON_THROW_ON_ERROR);
    foreach (['privacy','regolamento','responsabilita'] as $code) $text('[ ] Ho letto e accetto: '.$docs[$code]['nome'].' (versione '.$docs[$code]['versione'].').');
    $text('Autorizzo la partecipazione del minorenne al torneo secondo i documenti allegati.'); $pdf->Ln(2);
    $text('Foto e video (facoltativo):  [ ] Acconsento    [ ] Non acconsento'); $pdf->Ln(3);
    $text('Luogo e data: __________________   Firma: __________________________'); $pdf->Ln(3);
    $text('Consegnare il modulo firmato all’organizzazione, anche tramite WhatsApp. Non allegare copie di documenti d’identita. La validazione compete allo staff.');
    $pdf->Ln(2); $text('Riferimento: '.$p['riferimento']);
    if ($pdf->GetY()>250) $pdf->AddPage();
    $grid=(new Com\Tecnick\Barcode\Barcode())->getBarcodeObj('QRCODE,M',ADMIN_PATH.'/iscrizioni/partecipante.php?r='.$p['riferimento'])->getGridArray();
    $y=$pdf->GetY()+2; $size=24/count($grid); $pdf->SetFillColor(0,0,0);
    foreach ($grid as $row=>$cells) foreach ($cells as $column=>$bit) if ((string)$bit==='1') $pdf->Rect(18+$column*$size,$y+$row*$size,$size,$size,'F');
    return $pdf->Output('S');
}
