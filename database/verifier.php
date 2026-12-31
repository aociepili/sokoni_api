<?php
/**
 * Contrôle une installation avant et après sa mise en ligne. Ne modifie rien.
 *
 *   php database/verifier.php                              configuration et base de données
 *   php database/verifier.php https://api.exemple.com      vérifie aussi le site, vu de l'extérieur
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
$root = dirname(__DIR__);
$errors = 0;
$check = function (string $label, bool $ok, string $help = '', bool $blocking = true) use (&$errors): bool {
    $errors += !$ok && $blocking ? 1 : 0;
    echo ($ok ? '[ ok ]    ' : ($blocking ? '[ERREUR]  ' : '[à voir]  ')) . $label . ($ok || $help === '' ? '' : " -> $help") . "\n";
    return $ok;
};

echo "-- Serveur\n";
$check('PHP ' . PHP_VERSION, PHP_VERSION_ID >= 80100, 'PHP 8.1 au minimum');
foreach (['pdo_mysql', 'json', 'iconv'] as $extension) {
    $check("Extension $extension", extension_loaded($extension), "à activer dans php.ini");
}
if (!$check('Dossier vendor', is_file("$root/vendor/autoload.php"), 'lancer composer install --no-dev')) {
    exit(1);
}
require_once "$root/vendor/autoload.php";

use App\Core\Configuration;
use App\Core\Database;

$production = Configuration::isProduction();
$images = "$root/public/img";
$check('Dossier public/img accessible en écriture', is_writable($images), "l'utilisateur du serveur web doit pouvoir y écrire");

echo "-- Configuration (.env)\n";
$check('Fichier .env', is_file("$root/.env"), 'copier .env.example', false);
$check('APP_ENV=production', $production, 'normal en local, obligatoire en ligne', false);
$check('JWT_SECRET', strlen(Configuration::env('JWT_SECRET')) >= 32, 'au moins 32 caractères aléatoires');
$check("Compte de base de données dédié, avec mot de passe", Configuration::env('DB_USER') !== 'root' && Configuration::env('DB_PASS') !== '', 'ne pas utiliser root', $production);
$origins = array_filter(array_map('trim', explode(',', Configuration::env('CORS_ORIGINS'))));
$check('CORS_ORIGINS', (bool) $origins, 'adresse du frontend à déclarer', $production);
foreach ($origins as $origin) {
    $check("Origine $origin", (bool) preg_match('#^https?://[^/\s]+$#', $origin), 'forme attendue : https://app.exemple.com, sans / à la fin');
}

echo "-- Base de données\n";
try {
    $conn = (new Database())->getConnection();
    $check('Connexion à ' . Configuration::env('DB_NAME') . ' (' . $conn->query("SELECT VERSION()")->fetchColumn() . ')', true);

    // Tables et colonnes de schema.sql absentes de la base : migrations oubliées
    $expected = [];
    preg_match_all('/CREATE TABLE (\w+) \((.*?)\n\) ENGINE/s', str_replace("\r\n", "\n", file_get_contents("$root/database/schema.sql")), $tables, PREG_SET_ORDER);
    foreach ($tables as [, $table, $body]) {
        preg_match_all('/^    ([a-z_]+) [A-Z]/m', $body, $columns);
        foreach ($columns[1] as $column) {
            $expected[] = "$table.$column";
        }
    }
    $actual = $conn->query("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()")->fetchAll(PDO::FETCH_COLUMN);
    $missing = array_diff($expected, $actual);
    $check('Structure à jour (' . count($tables) . ' tables)', !$missing, 'migrations à appliquer, il manque : ' . implode(', ', array_slice($missing, 0, 5)));

    preg_match_all("/^    '([a-z_]+\.[a-z_]+)' *=> \[/m", file_get_contents("$root/database/seed.php"), $slugs);
    $known = $missing ? $slugs[1] : $conn->query("SELECT slug FROM permissions")->fetchAll(PDO::FETCH_COLUMN);
    $check('Permissions à jour', !array_diff($slugs[1], $known), 'relancer php database/seed.php');
} catch (Throwable $e) {
    $check('Base de données', false, $e->getMessage());
}

if (isset($argv[1])) {
    $url = rtrim($argv[1], '/');
    echo "-- Site $url\n";
    $get = function (string $path, array $headers = []) use ($url): array {
        $http_response_header = [];
        $body = @file_get_contents("$url/$path", false, stream_context_create([
            'http' => ['ignore_errors' => true, 'timeout' => 10, 'follow_location' => 0, 'header' => implode("\r\n", $headers)]
        ]));
        return [(int) substr($http_response_header[0] ?? '', 9, 3), (string) $body, implode("\n", $http_response_header)];
    };
    [$code] = $get('api');
    if ($check("L'API répond", $code === 200, "code $code reçu : adresse, certificat ou réécriture d'URL (mod_rewrite, AllowOverride All)")) {
        $check('HTTPS', str_starts_with($url, 'https://'), 'obligatoire en ligne', $production);
        foreach (['.env', '.git/config', 'composer.json', 'README.md', 'database/schema.sql', 'vendor/autoload.php', 'src/Core/Database.php', 'public/img/'] as $path) {
            [$code] = $get($path);
            $check("$path est protégé", in_array($code, [403, 404], true), "code $code : le .htaccess n'est pas pris en compte");
        }
        // Un token faux doit arriver jusqu'à l'API, qui le juge invalide
        [, $body] = $get('api/user/me', ['Authorization: Bearer x']);
        $check("L'en-tête Authorization arrive à PHP", str_contains($body, 'invalide'), 'voir CGIPassAuth ou SetEnvIf dans la configuration du serveur');
        [, , $headers] = $get('api', ['Origin: https://origine-inconnue.invalid']);
        $check('Origine inconnue refusée', !preg_match('/^Access-Control-Allow-Origin:/mi', $headers), 'renseigner CORS_ORIGINS', $production);
    }
}
echo $errors ? "\n$errors erreur(s) à corriger\n" : "\nAucune erreur\n";
exit($errors ? 1 : 0);
