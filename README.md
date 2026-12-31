# sokoni-api

<<<<<<< HEAD
API de Sokoni , en PHP (>= 8.1) sans framework, organisée comme `api-chiksoft-v2`.
=======
API de Sokoni, en PHP (>= 8.1) sans framework, 
>>>>>>> 74e2faac5248711049cfe2f981ed742056a983f3

## Installation

```
composer install
cp .env.example .env
mysql -u root < database/schema.sql
php database/seed.php "Ma boutique" CODE username CDF
```

Renseigner la base de données et `JWT_SECRET` dans `.env` avant la dernière commande.
Elle crée les devises, unités, permissions et rôles communs, puis la première boutique et son
super administrateur, dont elle affiche le mot de passe.

Base déjà installée : appliquer les nouveaux fichiers de `database/migrations/` dans l'ordre.

Test : `GET http://localhost/duka-api/api`

Vérifier l'installation : `php database/verifier.php http://localhost/duka-api`

Guides : [frontend](docs/API.md), [mise en ligne](docs/MISE_EN_LIGNE.md)

## Structure

```
index.php            Point d'entrée : associe /api/<module> à <module>.php
<module>.php         Routes du module et méthodes HTTP acceptées
src/Controllers/     Vérifie l'accès, lit la requête, appelle le modèle
src/Models/          Règles métier et requêtes SQL
src/Core/            Configuration, connexion BD, routeur, erreurs
src/Middlewares/     Session, permissions et JWT
database/            Schéma, migrations et données de départ
docs/                Guide d'intégration pour le frontend
public/img/          Photos envoyées : dossier à rendre accessible en écriture au serveur web
```

## Routes

Préfixe `/api`. Token à envoyer dans l'en-tête `Authorization: Bearer <token>`.

| Module | Routes |
|---|---|
| `user` | login, logout, me, readAll, readActive, readById, create, update, updatePassword, delete, active, desactive, addRole, removeRole |
| `role` | readAll, readById, create, update, delete, addPermission, removePermission |
| `permission` | readAll |
| `shop` | readAll, readActive, readById, create, update, active, desactive |
| `currency` | readAll, readActive, create, update, active, desactive |
| `exchange_rate` | readAll, readCurrent, create |
| `unit` | readAll, readActive, create, update, active, desactive |
| `category` | readAll, readActive, readById, create, update, delete, active, desactive |
| `product` | readAll, readById, readByBarcode, priceHistory, create, update, uploadImage, deleteImage, delete, restore, active, desactive |
| `product_unit` | create, update, delete |
| `stock` | readAll, readByProduct, movements, adjust |
| `stock_count` | readAll, readById, create, saveItems, removeItem, validate, cancel |
| `supplier` | readAll, readById, accounts, create, update, delete, active, desactive |
| `purchase` | readAll, readById, create, update, order, receive, cancel |
| `purchase_return` | readAll, readById, create |
| `customer` | readAll, readById, credits, create, update, setCreditLimit, delete, active, desactive |
| `payment_method` | readAll, readActive, create, update, active, desactive |
| `cash_session` | current, readAll, readById, open, close |
| `cash_movement` | readAll, create, cancel |
| `sale` | readAll, readById, create |
| `sale_return` | readAll, readById, create |
| `payment` | readAll, readById, payCustomer, paySupplier, cancel |
| `expense_category` | readAll, readActive, create, update, active, desactive |
| `expense` | readAll, readById, create, pay, cancel |
| `dashboard` | summary, evolution, topProducts, expenses |
| `sync` | pull, push, conflicts, resolve, failures, devices, activeDevice, desactiveDevice |

