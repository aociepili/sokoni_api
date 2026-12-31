<?php
/**
 * Données de départ. Peut être relancé sans risque, par exemple après l'ajout de permissions.
 *
 *   php database/seed.php                                      devises, unités, permissions et rôles communs
 *   php database/seed.php "Ma boutique" CODE username CDF      crée aussi la première boutique et son super admin
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Database;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Models\Role;
use App\Models\User;

$currencies = [
    ['CDF', 'Franc congolais', 'FC'],
    ['USD', 'Dollar américain', '$'],
];

// nom, abréviation, type
$units = [
    ['Pièce', 'pc', 'quantité'],
    ['Douzaine', 'dz', 'quantité'],
    ['Paquet', 'pqt', 'emballage'],
    ['Boîte', 'bte', 'emballage'],
    ['Carton', 'ctn', 'emballage'],
    ['Casier', 'cas', 'emballage'],
    ['Sac', 'sac', 'emballage'],
    ['Kilogramme', 'kg', 'poids'],
    ['Gramme', 'g', 'poids'],
    ['Litre', 'l', 'volume'],
    ['Mètre', 'm', 'longueur'],
];

// slug => [nom, module, réservée au super admin]
$permissions = [
    'shop.manage'          => ['Gérer toutes les boutiques', 'shop', true],
    'shop.update'          => ['Modifier sa boutique', 'shop', false],
    'currency.manage'      => ['Gérer les devises', 'currency', true],
    'exchange_rate.create' => ['Enregistrer un taux de change', 'currency', false],
    'user.read'            => ['Voir les utilisateurs', 'user', false],
    'user.create'          => ['Créer un utilisateur', 'user', false],
    'user.update'          => ['Modifier un utilisateur', 'user', false],
    'user.delete'          => ['Supprimer un utilisateur', 'user', false],
    'role.read'            => ['Voir les rôles et permissions', 'role', false],
    'role.manage'          => ['Gérer les rôles', 'role', false],
    'unit.manage'          => ['Gérer les unités', 'product', true],
    'category.manage'      => ['Gérer les catégories', 'product', false],
    'product.read'         => ['Voir le catalogue', 'product', false],
    'product.cost'         => ["Voir et modifier les prix d'achat", 'product', false],
    'product.create'       => ['Créer un produit', 'product', false],
    'product.update'       => ['Modifier un produit et ses prix', 'product', false],
    'product.delete'       => ['Supprimer un produit', 'product', false],
    'stock.read'           => ['Voir le stock et ses mouvements', 'stock', false],
    'stock.adjust'         => ['Ajuster le stock', 'stock', false],
    'stock.count'          => ['Faire un inventaire', 'stock', false],
    'stock.validate'       => ['Valider ou annuler un inventaire', 'stock', false],
    'supplier.read'        => ['Voir les fournisseurs et leurs dettes', 'purchase', false],
    'supplier.manage'      => ['Gérer les fournisseurs', 'purchase', false],
    'purchase.read'        => ['Voir les achats', 'purchase', false],
    'purchase.create'      => ['Créer, modifier et annuler un achat', 'purchase', false],
    'purchase.receive'     => ['Réceptionner un achat', 'purchase', false],
    'purchase.return'      => ['Retourner des produits au fournisseur', 'purchase', false],
    'customer.read'        => ['Voir les clients et leurs crédits', 'customer', false],
    'customer.manage'      => ['Gérer les clients', 'customer', false],
    'customer.credit'      => ['Fixer la limite de crédit', 'customer', false],
    'customer.over_limit'  => ['Vendre au-delà de la limite de crédit', 'customer', false],
    'sale.read'            => ['Voir les ventes', 'sale', false],
    'sale.create'          => ['Vendre', 'sale', false],
    'sale.discount'        => ['Changer un prix ou accorder une remise', 'sale', false],
    'sale.return'          => ['Enregistrer un retour client', 'sale', false],
    'payment.read'         => ['Voir les paiements', 'payment', false],
    'payment.receive'      => ['Encaisser le crédit d\'un client', 'payment', false],
    'payment.disburse'     => ['Payer un fournisseur', 'payment', false],
    'payment.cancel'       => ['Annuler un paiement', 'payment', false],
    'payment_method.manage' => ['Gérer les modes de paiement', 'payment', false],
    'cash.use'             => ['Ouvrir et fermer sa caisse', 'cash', false],
    'cash.movement'        => ['Enregistrer un apport, un retrait ou un dépôt', 'cash', false],
    'cash.manage'          => ['Voir et fermer toutes les caisses', 'cash', false],
    'expense.read'         => ['Voir les dépenses', 'expense', false],
    'expense.create'       => ['Enregistrer et payer une dépense', 'expense', false],
    'expense.cancel'       => ['Annuler une dépense', 'expense', false],
    'expense_category.manage' => ['Gérer les catégories de dépenses', 'expense', false],
    'sync.manage'          => ['Vérifier les ventes faites hors connexion et gérer les appareils', 'sync', false],
    'dashboard.read'       => ['Voir le tableau de bord', 'dashboard', false],
];

$conn = (new Database())->getConnection();
$conn->beginTransaction();
$run = function (string $sql, array $params) use ($conn) {
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    return $stmt;
};

foreach ($currencies as $currency) {
    $run("INSERT INTO currencies (code, name, symbol) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE code = code", $currency);
}
foreach ($units as $unit) {
    $run("INSERT INTO units (name, abbreviation, type) SELECT ?, ?, ? FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM units WHERE name = ? OR abbreviation = ?)", [...$unit, $unit[0], $unit[1]]);
}
foreach ($permissions as $slug => [$name, $module]) {
    $run("INSERT INTO permissions (slug, name, module) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), module = VALUES(module)", [$slug, $name, $module]);
}
foreach ([Role::SUPER_ADMIN => 'Super administrateur', Role::ADMIN => 'Administrateur'] as $slug => $name) {
    $run("INSERT INTO roles (name, slug) SELECT ?, ? FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM roles WHERE slug = ? AND shop_id IS NULL)", [$name, $slug, $slug]);
    foreach ($permissions as $permission => [, , $superOnly]) {
        if ($slug === Role::SUPER_ADMIN || !$superOnly) {
            $run(
                "INSERT IGNORE INTO role_permissions (role_id, permission_id)
                 SELECT r.id, p.id FROM roles r JOIN permissions p WHERE r.slug = ? AND r.shop_id IS NULL AND p.slug = ?",
                [$slug, $permission]
            );
        }
    }
}

if ($argc > 1) {
    if ($argc !== 5) {
        exit("Usage : php database/seed.php \"Ma boutique\" CODE username CDF\n");
    }
    [, $shopName, $code, $username, $currencyCode] = $argv;

    $currencyId = $run("SELECT id FROM currencies WHERE code = ?", [strtoupper($currencyCode)])->fetchColumn();
    if (!$currencyId) {
        exit("Devise inconnue : $currencyCode\n");
    }
    $password = bin2hex(random_bytes(6));
    $run("INSERT INTO shops (name, code, currency_id) VALUES (?, ?, ?)", [$shopName, $code, $currencyId]);
    (new User())->createInShop(
        (int) $conn->lastInsertId(),
        (new Role())->getCommonId(Role::SUPER_ADMIN),
        ['name' => $username, 'username' => $username, 'password' => $password]
    );
    echo "Boutique $code créée. Connexion : $username / $password (à changer après la première connexion)\n";
}
// Boutiques créées avant l'ajout des modes de paiement ou des catégories de dépenses, ou à l'instant
foreach ($conn->query("SELECT id FROM shops WHERE id NOT IN (SELECT shop_id FROM payment_methods)")->fetchAll() as $shop) {
    (new PaymentMethod())->createDefaults((int) $shop['id']);
}
foreach ($conn->query("SELECT id FROM shops WHERE id NOT IN (SELECT shop_id FROM expense_categories)")->fetchAll() as $shop) {
    (new ExpenseCategory())->createDefaults((int) $shop['id']);
}
$conn->commit();
echo "Données de départ enregistrées\n";
