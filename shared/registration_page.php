<?php $escape=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>
<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer"><title><?= $escape($pageTitle) ?> — <?= $escape(SITE_NAME) ?></title>
<link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/style.css"><link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/admin.css?v=registration-2"><link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/iscrizioni.css"><link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/registration-portal.css?v=workflow-1"></head><body class="registration-form-page"><main class="app-shell"><div class="card-shell"><h1><?= $escape($pageTitle) ?></h1>
<?php foreach ($errors ?? [] as $error): ?><div class="alert alert-error" role="alert"><?= $escape($error) ?></div><?php endforeach; ?>
<?php if (!empty($success)): ?><div class="alert alert-success" role="status"><?= $escape($success) ?></div><?php endif; ?>
<?= $content ?? '' ?>
<p><a href="<?= SITE_URL ?>/capitano/dashboard.php">Area capitano</a> · <a href="<?= SITE_URL ?>/">Torna al sito</a></p>
</div></main></body></html>