```
POST /api/user/login          {"username": "...", "password": "..."}
POST /api/user/create         {"name": "...", "username": "...", "password": "...", "role_id": 2}
POST /api/shop/create         {"name": "...", "code": "...", "currency_id": 1,
                               "admin": {"name": "...", "username": "...", "password": "..."}}
POST /api/exchange_rate/create {"currency_id": 2, "rate": "2800"}
POST /api/product/create       {"name": "...", "base_unit_id": 1, "selling_price": 500, "purchase_price": 400,
                               "category_id": 1, "sku": "...", "barcode": "...", "min_stock": 10}
POST /api/product_unit/create  {"product_id": 1, "unit_id": 5, "conversion_factor": 24, "selling_price": 11000}
GET  /api/product/readAll?search=sucre&category_id=1&active=1&page=1&limit=50
GET  /api/stock/readAll?low=1
GET  /api/stock/movements?product_id=1&type=loss&date_from=2026-12-01&date_to=2026-12-31
POST /api/stock/adjust         {"product_id": 1, "type": "adjustment_in", "quantity": 2, "product_unit_id": 1, "reason": "Stock initial"}
                               types : adjustment_in, adjustment_out, damage, loss
POST /api/stock_count/saveItems {"id": 1, "items": [{"product_id": 1, "physical_quantity": 47}]}
POST /api/purchase/create      {"supplier_id": 1, "currency_id": 2, "invoice_number": "F-12", "discount": 5, "additional_costs": 20,
                               "items": [{"product_id": 1, "product_unit_id": 1, "quantity": 10, "unit_cost": 4.5}]}
POST /api/purchase/receive     {"id": 1, "due_date": "2027-01-31"}
POST /api/purchase_return/create {"purchase_id": 1, "reason": "Abîmé", "items": [{"purchase_item_id": 1, "quantity": 2}]}
GET  /api/supplier/accounts?unpaid=1&overdue=1
POST /api/cash_session/open    {"currency_id": 1, "opening_amount": 50000}
POST /api/cash_session/close   {"id": 1, "closing_amount": 73500}
POST /api/cash_movement/create {"category": "bank_deposit", "amount": 40000, "currency_id": 1, "description": "Bordereau 123"}
                               contribution, withdrawal, bank_deposit, bank_withdrawal, other_in, other_out
POST /api/sale/create          {"customer_id": 1, "due_date": "2027-01-31", "local_operation_id": "<uuid>",
                               "items": [{"product_id": 1, "quantity": 3}, {"product_id": 1, "product_unit_id": 1, "quantity": 1}],
                               "payments": [{"payment_method_id": 1, "amount": 5000}, {"payment_method_id": 2, "currency_id": 2, "amount": 2}]}
                               client qui donne 20 USD et reçoit 5 USD et le reste en CDF :
                               "payments": [{"payment_method_id": 1, "currency_id": 2, "amount": 20,
                                             "change": [{"currency_id": 2, "amount": 5}, {"currency_id": 1}]}]
POST /api/sale_return/create   {"sale_id": 1, "reason": "Abîmé", "payment_method_id": 1,
                               "items": [{"sale_item_id": 1, "quantity": 1, "is_restockable": false}]}
POST /api/payment/payCustomer  {"customer_credit_id": 1, "payment_method_id": 1, "amount": 2000}
                               "amount" est la somme remise ; "change" la monnaie rendue, sans "amount" elle est calculée :
                               {"customer_credit_id": 1, "payment_method_id": 1, "currency_id": 2, "amount": 5,
                                "allocated_amount": 12000, "change": [{"currency_id": 1}]}
POST /api/payment/paySupplier  {"purchase_id": 1, "payment_method_id": 3, "amount": 100, "currency_id": 2}
POST /api/expense/create       {"expense_category_id": 1, "description": "Loyer de janvier", "amount": 100, "currency_id": 2,
                               "expense_date": "2026-12-28", "payment": {"payment_method_id": 1}}   sans "payment" : à payer plus tard
POST /api/expense/pay          {"id": 1, "payment": {"payment_method_id": 1, "currency_id": 1, "amount": 280000}}
GET  /api/dashboard/summary?date_from=2026-12-01&date_to=2026-12-31      sans dates : du 1er du mois à aujourd'hui
GET  /api/dashboard/evolution?group=day                                  group : day, month
GET  /api/dashboard/topProducts?order=margin&limit=10                    order : amount, quantity, margin
```

## Règles

