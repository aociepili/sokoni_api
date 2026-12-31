<?php
require_once __DIR__ . '/vendor/autoload.php';

use App\Core\Configuration;
use App\Core\HttpException;
use App\Core\ResponseCode;

// Les erreurs vont dans le journal du serveur, jamais dans la réponse
ini_set('display_errors', '0');
ini_set('log_errors', '1');
set_exception_handler([App\Core\ErrorHandler::class, 'handle']);

// ---- Origines autorisées (CORS_ORIGINS dans .env) ---- //
$origins = array_filter(array_map('trim', explode(',', Configuration::env('CORS_ORIGINS'))));
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (!$origins) {
    header("Access-Control-Allow-Origin: *");
} else {
    header("Vary: Origin");
    if (in_array($origin, $origins, true)) {
        header("Access-Control-Allow-Origin: $origin");
    }
}
header("Access-Control-Max-Age: 600");
header("Access-Control-Expose-Headers: Retry-After");
header("X-Content-Type-Options: nosniff");
header("Cache-Control: no-store");
header_remove("X-Powered-By");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

if ($_SERVER["REQUEST_METHOD"] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Un mot de passe ou un token ne doit jamais circuler en clair
$https = ($_SERVER['HTTPS'] ?? 'off') !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
if (Configuration::isProduction() && !$https) {
    throw new HttpException("Connexion HTTPS obligatoire", ResponseCode::HTTP_FORBIDDEN);
}

// ---- Détection du chemin réellement demandé ---- //
$requestUri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// Détecter automatiquement le dossier du projet
$basePath = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');

// Nettoyer la route
$uri = ($basePath !== '' && strpos($requestUri, $basePath) === 0)
    ? substr($requestUri, strlen($basePath))
    : $requestUri;
$uri = rtrim($uri, '/');

// ---- Définition des routes ---- //
$routes = [
    '/api/shop'          => 'shop.php',
    '/api/user'          => 'user.php',
    '/api/role'          => 'role.php',
    '/api/permission'    => 'permission.php',
    '/api/currency'      => 'currency.php',
    '/api/exchange_rate' => 'exchange_rate.php',
    '/api/category'      => 'category.php',
    '/api/unit'          => 'unit.php',
    '/api/product'       => 'product.php',
    '/api/product_unit'  => 'product_unit.php',
    '/api/stock'         => 'stock.php',
    '/api/stock_count'   => 'stock_count.php',
    '/api/supplier'      => 'supplier.php',
    '/api/purchase'      => 'purchase.php',
    '/api/purchase_return' => 'purchase_return.php',
    '/api/customer'      => 'customer.php',
    '/api/payment_method' => 'payment_method.php',
    '/api/cash_session'  => 'cash_session.php',
    '/api/cash_movement' => 'cash_movement.php',
    '/api/sale'          => 'sale.php',
    '/api/sale_return'   => 'sale_return.php',
    '/api/payment'       => 'payment.php',
    '/api/expense'       => 'expense.php',
    '/api/expense_category' => 'expense_category.php',
    '/api/dashboard'     => 'dashboard.php',
    '/api/sync'          => 'sync.php',
];

// ---- Matching propre ---- //
foreach ($routes as $route => $file) {
    if ($uri === $route || strpos($uri, $route . '/') === 0) {
        require __DIR__ . "/$file";
        exit;
    }
}

// ---- Accueil ---- //
if ($uri === '/api') {
    require __DIR__ . '/home.php';
    exit;
}

// ---- Route non trouvée ---- //
http_response_code(404);
echo json_encode(['error' => 'Route non trouvée']);
