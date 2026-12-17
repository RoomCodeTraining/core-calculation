# Gestion des commandes de crédit (`Order`)

Une **commande** (`Order`) est une demande d'achat de crédits faite par une entité. Une fois **validée**, elle crée une **transaction de dépôt** (`Transaction`) et un **reçu** (`Receipt`). C'est ce dépôt qui crédite l'entité.

---

## 1. Fichiers concernés

| Rôle | Fichier |
|---|---|
| Modèle | [app/Models/Order.php](../app/Models/Order.php) |
| Migration | [database/migrations/2025_05_28_171039_create_orders_table.php](../database/migrations/2025_05_28_171039_create_orders_table.php) |
| Contrôleur | [app/Http/Controllers/API/OrderController.php](../app/Http/Controllers/API/OrderController.php) |
| Routes | [routes/api/v1.orders.routes.php](../routes/api/v1.orders.routes.php) (préfixe `/api/v1/orders`) |
| Validation | [app/Http/Requests/Order/](../app/Http/Requests/Order/) (`Create`, `Update`, `Cancel`, `Reject`) |
| Ressource JSON | [app/Http/Resources/Order/OrderResource.php](../app/Http/Resources/Order/OrderResource.php) |
| Contrôle d'accès | [app/Builders/Order/OrderBuilder.php](../app/Builders/Order/OrderBuilder.php) (`accessibleBy`) |
| Filtres / recherche | [app/Filters/OrderFilters.php](../app/Filters/OrderFilters.php) |
| Factory / Seeder | `database/factories/OrderFactory.php`, `database/seeders/OrderSeeder.php` |

---

## 2. Modèle de données (`orders`)

