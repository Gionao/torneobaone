<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/db.php';
$stmt=db()->prepare('SELECT sha256 FROM documenti WHERE id=?'); $stmt->execute([(int)($_GET['id'] ?? 0)]); $hash=$stmt->fetchColumn();
if (!$hash || !preg_match('/^[a-f0-9]{64}$/D',$hash) || !is_file($path=__DIR__.'/../storage/registration-documents/'.$hash.'.pdf')) { http_response_code(404); exit('Documento non disponibile.'); }
header('Content-Type: application/pdf'); header('X-Content-Type-Options: nosniff'); header('Content-Disposition: inline; filename="documento.pdf"'); readfile($path);
