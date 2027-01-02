<?php $flash=$_SESSION['flash']??null; unset($_SESSION['flash']); ?>
<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Connexion · ATESOU Communication</title><link rel="stylesheet" href="<?=h(asset('style.css'))?>"></head>
<body class="login-page"><main class="login-card"><div class="brand-mark">A</div><h1>ATESOU <span>Communication</span></h1><p class="muted">Votre assistant IA intelligent et sécurisé</p>
<?php if($flash): ?><div class="alert"><?=h($flash[1])?></div><?php endif; ?>
<form method="post" action="index.php?action=login"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><label>Identifiant</label><input name="login" autocomplete="username" required autofocus><label>Mot de passe</label><input type="password" name="password" autocomplete="current-password" required><button class="primary full">Se connecter</button></form>
<p class="small muted">Accès réservé aux administrateurs fondateurs ATESOU.</p></main></body></html>
