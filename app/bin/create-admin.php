<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/../src/bootstrap.php';
function hidden_input(string $label): string {
    echo $label;
    $stty = shell_exec('stty -g 2>/dev/null');
    if ($stty) shell_exec('stty -echo');
    $value = trim((string)fgets(STDIN));
    if ($stty) { shell_exec('stty '.escapeshellarg(trim($stty))); echo PHP_EOL; }
    return $value;
}
$name=trim((string)readline('Nom affiché : '));
$login=trim((string)readline('Identifiant de connexion : '));
$password=hidden_input('Mot de passe (12 caractères minimum) : ');
if($name===''||$login===''||strlen($password)<12) { fwrite(STDERR,"Informations invalides.\n"); exit(1); }
$hash=password_hash($password,PASSWORD_DEFAULT);
$stmt=db()->prepare('INSERT INTO users(display_name,login,password_hash,role,active) VALUES(?,?,?,"admin",1)');
$stmt->execute([$name,$login,$hash]);
echo "Administrateur créé : ".$login.PHP_EOL;
