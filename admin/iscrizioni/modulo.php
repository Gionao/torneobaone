<?php
declare(strict_types=1);
require_once __DIR__.'/../../includes/auth.php';
require_once __DIR__.'/../../includes/registration_pdf.php';
require_tournament_operations(); header('Cache-Control: no-store');
try { $pdf=registration_paper_pdf(db(),(int)($_GET['id'] ?? 0)); header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="modulo-genitore.pdf"'); header('X-Content-Type-Options: nosniff'); echo $pdf; }
catch (Throwable $e) { http_response_code(404); echo htmlspecialchars(registration_error($e)); }
