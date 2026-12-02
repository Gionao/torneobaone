<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__.'/test_support.php';
regtest_root();
if (!preg_match('/^tb_registration_[a-z0-9_]+$/D',getenv('DB_NAME') ?: '')) throw new RuntimeException('Database fixture non ammesso.');
require dirname(__DIR__,2).'/includes/registration_staff.php';
$pdo=db(); $pdo->exec("SET time_zone='".date('P')."'");
$request=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
try {
    switch ($request['action']) {
        case 'sql':
            $stmt=$pdo->prepare($request['sql']); $stmt->execute($request['params'] ?? []);
            $result=$stmt->columnCount() ? $stmt->fetchAll() : ['changed'=>$stmt->rowCount(),'id'=>$pdo->lastInsertId()]; break;
        case 'person':
            $n=(int)$request['n']; $base=sprintf('ZZZZZZ00A00Z%03d',$n); $cf='';
            foreach (range('A','Z') as $letter) if (registration_valid_codice_fiscale($base.$letter)) { $cf=$base.$letter; break; }
            $result=['nome'=>'Persona '.$n,'cognome'=>'Test sintetico','email'=>'person'.$n.'@example.invalid','telefono'=>'0000000000','data_nascita'=>'2000-01-01','indirizzo'=>'Indirizzo test','codice_fiscale'=>$cf,'accetta_privacy'=>'1','accetta_regolamento'=>'1','accetta_responsabilita'=>'1','accetta_foto'=>'0']; break;
        case 'management_token': $result=create_verification_token($pdo,'gestione_iscrizione',null,(int)$request['id'],null,24); break;
        case 'signup': $result=registration_create_team($pdo,$request['input']); break;
        case 'verify': registration_verify_email($pdo,$request['token']); $result=true; break;
        case 'invite': $result=registration_invite_player($pdo,(int)$request['team'],(int)$request['captain'],$request['input']); break;
        default: throw new RuntimeException('Fixture non ammessa.');
    }
    echo json_encode(['ok'=>true,'result'=>$result],JSON_THROW_ON_ERROR);
} catch (RegistrationError $e) { echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_THROW_ON_ERROR); }
