<?php $flash=$_SESSION['flash']??null; unset($_SESSION['flash']); ?>
<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Questions rapides · ATESOU</title><link rel="stylesheet" href="<?=h(asset('style.css'))?>"></head>
<body><main class="questions-page">
<p><a class="primary" href="index.php">← Retour au chat</a></p>
<h1>Questions rapides</h1>
<p class="muted">Ces boutons sont visibles par tous les administrateurs. L'ordre suit le numéro, du plus petit au plus grand.</p>
<?php if($flash): ?><div class="alert"><?=h($flash[1])?></div><?php endif; ?>
<?php foreach(array_merge($questions, [['id'=>0,'label'=>'','prompt'=>'','position'=>100]]) as $q): ?>
<form class="side-card question-form" method="post" action="index.php?action=questions">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="id" value="<?=(int)$q['id']?>">
<h3><?=$q['id'] ? h($q['label']) : 'Nouvelle question'?></h3>
<label>Titre du bouton<input name="label" maxlength="60" required value="<?=h($q['label'])?>"></label>
<label>Question envoyée<textarea name="prompt" maxlength="1000" rows="2" required><?=h($q['prompt'])?></textarea></label>
<label>Ordre<input type="number" name="position" min="0" max="999" value="<?=(int)$q['position']?>"></label>
<div><button class="primary" name="do" value="save"><?=$q['id'] ? 'Enregistrer' : 'Ajouter'?></button>
<?php if($q['id']): ?> <button class="primary" name="do" value="delete" formnovalidate onclick="return confirm('Supprimer cette question ?')">Supprimer</button><?php endif; ?></div>
</form>
<?php endforeach; ?>
</main></body></html>
