<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Données métier · ATESOU</title><link rel="stylesheet" href="<?=h(asset('style.css'))?>"></head>
<body><main class="questions-page">
<p><a class="primary" href="index.php">← Retour au chat</a></p>
<h1>Données métier</h1>
<p class="muted">Ce que l'application peut lire. Les boutons lisent ces tables en direct.</p>
<?php if($error): ?><div class="alert"><?=h($error)?></div><?php endif; ?>
<?php foreach($databases as $name=>$tables): ?><section class="side-card data-card"><h3><?=h($name)?> · <?=count($tables)?> table(s)</h3>
<?php foreach($tables as $table=>$count): ?><div class="service"><span><?=h($table)?></span><b><?=(int)$count?> colonnes</b></div><?php endforeach; ?></section><?php endforeach; ?>
<section class="side-card data-card"><h3>Copie locale (synchronisation)</h3>
<p>Dernière synchronisation : <?=$lastRun ? h($lastRun['started_at'].' · '.$lastRun['status']) : 'aucune'?></p>
<?php foreach($sources as $s): ?><div class="service"><span><?=h($s['source_schema'].'.'.$s['source_table'])?></span><b><?=(int)$s['row_count']?> lignes · <?=h($s['sync_status'])?></b></div><?php endforeach; ?>
<p class="small muted">La copie sert aux extraits donnés à l'IA. Pour la mettre à jour : php /var/www/bin/knowledge-sync.php</p></section>
</main></body></html>