| Colonne | Type | Description |
|---|---|---|
| `id` | bigint | Clé primaire. Exposée dans l'API sous forme de **hashId**. |
| `reference` | string, unique | Référence générée : `ORD{AAAA}_{MMJJHH}_{mmss}`, avec un suffixe `_{XXXX}` seulement si elle existe déjà (`App\Support\UniqueReference`) |
| `quantity` | int | Nombre de crédits commandés |
| `entity_id` | FK `entities` | Entité qui commande (celle de l'utilisateur créateur) |
| `status_id` | FK `statuses` | Statut courant (voir §3) |
| `validated_by` / `validated_at` | FK `users` / timestamp | Auteur et date de validation |
| `cancelled_by` / `cancelled_at` | FK `users` / timestamp | Auteur et date d'annulation |
| `cancellation_reason` | text | Motif d'annulation |
| `rejected_by` / `rejected_at` | FK `users` / timestamp | Auteur et date de rejet |
| `rejection_reason` | text | Motif de rejet |
| `created_by`, `updated_by`, `deleted_by` | FK `users` | Traçabilité |
| `created_at`, `updated_at`, `deleted_at` | timestamp | `deleted_at` : suppression logique (`SoftDeletes`) |

**Relations Eloquent :** `entity`, `transactions` (hasMany), `status`, `validatedBy`, `cancelledBy`, `rejectedBy`, `createdBy`, `updatedBy`, `deletedBy`.

**Traits :** `HasHashId` + `HasHashIdRouting` (les identifiants dans les URL et les réponses sont des hashIds), `Filterable`, `SoftDeletes`.

---

## 3. Cycle de vie (statuts)

```
                 ┌──────────── PUT /validate ───────────► validated  (+ Transaction + Receipt)
                 │
 POST /  ──►  pending ──────── PUT /cancel ─────────────► cancelled
                 │   ▲
                 │   └── PUT /{order} (modifier quantity)
                 │
                 └──────────── PUT /reject ─────────────► rejected
```

| Code statut (`StatusEnum`) | Signification |
|---|---|
| `pending` | Commande créée, en attente de traitement. **Seul statut modifiable.** |
| `validated` | Commande acceptée : les crédits sont versés à l'entité. |
| `cancelled` | Commande annulée. |
| `rejected` | Commande refusée. |

Toutes les actions (modifier, valider, annuler, rejeter) ne sont possibles que si la commande est **`pending`**. Les statuts `validated`, `cancelled` et `rejected` sont terminaux.

---

## 4. Calcul du montant

Le montant n'est **pas stocké** dans `orders`. Il est calculé par `Order::computeAmounts($quantity)` à partir des paramètres `app_settings` (lus une seule fois par requête) :

```
montant_HT  = credit_cost × quantity
montant_TVA = montant_HT × tax_rate / 100
montant_TTC = montant_HT + montant_TVA
```

| Paramètre (`app_settings.code`) | Valeur par défaut (seeder) |
|---|---|
| `credit_cost` | `5` |
| `tax_rate` | `18` (%) |

Exemple : `quantity = 100` donne HT = 500, TVA = 90 et TTC = **590**.

- À la validation, le montant est **figé** dans la `Transaction` et le `Receipt` créés.
- Dans `OrderResource`, `amount` (nombre) vaut :
  - le montant de la transaction de dépôt, si les `transactions` sont chargées et qu'il y en a une (commande validée) ;
  - sinon, le calcul avec les paramètres **actuels** (commande non validée, ou relation non chargée).

---

## 5. Contrôle d'accès

`Order::accessibleBy($user)` (dans `OrderBuilder`) restreint les commandes visibles :

| Rôle | Commandes visibles |
|---|---|
| `SYSTEM_ADMIN` (super admin) | Toutes |
| `ADMIN` | Toutes |
| `ADMIN_ORGANIZATION` | Celles de son entité |
| Autres rôles | Celles de son entité |

Ce filtre s'applique à `index`, `show`, `update`, `validate`, `cancel` et `reject`. Une commande hors périmètre renvoie **404**.

Toutes les routes exigent `auth:sanctum`.

Chaque route vérifie aussi une permission (middleware `can:`, permissions Spatie définies dans `PermissionEnum`). Sans la permission, la réponse est **403**.

| Route | Permission | `system_admin` | `admin` | `admin_organization` |
|---|---|:-:|:-:|:-:|
| `GET /`, `GET /{order}` | `order.view` | ✅ | ✅ | ✅ |
| `POST /` | `order.create` | — | — | ✅ |
| `PUT /{order}` | `order.update` | — | — | ✅ |
| `PUT /{order}/validate` | `order.validate` | ✅ | ✅ | — |
| `PUT /{order}/reject` | `order.reject` | ✅ | ✅ | — |
| `PUT /{order}/cancel` | `order.cancel` | — | — | ✅ |

> Ces attributions sont celles de la base de dev au 17/12/2026. Elles diffèrent un peu de `RolesAndPermissionsSeeder` : le seeder donne aussi `order.cancel` aux admins et `order.reject` à `admin_organization`. Vérifiez la table des permissions de chaque environnement.

En résumé : l'**organisation** passe et gère ses commandes, la **plateforme** les valide ou les rejette.

---

## 6. Endpoints API

Base : `/api/v1/orders` · En-tête : `Authorization: Bearer {token}` · `{order}` = hashId de la commande.

### 6.1 Lister — `GET /api/v1/orders`

Renvoie une liste paginée (`dynamicPaginate`), triée par `created_at` décroissant. Les relations sont chargées : entité, transactions → reçus → type de reçu, statut et utilisateurs.

**Filtres** (query string, valeurs en hashId) :

| Paramètre | Filtre sur |
|---|---|
| `entity_id` | Entité |
| `status_id` | Statut |
| `validated_by`, `cancelled_by`, `rejected_by` | Utilisateur ayant fait l'action |
| `created_by`, `updated_by`, `deleted_by` | Traçabilité |
| `search` | Recherche texte sur `reference` (via `OrderFilters::$columnSearch`) |

Pagination : paramètres standard du package `essa/api-tool-kit` (`per_page`, `page`).

```bash
curl -G 'https://{host}/api/v1/orders' \
  -H 'Authorization: Bearer {token}' \
  --data-urlencode 'status_id={hashId}' \
  --data-urlencode 'search=ORD2026'
```

### 6.2 Créer — `POST /api/v1/orders`

| Champ | Règle |
|---|---|
| `quantity` | `required`, `integer`, `min:1` |

- `entity_id` = entité de l'utilisateur connecté
- `status` = `pending`
- `reference` générée automatiquement

```bash
curl -X POST 'https://{host}/api/v1/orders' \
  -H 'Authorization: Bearer {token}' -H 'Content-Type: application/json' \
  -d '{"quantity": 100}'
```

Réponse **201** : `Order created successfully` + `OrderResource`.

### 6.3 Afficher — `GET /api/v1/orders/{order}`

Renvoie la commande avec toutes ses relations. Réponse **404** si elle n'existe pas ou est hors périmètre.

### 6.4 Modifier — `PUT /api/v1/orders/{order}`

| Champ | Règle |
|---|---|
| `quantity` | `required`, `integer`, `min:1` |

Uniquement si la commande est `pending`. Sinon, **422** : `Impossible de mettre à jour la commande de crédit`.

### 6.5 Valider — `PUT /api/v1/orders/{order}/validate`

Pas de corps. Uniquement si la commande est `pending`. Tout s'exécute dans **une transaction DB**, avec un verrou sur la commande (`lockForUpdate`) : soit tout est créé, soit rien, et deux validations simultanées ne peuvent pas créer deux dépôts. Effets :

1. La commande passe à `validated`, avec `validated_by` et `validated_at` renseignés.
2. Une **Transaction** est créée :
   - `reference` : `TR-{AAAAMMJJHHmmss}` (suffixe `-{XXXX}` en cas de collision)
   - type `deposit`, statut `performed`
   - `quantity` = quantité de la commande, `amount` = montant TTC
   - `order_id` = la commande, `entity_id` = l'entité de la commande
   - `description` : « Commande de crédit validée »
3. Un **Receipt** est créé pour cette transaction : type `credit`, statut `active`, avec `amount_excluding_tax`, `amount_tax` et `amount`.
4. Après le commit, une **facture** (`Invoice`) est générée automatiquement pour la transaction, avec son PDF. Voir [invoices.md](invoices.md).

Sinon, **422** : `Impossible de valider la commande de crédit`.

### 6.6 Annuler — `PUT /api/v1/orders/{order}/cancel`

| Champ | Règle |
|---|---|
| `cancellation_reason` | `required` |

Uniquement si la commande est `pending`. Elle passe à `cancelled`, avec `cancelled_by`, `cancelled_at` et `cancellation_reason` renseignés. Sinon, **422** : `Impossible d'annuler la commande de crédit`.

### 6.7 Rejeter — `PUT /api/v1/orders/{order}/reject`

| Champ | Règle |
|---|---|
| `rejection_reason` | `required` |

Uniquement si la commande est `pending`. Elle passe à `rejected`, avec `rejected_by`, `rejected_at` et `rejection_reason` renseignés. Sinon, **422** : `Impossible de rejeter la commande de crédit`.

---

## 7. Format de réponse (`OrderResource`)

```json
{
  "id": "hashId",
  "reference": "ORD2026_121714_3012",
  "quantity": 100,
  "amount": 590,
  "transactions": [ /* TransactionResource, si chargées */ ],
  "entity": { /* EntityResource */ },
  "status": { /* StatusResource */ },
  "validated_by": { /* UserResource */ }, "validated_at": "…",
  "cancelled_by": null, "cancelled_at": null, "cancellation_reason": null,
  "rejected_by": null,  "rejected_at": null,  "rejection_reason": null,
  "created_by": { }, "updated_by": { }, "deleted_by": null,
  "created_at": "…", "updated_at": "…", "deleted_at": null
}
```

Les relations ne sont incluses que si elles ont été chargées (`whenLoaded`). Les dates sont formatées par le helper `dateTimeFormat()`.

Lien inverse : `TransactionResource` expose `order` quand la relation est chargée. Les endpoints `transactions` et `recharges` chargent `transaction.order.entity`.

---

## 8. Historique des corrections (17/12/2026)

| # | Problème corrigé | Correction |
|---|---|---|
| 1 | Les motifs d'annulation et de rejet n'étaient pas enregistrés | `cancellation_reason` et `rejection_reason` sont enregistrés. |
| 2 | `cancel()` renvoyait une **500** si la commande n'était pas `pending` | Elle renvoie une **422**. |
| 3 | Les permissions `order.*` n'étaient pas appliquées | Middleware `can:` sur chaque route (§5). |
| 4 | La validation n'était pas atomique | `DB::transaction` + `lockForUpdate`. |
| 5 | Collision de référence pour deux commandes dans la même seconde | `App\Support\UniqueReference` : suffixe aléatoire seulement en cas de collision (`ORD…`, `TR-…`). |
| 6 | `amount` d'une commande validée recalculé avec les paramètres actuels | Le montant de la transaction de dépôt est utilisé. |
| 7 | `AppSetting` / `Status` requêtés pour chaque ligne | Mis en cache pour la durée de la requête. |

Le même générateur est utilisé pour toutes les références horodatées du projet : `EV-` (calculs), `TR-` (transactions), `ORD` (commandes) et `REF_` (recharges).
