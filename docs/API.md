# API DukaLangu : guide d'intégration frontend

Pour les designers et développeurs du frontend web. Les réponses montrées viennent de l'API elle-même ;
certaines sont raccourcies (`…`).

**Sommaire**
1. [Démarrer](#1-démarrer)
2. [Conventions](#2-conventions)
3. [Erreurs](#3-erreurs)
4. [Permissions et affichage](#4-permissions-et-affichage)
5. [Écrans proposés](#5-écrans-proposés)
6. [Parcours principaux](#6-parcours-principaux)
7. [Statuts et libellés](#7-statuts-et-libellés)
8. [Référence des routes](#8-référence-des-routes)
9. [Ce que l'API ne fait pas encore](#9-ce-que-lapi-ne-fait-pas-encore)

## 1. Démarrer

| | |
|---|---|
| Adresse locale | `http://localhost/duka-api/api` |
| Format | JSON, en UTF-8 |
| Authentification | `Authorization: Bearer <token>` sur toutes les routes, sauf `user/login` |
| Durée du token | 8 heures, sans renouvellement : il faut se reconnecter |
| CORS | ouvert à toutes les origines en local ; en production, seulement aux adresses déclarées par le responsable de l'API |

Mettez l'adresse dans une variable d'environnement du frontend : elle changera en production.
Demandez un compte de test au responsable de l'API.

### Connexion

```
POST /api/user/login
{"username": "...", "password": "..."}
```

Le champ s'appelle `username`, même si l'identifiant est une adresse email.

```json
{
  "message": "Connexion réussie",
  "token": "eyJ…",
  "data": {
    "id": 1, "shop_id": 1, "name": "Grace", "username": "…", "email": null, "phone": null, "avatar": null,
    "is_active": 1, "last_login_at": "2026-12-28 16:05:28",
    "roles": [{"id": 1, "name": "Super administrateur", "slug": "super_admin"}],
    "permissions": ["cash.use", "customer.read", "sale.create", "…"]
  }
}
```

Au rechargement de la page, `GET user/me` renvoie le contenu de `data`, avec les droits à jour.
`POST user/logout` rend le token inutilisable.

### Client HTTP prêt à copier

```js
const API = 'http://localhost/duka-api/api'; // à lire dans une variable d'environnement

export class ApiError extends Error {
  constructor(status, message) { super(message); this.status = status; }
}

// api('product/readAll', { query: { search: 'coca', page: 1 } })
// api('customer/create', { body: { name: 'Jean' } })
// body accepte aussi un FormData, pour les photos
export async function api(route, { query, body, token = localStorage.getItem('token') } = {}) {
  const qs = query ? '?' + new URLSearchParams(query) : '';
  const isForm = body instanceof FormData;
  const res = await fetch(`${API}/${route}${qs}`, {
    method: body === undefined ? 'GET' : 'POST',
    headers: {
      ...(!isForm && { 'Content-Type': 'application/json' }),
      ...(token && { Authorization: `Bearer ${token}` }),
    },
    body: body === undefined || isForm ? body : JSON.stringify(body),
  });
  const data = await res.json();
  if (res.ok) return data;

  // 401 avec un token : la session est terminée
  if (token && res.status === 401) {
    localStorage.removeItem('token');
    window.location.assign('/login');
  }
  throw new ApiError(res.status, data.message ?? data.error);
}
```

`logout` n'a pas de données à envoyer, mais c'est une route `POST` : `api('user/logout', { body: {} })`.

## 2. Conventions

**Adresses.** Toujours `/api/<module>/<action>`. L'identifiant n'est jamais dans le chemin : il s'envoie dans
l'URL (`?id=1`) ou dans le JSON (`{"id": 1}`).

**Méthodes HTTP.** `GET` pour lire et `POST` pour écrire fonctionnent partout. `PUT` et `DELETE` sont aussi
acceptés là où c'est logique (`update`, `delete`…), mais jamais obligatoires.

**Trois formes de listes et de réponses.**

| Forme | Contenu | Signalée dans la référence par |
|---|---|---|
| Liste simple | `{"size": 3, "data": […]}` | *liste* |
| Liste paginée | `{"size": 50, "total": 132, "page": 1, "limit": 50, "data": […]}` | *paginée* |
| Fiche | l'objet directement, sans `data` | *fiche* |

- Pagination : `page` et `limit` (50 par défaut, 200 au maximum). Nombre de pages = `ceil(total / limit)`.
- Une création répond **201** avec `{"message": "…", "id": 12}`. Une modification répond **200** avec `{"message": "…"}`.
- `message` est en français et peut être affiché tel quel.

**Modifications.** `update` ne change que les champs envoyés. Envoyer `""` ou `null` vide un champ facultatif.

**Nombres.** Montants, quantités, prix et taux arrivent en **texte** (`"10000.00"`), pour ne perdre aucune
décimale. Certains compteurs aussi (`sale_count`). Convertissez avec `Number()` avant de calculer ou de comparer.
À l'envoi, un nombre ou un texte convient, avec un point décimal et sans séparateur de milliers : `1500.5`.

| Type | Décimales |
|---|---|
| Montants | 2 |
| Quantités | 3 |
| Prix et coûts unitaires, conversions | 4 |
| Taux de change | 10 |

**Booléens.** Reçus sous la forme `1` ou `0`. À l'envoi, `true`/`false` et `1`/`0` sont acceptés.

**Dates.** À l'envoi : `AAAA-MM-JJ`. En réponse : `AAAA-MM-JJ` ou `AAAA-MM-JJ HH:MM:SS`, à l'heure
de la boutique (`timezone` dans `shop/readById`), sans fuseau : affichez-la telle quelle, sans la convertir. Dans les filtres, `date_from` et `date_to` sont inclus.

**Identifiants.** N'écrivez jamais un identifiant en dur (devise, unité, mode de paiement, catégorie, rôle) :
il change d'une installation à l'autre. Chargez la liste et cherchez par `code`, `type` ou `slug`.

**Devises.** La boutique a une devise de référence (`currency_id` et `currency_code` dans `shop/readById`).

- Prix du catalogue, limites de crédit et tableau de bord sont dans cette devise.
- Ventes, achats, paiements et dépenses ont leur propre devise : affichez toujours le champ `currency` à côté du montant.
- `exchange_rate` est la valeur d'1 unité dans la devise de référence (1 USD = 2800 CDF donne `2800`).
- Les champs `base_*` sont les mêmes montants dans la devise de référence, pour les totaux et comparaisons.
- N'additionnez jamais des montants de devises différentes.

```js
const money = (amount, currency) =>
  new Intl.NumberFormat('fr-FR', { style: 'currency', currency }).format(Number(amount));
```

## 3. Erreurs

Le corps est `{"message": "…"}`. Seule exception : un module inconnu répond `{"error": "Route non trouvée"}`.
Il n'y a qu'un message à la fois, sans indication du champ : prévoyez une zone d'erreur en haut du formulaire,
et contrôlez les champs obligatoires avant l'envoi.

| Code | Sens | Dans l'interface |
|---|---|---|
| 400 | JSON mal formé | Erreur de développement |
| 401 | Non connecté, token expiré, session fermée ou mot de passe incorrect | Aller à la connexion (sauf si on y est déjà : afficher le message) |
| 403 | Droit manquant, ou compte inactif à la connexion | Afficher le message, sans déconnecter |
| 404 | Élément introuvable, ou d'une autre boutique | « Introuvable », retour à la liste |
| 405 | Mauvaise méthode HTTP | Erreur de développement |
| 409 | Refusé par une règle : stock insuffisant, limite de crédit, caisse fermée, doublon… | Afficher le message et garder la saisie |
| 422 | Champ manquant ou invalide | Afficher le message dans le formulaire |
| 429 | Trop d'essais de connexion : 5 par compte, sur 15 minutes | Afficher le message et bloquer le bouton. L'en-tête `Retry-After` donne l'attente en secondes |
| 500 | Erreur du serveur | Message général et bouton « Réessayer » |

## 4. Permissions et affichage

Utilisez le tableau `permissions` reçu à la connexion pour afficher ou cacher menus et boutons.
Ne vous basez pas sur le nom du rôle : chaque boutique crée les siens. L'API vérifie de toute façon chaque appel.

```js
const can = (permission) => user.permissions.includes(permission);
```

| Domaine | Permissions |
|---|---|
| Ventes | `sale.read` voir · `sale.create` vendre · `sale.discount` changer un prix ou faire une remise · `sale.return` retour client |
| Caisse | `cash.use` ouvrir et fermer sa caisse · `cash.movement` apport, retrait, dépôt · `cash.manage` voir et fermer celles des autres |
| Paiements | `payment.read` · `payment.receive` encaisser un crédit · `payment.disburse` payer un fournisseur · `payment.cancel` · `payment_method.manage` |
| Clients | `customer.read` · `customer.manage` · `customer.credit` fixer la limite · `customer.over_limit` vendre au-delà |
| Catalogue | `product.read` · `product.create` · `product.update` · `product.delete` · `product.cost` voir et modifier les coûts · `category.manage` · `unit.manage` |
| Stock | `stock.read` · `stock.adjust` · `stock.count` compter · `stock.validate` valider un inventaire |
| Achats | `supplier.read` · `supplier.manage` · `purchase.read` · `purchase.create` · `purchase.receive` · `purchase.return` |
| Dépenses | `expense.read` · `expense.create` enregistrer et payer · `expense.cancel` · `expense_category.manage` |
| Pilotage | `dashboard.read` · `sync.manage` vérifier les ventes hors connexion |
| Réglages | `shop.update` · `shop.manage` toutes les boutiques · `user.read` · `user.create` · `user.update` · `user.delete` · `role.read` · `role.manage` · `exchange_rate.create` · `currency.manage` |

**Cas particulier de `product.cost`.** Sans ce droit, les coûts, la marge et le résultat sont **absents** de la
réponse (et non à zéro) : `purchase_price`, `unit_cost`, `cost`, `margin`, `margin_rate`, `losses`, `result`,
`stock_value`. Prévoyez la version sans ces colonnes et ces cartes. Les écrans d'achats, eux, ne sont pas accessibles du tout.

## 5. Écrans proposés

Un découpage possible. La navigation et l'apparence restent libres.

| Écran | Droit | Routes principales | À prévoir dans le design |
|---|---|---|---|
| Connexion | aucun | `user/login` | Identifiant ou mot de passe incorrect, compte inactif, trop d'essais |
| Tableau de bord | `dashboard.read` | `dashboard/*` | Choix de période, cartes, courbe, version sans les coûts, boutique sans vente |
| Point de vente | `sale.create` | `product/readAll`, `product/readByBarcode`, `sale/create` | Scan, panier, conditionnement, client, TVA oui ou non, plusieurs paiements, monnaie à rendre, caisse fermée |
| Ventes | `sale.read` | `sale/readAll`, `sale/readById`, `sale_return/create` | Payée, partielle, impayée ; quantités déjà retournées |
| Caisse | `cash.use` | `cash_session/*`, `cash_movement/*` | Une caisse par devise, ouverture, mouvements, apport ou retrait, comptage, écart |
| Clients | `customer.read` | `customer/*`, `payment/payCustomer` | Dette par devise, limite de crédit, crédits en retard |
| Produits | `product.read` | `product/*`, `product_unit/*`, `category/*` | Photo ou image de remplacement, catégories imbriquées, conditionnements, historique des prix |
| Stock | `stock.read` | `stock/*` | Stock bas, stock négatif, mouvements, ajustement avec motif |
| Inventaires | `stock.read` | `stock_count/*` | Quantité théorique, comptée et écart ; validation par une autre personne possible |
| Fournisseurs | `supplier.read` | `supplier/*`, `payment/paySupplier` | Dettes par devise, avoir (solde négatif) |
| Achats | `purchase.read` et `product.cost` | `purchase/*`, `purchase_return/*` | Brouillon, commandé, reçu ; plus modifiable après réception |
| Dépenses | `expense.read` | `expense/*`, `expense_category/*` | Payée ou à payer, annulation |
| Paiements | `payment.read` | `payment/*` | Entrée ou sortie, annulé, monnaie rendue |
| Hors connexion | `sync.manage` | `sync/*` | Écarts à vérifier, opérations refusées, appareils et leur dernier contact |
| Réglages | selon le bloc | `shop`, `user`, `role`, `payment_method`, `exchange_rate`… | Rôle par cases à cocher, groupées par `module` |

À charger une fois après la connexion : `shop/readById`, `currency/readActive`, `exchange_rate/readCurrent`,
`payment_method/readActive`, `unit/readActive`. Rechargez le taux du jour avant d'encaisser dans une autre devise.

Pour chaque liste, prévoyez quatre états : chargement, vide, aucun résultat pour la recherche, erreur.

## 6. Parcours principaux

Les identifiants des exemples sont fictifs. Ici, 1 = CDF et espèces, 2 = USD ou mobile money selon le champ.

### 6.1 Vendre

1. **Vérifier la caisse** avec `cash_session/current`. Sans caisse ouverte dans la devise, les espèces sont
   refusées (409). Mobile money et banque n'en ont pas besoin.
2. **Ajouter les produits** par recherche (`product/readAll?search=…&active=1`) ou par scan
   (`product/readByBarcode?barcode=…`). Au scan, `product_unit_id` indique le conditionnement (un carton) ou
   vaut `null` pour l'unité de base. Les conditionnements et leurs prix sont dans `units`.
3. **Envoyer la vente.** Elle est validée immédiatement : le stock sort et l'argent est encaissé.

```
POST /api/sale/create
{
  "local_operation_id": "6f1c2b1e-7a55-4c0e-9d3b-2f0a8c1d4e77",
  "customer_id": 1,
  "due_date": "2027-01-31",
  "with_tax": false,
  "items": [
    {"product_id": 1, "quantity": 3},
    {"product_id": 1, "product_unit_id": 1, "quantity": 1}
  ],
  "payments": [
    {"payment_method_id": 1, "amount": 5000},
    {"payment_method_id": 2, "currency_id": 2, "amount": 2}
  ]
}
```

```json
{
  "message": "Vente enregistrée", "id": 2, "reference": "VTE-000002",
  "tax_amount": "0.00", "total_amount": "5000.00", "paid_amount": "2000.00", "due_amount": "3000.00",
  "payment_status": "partially_paid", "change": []
}
```

- **Prix.** N'envoyez pas `unit_price` : l'API prend le prix du catalogue. Un autre prix, une remise par ligne
  (`items[].discount`) ou une remise globale (`discount`) exigent `sale.discount`. Les remises sont des montants, pas des pourcentages.
- **Total affiché avant l'envoi.** Ligne = `quantité × prix − remise` ; total = somme des lignes − remise globale.
  Le total renvoyé par l'API fait foi.
- **TVA.** `with_tax: true` la calcule sur toute la vente ; sinon, vente sans TVA. Voir 6.10.
- **Crédit.** Ce qui n'est pas payé devient un crédit. Il faut alors un `customer_id` (sinon 422) et rester sous sa
  limite (sinon 409). `payments` vide = tout à crédit. Un nouveau client a une limite de 0 : pas de crédit.
- **Double clic et coupure réseau.** Créez un UUID (`crypto.randomUUID()`) à l'ouverture du panier et envoyez-le dans
  `local_operation_id`. En cas de doute, renvoyez la même vente avec le même UUID : elle ne sera pas créée deux fois.
  Prenez un nouvel UUID pour la vente suivante. `crypto.randomUUID()` exige HTTPS ou `localhost`.
- Une vente ne se modifie pas et ne se supprime pas : on enregistre un retour.

### 6.2 Rendre la monnaie

Sans `change`, un paiement supérieur au reste dû est refusé (409). Avec `change`, `amount` est la somme
**remise par le client**. Cela ne concerne que les espèces.

Le client doit 10 000 CDF, donne 5 USD et reçoit sa monnaie en CDF :

```json
{"payment_method_id": 1, "currency_id": 2, "amount": 5, "change": [{"currency_id": 1}]}
```

L'API calcule et renvoie `"change": [{"currency_id": 1, "currency": "CDF", "amount": "4000.00"}]`.

- Monnaie en deux devises : `"change": [{"currency_id": 2, "amount": 1}, {"currency_id": 1}]`.
  Seule la dernière ligne peut être sans `amount` : elle reçoit le reste.
- Sans `currency_id`, la monnaie est dans la devise du paiement : `"change": [{}]`.
- Une caisse doit être ouverte dans la devise rendue, avec assez d'argent.
- Si le caissier saisit un montant arrondi, l'écart accepté est `change_tolerance` (dans `shop/readById`).
- Le paiement avec monnaie se met en dernier dans `payments` : il solde la vente.

Pour afficher la monnaie **avant** de valider, avec les taux par rapport à la devise de référence (1 pour celle-ci) :

```js
// change(5, 2800, 10000, 1, 1) → 4000
const change = (given, givenRate, due, dueRate, changeRate) =>
  Math.round(((given * givenRate - due * dueRate) / changeRate) * 100) / 100;
```

C'est une estimation : affichez ensuite le montant renvoyé par l'API.

### 6.3 Ouvrir et fermer la caisse

1. `cash_session/open` avec `{"currency_id": 1, "opening_amount": 50000}` : une session par devise et par utilisateur.
2. Pendant la journée, `expected_amount` donne ce que la caisse doit contenir ; `cash_session/readById` liste les mouvements.
3. `cash_session/close` avec `{"id": 1, "closing_amount": 50000}` :

```json
{"message": "Caisse fermée", "expected_amount": "45500.00", "closing_amount": "50000.00", "difference": "4500.00"}
```

Un écart négatif veut dire qu'il manque de l'argent. La fermeture est définitive : demandez une confirmation.

**Entrées et sorties hors vente.** `cash_movement/create` avec `{"category": "bank_deposit", "amount": 40000, "currency_id": 1}` :

```json
{"message": "Mouvement enregistré", "id": 9, "reference": "MVT-000001", "expected_amount": "10000.00"}
```

- L'API déduit le sens (entrée ou sortie) de `category` : le montant est toujours positif. Libellés au point 7.
- `description` est obligatoire pour `other_in` et `other_out`, facultative pour les autres.
- Une caisse doit être ouverte dans la devise. Une sortie supérieure à son contenu est refusée (409).
- Ces mouvements ne changent ni les ventes ni le résultat. Un loyer ou un transport payé en espèces est une **dépense** :
  dirigez l'utilisateur vers cet écran.
- `cash_movement/cancel` écrit le mouvement inverse. Ce n'est plus possible quand la caisse est fermée (`session_status`).

### 6.4 Encaisser un crédit

1. `customer/credits?customer_id=1&unpaid=1` liste ce qui reste dû, vente par vente.
2. `payment/payCustomer` avec `{"customer_credit_id": 1, "payment_method_id": 1, "amount": 2000}`.

Un paiement règle **un seul** crédit. `change` fonctionne aussi. Si le client ne règle qu'une partie et reçoit de la
monnaie, ajoutez `"allocated_amount": 12000`, la part à régler dans la devise de la vente.

### 6.5 Acheter à un fournisseur

`purchase/create` (brouillon) → `purchase/order` (commandé, facultatif) → `purchase/receive` (reçu) → `payment/paySupplier`.

La réception fait entrer le stock, fixe le taux de change, recalcule le coût des produits et ouvre la dette. Elle porte
sur tout l'achat et ne s'annule pas : demandez une confirmation. Ensuite, on corrige avec `purchase_return/create`.

### 6.6 Faire un inventaire

`stock_count/create` → `stock_count/saveItems`, autant de fois que nécessaire → `stock_count/validate`.

Le stock théorique est relevé quand le produit est enregistré : on peut continuer à vendre pendant le comptage.
Recompter un produit remplace sa ligne. Seule la validation change le stock, et uniquement pour les produits comptés.

### 6.7 Enregistrer une dépense

`expense/create` avec `payment` pour une dépense payée, sans `payment` pour une dépense à payer. Dans ce cas, utilisez `expense/pay` plus tard.

```json
{"expense_category_id": 1, "description": "Loyer de janvier", "amount": 100, "currency_id": 2, "payment": {"payment_method_id": 1}}
```

### 6.8 Tableau de bord

`dashboard/summary?date_from=2026-12-01&date_to=2026-12-28` (sans dates : du 1er du mois à aujourd'hui)

```json
{
  "date_from": "2026-12-01", "date_to": "2026-12-28", "currency": "CDF",
  "sale_count": "2", "sales": "15000.00", "returns": "500.00", "net_sales": "14500.00",
  "cost": "11600.00", "margin": "2900.00", "margin_rate": "20.00",
  "tax": "0.00", "expenses": "1000.00", "losses": "0.00", "result": "1900.00",
  "payments": [
    {"payment_method_id": 1, "method_name": "Espèces", "method_type": "cash", "currency": "CDF",
     "received": "1000.00", "disbursed": "1500.00", "change_net": "-4000.00", "net": "-4500.00"}
  ],
  "cash_movements": [
    {"category": "bank_deposit", "transaction_type": "out", "currency": "CDF", "count": 1, "amount": "40000.00"}
  ],
  "now": {
    "low_stock_count": "0", "out_of_stock_count": "0", "stock_value": "36000.00",
    "customer_debts": {"count": 1, "total": "2000.00", "overdue": "0.00"},
    "supplier_debts": {"count": 1, "total": "9600.00", "overdue": "0.00"},
    "pending_expenses": {"count": 0, "total": "0.00"},
    "sync_conflicts": 0,
    "open_cash": [{"currency": "CDF", "sessions": 1, "amount": "45500.00"}]
  }
}
```

- `now` est la situation actuelle : elle ne dépend pas de la période. Séparez-la visuellement.
- Tous les montants de ventes sont hors TVA ; `tax` est la TVA encaissée, retours déduits.
- `net_sales` = ventes − retours ; `margin` = `net_sales` − `cost` ; `result` = `margin` − `expenses` − `losses`.
- `margin`, `result` et `net` peuvent être négatifs. `margin_rate` est un pourcentage, `null` s'il n'y a pas de vente.
- `payments` a une ligne par mode **et** par devise. `change_net` est la monnaie rendue, comptée en négatif.
- `cash_movements` : apports, retraits et dépôts de la période, sans les annulés. Ils ne sont pas dans `payments`.
- `dashboard/evolution` renvoie les mêmes totaux, un point par `period` (`2026-12-28`, ou `2026-12` avec `group=month`),
  jours sans vente compris : la courbe n'a pas de trou.

### 6.9 Photo d'un produit

La photo s'envoie après la création du produit, avec `product/uploadImage`, dans un `FormData` (et non en JSON).

- Formats : JPEG, PNG ou WebP. **2 Mo** et 4000 pixels de côté au maximum.
- Réduisez la photo dans le navigateur avant l'envoi. L'API la garde telle quelle, et une photo de téléphone est
  trop lourde pour une liste de produits.
- Une nouvelle photo remplace l'ancienne. `product/deleteImage` la retire.

```js
// Réduit à 1000 pixels de côté au plus, en JPEG
async function resizePhoto(file, max = 1000) {
  const photo = await createImageBitmap(file);
  const scale = Math.min(1, max / Math.max(photo.width, photo.height));
  const canvas = document.createElement('canvas');
  canvas.width = Math.max(1, Math.round(photo.width * scale));
  canvas.height = Math.max(1, Math.round(photo.height * scale));
  const ctx = canvas.getContext('2d');
  ctx.fillStyle = '#fff'; // sinon la transparence devient noire
  ctx.fillRect(0, 0, canvas.width, canvas.height);
  ctx.drawImage(photo, 0, 0, canvas.width, canvas.height);
  return new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.82));
}

async function uploadPhoto(productId, file) {
  const form = new FormData();
  form.append('id', productId);
  form.append('image', await resizePhoto(file), 'photo.jpg');
  return api('product/uploadImage', { body: form });
}

// product.image vaut null ou "public/img/products/1/….jpg", à partir de la racine du projet
const imageUrl = (image) => image && `${API.replace(/\/api$/, '')}/${image}`;
```

Prévoyez une image de remplacement : `image` vaut `null` sans photo. Les photos sont publiques pour qui connaît
leur adresse. Le champ `image` est présent dans `product/readAll`, `readById` et `readByBarcode`.

### 6.10 TVA

La TVA se choisit **à chaque vente**, avec `with_tax`. Deux réglages de la boutique (`shop/readById`) disent comment la calculer :

| Champ | Sens |
|---|---|
| `tax_rate` | Taux en pourcentage, par exemple `"16.00"` |
| `prices_include_tax` | `0` : la TVA s'ajoute au prix du catalogue. `1` : elle est déjà dans le prix, le total ne change pas |

```js
// tax(1000, 16, 0) → { tax: 160, total: 1160 }     tax(1160, 16, 1) → { tax: 160, total: 1160 }
// net = somme des lignes − remise globale
const tax = (net, rate, included) => {
  const amount = Math.round((net * rate * 100) / (100 + (Number(included) ? Number(rate) : 0))) / 100;
  return { tax: amount, total: Number(included) ? net : Math.round((net + amount) * 100) / 100 };
};
```

- Au point de vente, prévoyez un bouton « Avec TVA » et recalculez le total avant l'encaissement : `amount` doit couvrir la TVA.
- La vente garde `tax_rate`, `tax_included` et `tax_amount` : utilisez-les pour le ticket, pas les réglages actuels.
  `tax_rate` = `"0.00"` : vente sans TVA.
- Sur le ticket : sous-total, remise, TVA avec son taux, total. Avec `tax_included` = 1, écrivez « dont TVA ».
  Ajoutez le numéro fiscal de la boutique, `tax_number`.
- Un retour rembourse aussi la TVA : `total_amount` la comprend, et `tax_amount` en donne la part.
- Les crédits et paiements sont TVA comprise. Le tableau de bord est **hors TVA**, avec la TVA encaissée dans `tax`.

### 6.11 Vendre hors connexion

Sans réseau, on peut **vendre** et **créer un client**. Tout le reste (caisse, retours, dépenses, crédits, stock) demande une connexion.

**Principe.** L'appareil garde une copie du catalogue et une file d'opérations, par exemple dans IndexedDB. Au retour
du réseau, il envoie sa file. Une vente déjà faite est toujours enregistrée, avec les prix, taux et heure de l'appareil ;
si une règle n'a pas été respectée, elle est signalée au responsable.

**Avant de perdre le réseau**

- `sync/pull?device_id=<uuid>` donne tout ce qu'il faut. L'UUID de l'appareil est créé une fois et gardé.
- Gardez `server_time` et renvoyez-le ensuite dans `since` : seuls les produits et clients modifiés reviennent
  (à ajouter ou remplacer par `id`). Supprimez de la copie ceux qui ont `is_deleted` = 1. Les autres listes sont complètes à chaque fois.
- La caisse doit être ouverte **avant** la coupure pour encaisser des espèces.
- Le site doit pouvoir s'ouvrir sans réseau : un service worker est nécessaire, et il exige HTTPS (ou `localhost`).

**Une vente hors connexion** a les mêmes champs que `sale/create`, avec ces différences :

| Champ | Règle |
|---|---|
| `items[].unit_price` | **Obligatoire** : le prix réellement appliqué, dans la devise de la vente |
| `rates` | `[{"currency_id": 2, "rate": "2800"}]` : les taux de l'appareil, pour chaque devise utilisée autre que celle de référence |
| `tax_rate`, `tax_included` | Avec `with_tax` : les réglages appliqués par l'appareil |
| `customer_local_id` | À la place de `customer_id`, pour un client créé hors connexion : l'UUID de son opération |
| `change[].amount` | La monnaie réellement rendue |

```
POST /api/sync/push
{
  "device_id": "0b6c0d5e-3f0a-4b57-9a0e-6f3a4c1d2e01", "device_name": "Caisse 1", "device_type": "web",
  "sent_at": "2026-12-28T16:00:00.000Z",
  "operations": [
    {"id": "<uuid A>", "user_id": 3, "entity": "customer", "created_at": "2026-12-28T09:10:00.000Z",
     "data": {"name": "Jean", "phone": "0990000000"}},
    {"id": "<uuid B>", "user_id": 3, "entity": "sale", "created_at": "2026-12-28T09:12:00.000Z",
     "data": {"customer_local_id": "<uuid A>", "items": [{"product_id": 1, "quantity": 2, "unit_price": 500}], "payments": []}}
  ]
}
```

La réponse est toujours 200, avec un résultat par opération, dans le même ordre :

```json
{"size": 2, "data": [
  {"id": "<uuid A>", "status": "synced", "server_id": 7, "conflicts": []},
  {"id": "<uuid B>", "status": "conflict", "server_id": 31, "reference": "VTE-000031",
   "conflicts": [{"type": "credit_limit", "message": "Limite de crédit dépassée pour Jean"}]}
]}
```

| `status` | Sens | L'appareil |
|---|---|---|
| `synced` | Enregistrée | La retire de sa file |
| `conflict` | Enregistrée, avec un écart signalé au responsable | La retire de sa file |
| `failed` | **Non enregistrée**, raison dans `message` et `code` | La garde, affiche le message et la renvoie plus tard |

Renvoyer une opération avec le même `id` est sans danger : elle n'est jamais enregistrée deux fois.

```js
const byDate = (a, b) => a.created_at.localeCompare(b.created_at);

// queue : { all(), remove(id), setError(id, message) }, à écrire avec IndexedDB
export async function pushQueue(queue, { deviceId, userId, send = api }) {
  const mine = (await queue.all()).filter((op) => op.user_id === userId).sort(byDate);
  for (let i = 0; i < mine.length; i += 100) {
    const { data } = await send('sync/push', {
      body: { device_id: deviceId, sent_at: new Date().toISOString(), operations: mine.slice(i, i + 100) },
    });
    for (const result of data) {
      if (result.status === 'failed') await queue.setError(result.id, result.message);
      else await queue.remove(result.id);
    }
  }
}
```

**À respecter**

- Écrivez la vente dans la file **avant** d'afficher « vente terminée ».
- 100 opérations au plus par envoi, dans l'ordre où elles ont été faites. N'envoyez pas deux fois en même temps.
- Une opération appartient à l'utilisateur connecté quand elle a été faite. Un autre utilisateur ne peut pas l'envoyer.
- Le token expire après 8 heures : hors connexion, continuez à vendre, puis demandez la connexion **avant** l'envoi.
  Ne videz jamais la file à la déconnexion.
- Envoyez la file avant de fermer la caisse : une vente en espèces échoue si la caisse est fermée.
- Même en ligne, si `sale/create` ne répond pas, mettez la vente dans la file avec comme `id` son `local_operation_id`.
- Ticket sans réseau : il n'y a pas encore de référence `VTE`. Imprimez les 8 premiers caractères de l'UUID :
  `sale/readAll?search=` les retrouve.
- Dans l'interface : un indicateur « hors connexion », le nombre d'opérations en attente et la liste des échecs.

**Pour le responsable** (`sync.manage`) : `sync/conflicts` liste les écarts, `sync/resolve` les marque comme vérifiés. La correction
se fait avec les outils habituels (inventaire, retour, limite de crédit). `sync/desactiveDevice` bloque un appareil perdu.

## 7. Statuts et libellés
Libellés et tons proposés.

| Champ | Valeur → libellé (ton) |
|---|---|
| `payment_status` d'une vente | `paid` → Payée (succès) · `partially_paid` → Partielle (attention) · `unpaid` → Impayée (danger) |
| `status` d'un crédit client | `pending` → À payer · `partially_paid` → Partiel · `paid` → Soldé · `cancelled` → Annulé par un retour |
| `status` d'un achat | `draft` → Brouillon (neutre) · `pending` → Commandé (info) · `received` → Reçu, à payer (attention) · `partially_paid` → Partiellement payé (attention) · `paid` → Payé (succès) · `cancelled` → Annulé (neutre) |
| `status` d'une dette fournisseur | `pending` → À payer · `partially_paid` → Partielle · `paid` → Soldée · `cancelled` → Annulée par un retour |
| `status` d'une dépense | `pending` → À payer (attention) · `validated` → Payée (succès) · `cancelled` → Annulée (neutre) |
| `status` d'un paiement | `validated` → Validé · `cancelled` → Annulé |
| `transaction_type` d'un paiement | `receipt` → Encaissement · `disbursement` → Décaissement |
| `transaction_type` d'un mouvement de caisse | `in` → Entrée · `out` → Sortie |
| `category` d'un mouvement de caisse | `contribution` → Apport · `withdrawal` → Retrait du propriétaire · `bank_deposit` → Dépôt à la banque · `bank_withdrawal` → Retrait de la banque · `other_in` → Autre entrée · `other_out` → Autre sortie · `null` → lié à un paiement |
| `status` d'une caisse | `open` → Ouverte · `closed` → Fermée |
| `status` d'un inventaire | `draft` → Brouillon · `in_progress` → En cours · `validated` → Validé · `cancelled` → Annulé |
| `movement_type` du stock | `purchase` → Achat · `sale` → Vente · `sale_return` → Retour client · `purchase_return` → Retour fournisseur · `damage` → Casse · `loss` → Perte · `adjustment_in` → Ajustement + · `adjustment_out` → Ajustement − |
| `type` d'un mode de paiement | `cash` → Espèces · `mobile_money` → Mobile money · `bank` → Banque · `other` → Autre |
| `type` d'un écart hors connexion | `stock` → Stock insuffisant · `credit_limit` → Limite de crédit · `price` → Prix différent · `discount` → Remise sans droit · `exchange_rate` → Taux inconnu · `tax` → Ancienne TVA · `inactive` → Élément désactivé ou supprimé · `cash` → Caisse insuffisante · `change` → Monnaie inexacte |
| `status` d'une boutique | `active` → Active · `inactive` → Inactive |

Un retard se lit dans `is_overdue` (0 ou 1), et non dans `status`. Un stock bas se lit dans `is_low`.

Préfixes des références : `VTE` vente, `RVT` retour client, `CRE` crédit, `PAI` paiement, `CAI` caisse, `ACH` achat,
`RAC` retour fournisseur, `INV` inventaire, `DEP` dépense, `MVT` mouvement de caisse.

## 8. Référence des routes

Préfixe `/api/`. Les champs marqués `*` sont obligatoires. « Connecté » : aucun droit particulier.
Toutes les routes paginées acceptent aussi `page` et `limit`.

### Compte et utilisateurs

| Route | Droit | Champs |
|---|---|---|
| `user/login` | public | `username`*, `password`* |
| `user/logout` | connecté | |
| `user/me` | connecté | *fiche* avec `roles` et `permissions` |
| `user/updateProfile` | connecté | `name`, `email`, `phone` · toujours son propre compte |
| `user/updatePassword` | connecté | Le sien : `old_password`*, `password`* (8 caractères au moins). Celui d'un autre : `id`*, `password`*, avec `user.update`. Déconnecte l'utilisateur concerné |
| `user/readAll`, `user/readActive` | `user.read` | *liste* |
| `user/readById` | `user.read` | `id`* · *fiche* |
| `user/create` | `user.create` | `name`*, `username`* (unique), `password`*, `role_id`*, `email`, `phone`, `avatar` |
| `user/update` | `user.update` | `id`*, `name`, `username`, `email`, `phone`, `avatar` |
| `user/active`, `user/desactive` | `user.update` | `id`* |
| `user/delete` | `user.delete` | `id`* · refusé s'il a déjà travaillé : le désactiver |
| `user/addRole`, `user/removeRole` | `user.update` | `user_id`*, `role_id`* |

On ne peut ni désactiver, ni supprimer, ni changer les rôles de son propre compte. On ne gère pas un utilisateur qui a plus de droits que soi.

### Rôles et permissions

| Route | Droit | Champs |
|---|---|---|
| `role/readAll` | `role.read` | *liste* · `shop_id: null` = rôle commun, non modifiable |
| `role/readById` | `role.read` | `id`* · *fiche* avec `permissions` |
| `role/create` | `role.manage` | `name`*, `description` |
| `role/update` | `role.manage` | `id`*, `name`, `description` |
| `role/delete` | `role.manage` | `id`* |
| `role/addPermission`, `role/removePermission` | `role.manage` | `role_id`*, `permission_id`* · une permission par appel |
| `permission/readAll` | `role.read` | *liste* : `id`, `name`, `slug`, `module` |

### Boutique, devises et unités

| Route | Droit | Champs |
|---|---|---|
| `shop/readById` | connecté | sans `id` : la sienne · *fiche* |
| `shop/update` | `shop.update` | `id`, `name`, `code`, `description`, `phone`, `email`, `address`, `tax_number`, `logo`, `timezone`, `change_tolerance`, `tax_rate`, `prices_include_tax`, `currency_id` (impossible dès qu'il y a des données chiffrées) |
| `shop/readAll`, `shop/readActive` | `shop.manage` | *liste* |
| `shop/create` | `shop.manage` | `name`*, `code`*, `currency_id`*, `admin`* : `{name*, username*, password*}`, et les champs de `update` |
| `shop/active`, `shop/desactive` | `shop.manage` | `id`* |
| `currency/readAll`, `currency/readActive` | connecté | *liste* |
| `currency/create` | `currency.manage` | `code`* (3 lettres), `name`*, `symbol`*, `decimal_places` |
| `currency/update` | `currency.manage` | `id`*, `name`, `symbol`, `decimal_places` |
| `currency/active`, `currency/desactive` | `currency.manage` | `id`* |
| `exchange_rate/readCurrent` | connecté | *liste* : dernier taux de chaque devise, sans celle de référence |
| `exchange_rate/readAll` | connecté | *liste* : historique |
| `exchange_rate/create` | `exchange_rate.create` | `currency_id`*, `rate`* · un taux ne se modifie pas, on en ajoute un |
| `unit/readAll`, `unit/readActive` | connecté | *liste* |
| `unit/create` | `unit.manage` | `name`*, `abbreviation`*, `type`* |
| `unit/update` | `unit.manage` | `id`*, `name`, `abbreviation`, `type` |
| `unit/active`, `unit/desactive` | `unit.manage` | `id`* |

### Catalogue

| Route | Droit | Champs |
|---|---|---|
| `category/readAll`, `category/readActive` | `product.read` | *liste* à plat, `parent_id` donne l'arbre |
| `category/readById` | `product.read` | `id`* · *fiche* |
| `category/create` | `category.manage` | `name`*, `parent_id`, `description`, `image` |
| `category/update` | `category.manage` | `id`*, et les champs de `create` |
| `category/active`, `category/desactive`, `category/delete` | `category.manage` | `id`* · suppression refusée si elle est utilisée |
| `product/readAll` | `product.read` | `search` (nom, sku, code-barres), `category_id`, `active` · *paginée* |
| `product/readById` | `product.read` | `id`* · *fiche* avec `units` |
| `product/readByBarcode` | `product.read` | `barcode`* · *fiche* avec `units` et `product_unit_id` |
| `product/priceHistory` | `product.read` | `id`* · *liste* |
| `product/create` | `product.create` | `name`*, `base_unit_id`*, `selling_price`*, `purchase_price` (avec `product.cost`), `category_id`, `sku` (automatique si absent), `barcode`, `min_stock`, `description` |
| `product/update` | `product.update` | `id`*, et les champs de `create` |
| `product/uploadImage` | `product.update` | `id`*, `image`* (fichier), en `multipart/form-data` · renvoie `image` · voir 6.9 |
| `product/deleteImage` | `product.update` | `id`* |
| `product/active`, `product/desactive` | `product.update` | `id`* |
| `product/delete`, `product/restore` | `product.delete` | `id`* · suppression refusée s'il reste du stock |
| `product_unit/create` | `product.update` | `product_id`*, `unit_id`*, `conversion_factor`* (24 pour un carton de 24), `selling_price`*, `purchase_price`, `barcode`, `is_default` |
| `product_unit/update` | `product.update` | `id`*, `conversion_factor`, `selling_price`, `purchase_price`, `barcode`, `is_default` |
| `product_unit/delete` | `product.update` | `id`* |

`product/readAll` ne donne ni les conditionnements ni le stock : utilisez `product/readById` et `stock/readAll`.

### Stock et inventaires

| Route | Droit | Champs |
|---|---|---|
| `stock/readAll` | `stock.read` | `search`, `category_id`, `low=1` (stock bas), `negative=1` · *paginée* |
| `stock/readByProduct` | `stock.read` | `product_id`* · *fiche* |
| `stock/movements` | `stock.read` | `product_id`, `type`, `date_from`, `date_to` · *paginée* |
| `stock/adjust` | `stock.adjust` | `product_id`*, `type`* (`adjustment_in`, `adjustment_out`, `damage`, `loss`), `quantity`*, `reason`*, `product_unit_id` · renvoie `balance` |
| `stock_count/readAll` | `stock.read` | `status` · *paginée* |
| `stock_count/readById` | `stock.read` | `id`* · *fiche* avec `items` |
| `stock_count/create` | `stock.count` | `count_date`, `notes` |
| `stock_count/saveItems` | `stock.count` | `id`*, `items`* : `[{product_id*, physical_quantity*, reason}]` |
| `stock_count/removeItem` | `stock.count` | `id`*, `product_id`* |
| `stock_count/validate`, `stock_count/cancel` | `stock.validate` | `id`* · `validate` renvoie `adjusted`, le nombre de produits corrigés |

Les quantités de stock sont toujours dans l'unité de base du produit.

### Clients, ventes et retours

| Route | Droit | Champs |
|---|---|---|
| `customer/readAll` | `customer.read` | `search` (nom, téléphone), `active` · *paginée* |
| `customer/readById` | `customer.read` | `id`* · *fiche* avec `debts` (par devise) et `outstanding` (total en devise de référence, à comparer à `credit_limit`) |
| `customer/credits` | `customer.read` | `customer_id`, `search` (nom, téléphone, référence de la vente), `unpaid=1`, `overdue=1` · *paginée* |
| `customer/create` | `customer.manage` | `name`*, `phone`, `email`, `address`, `notes`, `credit_limit` (avec `customer.credit`), `local_operation_id` |
| `customer/update` | `customer.manage` | `id`*, `name`, `phone`, `email`, `address`, `notes` |
| `customer/setCreditLimit` | `customer.credit` | `id`*, `credit_limit`*, `reason` |
| `customer/active`, `customer/desactive`, `customer/delete` | `customer.manage` | `id`* · suppression refusée s'il a une dette |
| `sale/readAll` | `sale.read` | `search` (référence), `customer_id`, `payment_status`, `date_from`, `date_to` · *paginée* |
| `sale/readById` | `sale.read` | `id`* · *fiche* avec `items`, `payments`, `credit`, `returns` |
| `sale/create` | `sale.create` | `items`* : `[{product_id*, quantity*, product_unit_id, unit_price, discount}]`, `payments` : voir plus bas, `customer_id`, `currency_id`, `discount`, `with_tax`, `due_date`, `notes`, `local_operation_id` |
| `sale_return/readAll` | `sale.read` | `customer_id`, `date_from`, `date_to` · *paginée* |
| `sale_return/readById` | `sale.read` | `id`* · *fiche* avec `items` |
| `sale_return/create` | `sale.return` | `sale_id`*, `reason`*, `items`* : `[{sale_item_id*, quantity*, is_restockable}]`, `payment_method_id` (obligatoire s'il y a de l'argent à rendre), `transaction_reference` |

Un retour réduit d'abord le crédit, puis rembourse ce qui avait été payé. `is_restockable: false` : l'article abîmé ne
revient pas en stock. Quantité encore retournable d'une ligne = `quantity` − `returned_quantity`.

### Caisse et paiements

Objet **paiement**, dans `sale/create` (`payments`) et `expense` (`payment`) ; mêmes champs directement dans
`payCustomer` et `paySupplier` :
`payment_method_id`*, `amount`*, `currency_id` (sinon celle du document), `transaction_reference`, `change`, `allocated_amount` (avec `change` seulement).

| Route | Droit | Champs |
|---|---|---|
| `cash_session/current` | `cash.use` | *liste* de ses caisses ouvertes |
| `cash_session/readAll` | `cash.manage` | `status`, `user_id` · *paginée* |
| `cash_session/readById` | `cash.use` | `id`* · *fiche* avec `transactions` |
| `cash_session/open` | `cash.use` | `opening_amount`*, `currency_id` |
| `cash_session/close` | `cash.use` | `id`*, `closing_amount`* |
| `cash_movement/readAll` | `cash.use` | `category`, `cash_session_id`, `date_from`, `date_to` · *paginée*, avec `is_cancelled` · ses caisses seulement, toutes avec `cash.manage` |
| `cash_movement/create` | `cash.movement` | `category`*, `amount`*, `currency_id`, `description` · renvoie `expected_amount` |
| `cash_movement/cancel` | `cash.movement` | `id`* · dans sa caisse, ou celle d'un autre avec `cash.manage` |
| `payment/readAll` | `payment.read` | `type` (`receipt`, `disbursement`), `payment_method_id`, `date_from`, `date_to` · *paginée* |
| `payment/readById` | `payment.read` | `id`* · *fiche* avec `change` et `allocations` |
| `payment/payCustomer` | `payment.receive` | `customer_credit_id`*, et un paiement, `notes` · renvoie `change` |
| `payment/paySupplier` | `payment.disburse` | `purchase_id`*, et un paiement · renvoie `change` |
| `payment/cancel` | `payment.cancel` | `id`* · règlement d'un crédit ou d'un fournisseur seulement |
| `payment_method/readAll`, `payment_method/readActive` | connecté | *liste* |
| `payment_method/create` | `payment_method.manage` | `name`*, `code`*, `type`* |
| `payment_method/update` | `payment_method.manage` | `id`*, `name`* |
| `payment_method/active`, `payment_method/desactive` | `payment_method.manage` | `id`* |

### Fournisseurs et achats

Les routes `purchase` et `purchase_return` exigent aussi `product.cost`.

| Route | Droit | Champs |
|---|---|---|
| `supplier/readAll` | `supplier.read` | `search`, `active` · *paginée* |
| `supplier/readById` | `supplier.read` | `id`* · *fiche* avec `debts` par devise (négatif = avoir) |
| `supplier/accounts` | `supplier.read` | `supplier_id`, `unpaid=1`, `overdue=1` · *paginée* |
| `supplier/create` | `supplier.manage` | `name`*, `company_name`, `phone`, `email`, `address`, `tax_number`, `notes` |
| `supplier/update` | `supplier.manage` | `id`*, et les champs de `create` |
| `supplier/active`, `supplier/desactive`, `supplier/delete` | `supplier.manage` | `id`* · suppression refusée s'il a des achats |
| `purchase/readAll` | `purchase.read` | `search` (référence, facture), `supplier_id`, `status`, `date_from`, `date_to` · *paginée* |
| `purchase/readById` | `purchase.read` | `id`* · *fiche* avec `items`, `account`, `returns` |
| `purchase/create` | `purchase.create` | `supplier_id`*, `items`* : `[{product_id*, quantity*, unit_cost*, product_unit_id, discount}]`, `currency_id`, `purchase_date`, `invoice_number`, `discount`, `additional_costs`, `notes` |
| `purchase/update` | `purchase.create` | `id`*, et les champs de `create` · `items` remplace toutes les lignes |
| `purchase/order`, `purchase/cancel` | `purchase.create` | `id`* · avant la réception |
| `purchase/receive` | `purchase.receive` | `id`*, `due_date` |
| `purchase_return/readAll` | `purchase.read` | `supplier_id` · *paginée* |
| `purchase_return/readById` | `purchase.read` | `id`* · *fiche* avec `items` |
| `purchase_return/create` | `purchase.return` | `purchase_id`*, `reason`*, `items`* : `[{purchase_item_id*, quantity*}]`, `return_date` |

### Dépenses et tableau de bord

| Route | Droit | Champs |
|---|---|---|
| `expense/readAll` | `expense.read` | `search`, `expense_category_id`, `status`, `date_from`, `date_to` · *paginée* |
| `expense/readById` | `expense.read` | `id`* · *fiche* avec `payment` (ou `null`) |
| `expense/create` | `expense.create` | `expense_category_id`*, `description`*, `amount`*, `currency_id`, `expense_date` (pas dans le futur), `payment` |
| `expense/pay` | `expense.create` | `id`*, `payment`* · en une seule fois ; sans `amount`, le montant exact |
| `expense/cancel` | `expense.cancel` | `id`* · annule aussi le paiement |
| `expense_category/readAll` | `expense.read` | *liste* |
| `expense_category/readActive` | `expense.create` | *liste* |
| `expense_category/create` | `expense_category.manage` | `name`*, `description` |
| `expense_category/update` | `expense_category.manage` | `id`*, `name`, `description` |
| `expense_category/active`, `expense_category/desactive` | `expense_category.manage` | `id`* |
| `dashboard/summary` | `dashboard.read` | `date_from`, `date_to` · *fiche* |
| `dashboard/evolution` | `dashboard.read` | `date_from`, `date_to`, `group` (`day`, un an au plus, ou `month`) · *liste* |
| `dashboard/topProducts` | `dashboard.read` | `date_from`, `date_to`, `order` (`amount`, `quantity`, `margin` avec `product.cost`), `limit` (10) · *liste* |
| `dashboard/expenses` | `dashboard.read` | `date_from`, `date_to` · *liste* par catégorie |

### Hors connexion

| Route | Droit | Champs |
|---|---|---|
| `sync/pull` | `sale.create` | `device_id`*, `device_name`, `device_type`, `since` · avec aussi `product.read` · *fiche* : `server_time`, `full`, `shop`, `currencies`, `exchange_rates`, `payment_methods`, `units`, `categories`, `cash_sessions`, `products` (avec `quantity` et `units`), `customers` (avec `customer.read`) |
| `sync/push` | connecté | `device_id`*, `sent_at`*, `operations`* : `[{id*, entity*, created_at*, data*, user_id}]`, `device_name`, `device_type` · *liste* de résultats · droit de chaque opération : `sale.create` ou `customer.manage` |
| `sync/conflicts` | `sync.manage` | `resolved=1`, `type` · *paginée* |
| `sync/resolve` | `sync.manage` | `id`* |
| `sync/failures` | `sync.manage` | *paginée* : opérations refusées |
| `sync/devices` | `sync.manage` | *liste* |
| `sync/activeDevice`, `sync/desactiveDevice` | `sync.manage` | `id`* |

## 9. Ce que l'API ne fait pas encore

À ne pas prévoir dans les maquettes, ou à marquer « plus tard » :

- **Autres images** : seuls les produits ont une photo. `logo` (boutique), `avatar` (utilisateur) et `image` (catégorie)
  ne contiennent qu'un texte, aucune route ne reçoit leur fichier.
- **TVA par produit ou sur les achats** : le même taux s'applique à toute la vente, et la TVA payée aux fournisseurs n'est pas suivie.
- **Panier en attente** : une vente est validée dès sa création. Un panier mis de côté doit rester dans le navigateur.
- **Solde de la banque et du mobile money** : seul l'argent des caisses est suivi.
- **Notifications et rendez-vous.**
- **Autres opérations hors connexion** : crédits, dépenses, retours et caisse demandent le réseau.
- **Mot de passe oublié** et renouvellement du token.
- **Tri des listes** : l'ordre est fixé par l'API.
- **Export et impression** : tickets, PDF et Excel sont à produire par le frontend.
