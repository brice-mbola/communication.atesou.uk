<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Données métier · ATESOU</title><link rel="stylesheet" href="<?=h(asset('style.css'))?>"></head>
<body><main class="questions-page">
<p><a class="primary" href="index.php">← Retour au chat</a></p>
<h1>Données métier</h1>
<p class="muted">Tables lues en direct, en lecture seule. Aucune copie n'est conservée.</p>
<?php if($error): ?><div class="alert"><?=h($error)?></div><?php endif; ?>
<?php foreach($databases as $name=>$tables): ?><section class="side-card data-card"><h3><?=h($name)?> · <?=count($tables)?> table(s)</h3>
<?php foreach($tables as $table=>$count): ?><div class="service"><span><?=h($table)?></span><b><?=(int)$count?> colonnes</b></div><?php endforeach; ?></section><?php endforeach; ?>
</main></body></html>