- `username` est unique dans toute l'application.
- Connexion : 5 essais par compte et 30 en tout, par adresse IP, sur 15 minutes.
- Les dates sont à l'heure de la boutique (`shops.timezone`), quel que soit le réglage du serveur.
- Un utilisateur ne voit que sa boutique et ne donne que des droits qu'il possède.
- `super_admin` gère les boutiques et les devises ; `admin` gère sa propre boutique.
- Prix, crédits et stocks sont dans la devise de référence de la boutique (`shops.currency_id`).
- Ventes, achats, dépenses et paiements portent leur devise et leur taux
  (`exchange_rate` = valeur d'1 unité dans la devise de référence, ex : 1 USD = 2800 CDF).
  Les colonnes `base_*` sont calculées par la base : ne jamais les écrire.
- Le taux d'une opération vient de `ExchangeRate::getRate()` et n'est plus modifié ensuite.
- Un produit a une unité de base (celle du stock) ; `product_unit` ajoute ses conditionnements
  (1 carton = 24 pièces : `conversion_factor` = 24).
- Un code-barres ne désigne qu'un seul produit ou conditionnement dans la boutique.
- Chaque changement de prix d'un produit est historisé. Les prix des conditionnements ne le sont pas.
- La photo d'un produit s'envoie avec `product/uploadImage` (JPEG, PNG ou WebP, 2 Mo et 4000 pixels au maximum).
  L'API ne la réduit pas : c'est au frontend de le faire avant l'envoi.
- Un produit supprimé est seulement masqué, et peut être restauré.
- Les prix d'achat ne sont visibles et modifiables qu'avec la permission `product.cost`.
- Le stock ne change que par `Stock::move()`, qui met à jour le solde et le mouvement dans la même transaction.
- Une sortie sans stock suffisant est refusée, sauf pour une vente déjà faite hors connexion ;
  les écarts ressortent avec `stock/readAll?negative=1`.
- Un inventaire applique l'écart constaté au moment du comptage. Un produit n'est que dans un seul inventaire ouvert.
- Un achat se reçoit en une seule fois ; c'est la réception qui fixe le taux, entre le stock et ouvre la dette.
  Il n'est plus modifiable ensuite : corriger avec un retour.
- `products.purchase_price` est le coût moyen pondéré, remise et frais compris, dans la devise de référence.
  Un retour fournisseur ne le modifie pas.
- Les dettes fournisseurs (`supplier_accounts`) sont dans la devise de l'achat. Un solde négatif est un avoir.
- Les routes `purchase` et `purchase_return` exigent aussi `product.cost`.
- Une vente est validée dès sa création et ne se modifie pas : corriger avec un retour.
- Le prix vient du catalogue ; un autre prix ou une remise exige `sale.discount`.
- La TVA se choisit à chaque vente (`with_tax`). Le taux (`shops.tax_rate`) et la lecture des prix du catalogue
  (`shops.prices_include_tax` : TVA comprise ou ajoutée) sont copiés sur la vente. Remises avant TVA.
  Le tableau de bord est hors TVA. Celle des achats n'est pas gérée.
- Ce qui n'est pas payé devient un crédit : il faut un client et rester sous `credit_limit`
  (devise de référence, 0 = pas de crédit), sauf avec `customer.over_limit`.
- Un paiement supérieur au reste à payer est refusé, sauf si la monnaie rendue est indiquée (`change`, espèces seulement).
- La monnaie est calculée au taux du jour et sort de la caisse ouverte dans sa devise.
  L'écart accepté avec la monnaie due est `shops.change_tolerance` (devise de référence, 0 = monnaie exacte) ;
  il est gardé dans `payments.change_gap`. Somme nette d'un paiement = `payments` - `payment_changes`.
- Un retour client réduit d'abord le crédit, puis rembourse ce qui avait été payé.
- Les espèces (`payment_methods.type` = `cash`) passent par la caisse ouverte de l'utilisateur, dans la devise du paiement.
- Une session de caisse compte une seule devise et appartient à un seul utilisateur.
- `cash_movement` enregistre les entrées et sorties hors vente, achat et dépense. Elles changent la caisse, pas le résultat.
  Une annulation écrit le mouvement inverse, et n'est possible que tant que la caisse est ouverte.
- Une dépense se paie en une seule fois, au taux du jour du paiement. Elle ne se modifie pas : l'annuler
  annule aussi son paiement.
- Tableau de bord, dans la devise de référence : ventes nettes = ventes - retours ; marge = ventes nettes - coût des
  produits vendus ; résultat = marge - dépenses payées - pertes et casse (`damage`, `loss`).
  Les écarts d'inventaire, de change et de monnaie n'y sont pas comptés.
  Coûts, marge, résultat et valeur du stock ne sont renvoyés qu'avec `product.cost`.
- Hors connexion (`sync`), seuls les ventes et les nouveaux clients s'enregistrent. La vente a eu lieu : une règle qui
  la refuserait en ligne (stock, crédit, prix, remise…) devient un écart à vérifier. Dans un modèle, écrire
  `if ($interdit && !$this->tolerate(type, message)) { $this->conflict(message); }`.
- `Model::now()` donne la date réelle de la vente, `ExchangeRate::getRate()` le taux de l'appareil.

## Ajouter un module

1. Créer `src/Models/Exemple.php` et `src/Controllers/ExempleController.php`
2. Créer `exemple.php` à la racine, avec les routes `/api/exemple/...`
3. Déclarer `'/api/exemple' => 'exemple.php'` dans `index.php`
4. Ajouter ses permissions dans `database/seed.php`, puis relancer `php database/seed.php`
