# Gestion des quittances (`Receipt`)

Une **quittance** (`Receipt`) est une **ligne facturable** rattachée à une **transaction** (`Transaction`). Elle porte un type (`ReceiptType`) et trois montants : HT, TVA et TTC.

Une transaction peut avoir plusieurs quittances. Leur somme TTC est le montant à payer :
- le **paiement** (`Payment`) compare ce total aux paiements reçus ;
- la **facture** (`Invoice`) liste les quittances actives dans son PDF.

> Ne pas confondre avec `Invoice`. `Invoice` est le document de facture, numéroté et généré en PDF. `Receipt` est une ligne de cette facture. Depuis cette version, **une facture est générée automatiquement à chaque transaction effectuée** : voir [invoices.md](invoices.md).

> ⚠️ Les routes `/api/v1/receipts` et `/api/v1/receipt-types` sont **actives** ([routes/api.php](../routes/api.php), lignes 54-55), mais plusieurs endpoints sont **en erreur** (§6 et §8). Les quittances sont fiables quand on les lit **au travers des transactions et des commandes** (§5.1).

---

## 1. Fichiers concernés

| Rôle | Fichier |
|---|---|
| Modèle | [app/Models/Receipt.php](../app/Models/Receipt.php), [app/Models/ReceiptType.php](../app/Models/ReceiptType.php) |
| Migrations | [database/migrations/2025_05_28_171130_create_receipts_table.php](../database/migrations/2025_05_28_171130_create_receipts_table.php), [database/migrations/2025_05_28_171045_create_receipt_types_table.php](../database/migrations/2025_05_28_171045_create_receipt_types_table.php) |
| Enum des types | [app/Enums/ReceiptTypeEnum.php](../app/Enums/ReceiptTypeEnum.php) |
| Contrôleur | [app/Http/Controllers/API/ReceiptController.php](../app/Http/Controllers/API/ReceiptController.php) |
| Routes | [routes/api/v1.receipts.routes.php](../routes/api/v1.receipts.routes.php), [routes/api/v1.receipt.types.routes.php](../routes/api/v1.receipt.types.routes.php) |
| Validation | [app/Http/Requests/Receipt/](../app/Http/Requests/Receipt/) (`CreateMultiple`, `Create`, `Update`, `Calculate`) |
| Ressource JSON | [app/Http/Resources/Receipt/ReceiptResource.php](../app/Http/Resources/Receipt/ReceiptResource.php) |
| Contrôle d'accès | [app/Builders/Receipt/ReceiptBuilder.php](../app/Builders/Receipt/ReceiptBuilder.php) (`accessibleBy`) |
| Filtres | [app/Filters/ReceiptFilters.php](../app/Filters/ReceiptFilters.php) (aucun filtre déclaré) |
| Service (hérité) | [app/Services/Receipt/UpdateReceiptService.php](../app/Services/Receipt/UpdateReceiptService.php) (module expertise, inutilisé) |
| Seeders | `database/seeders/ReceiptTypeSeeder.php` (appelé par `DatabaseSeeder`), `database/seeders/ReceiptSeeder.php` (factory, non appelé) |

---

## 2. Modèle de données

### 2.1 Table `receipts`

| Colonne | Type | Description |
|---|---|---|
| `id` | bigint | Clé primaire, exposée en **hashId** |
| `transaction_id` | FK `transactions`, cascade | Transaction facturée |
| `receipt_type_id` | FK `receipt_types`, cascade | Type de la ligne (crédit, honoraires…) |
| `amount_excluding_tax` | decimal(18,2) | Montant HT |
| `amount_tax` | decimal(18,2) | Montant de TVA |
| `amount` | decimal(18,2) | Montant TTC |
| `status_id` | FK `statuses` | `active` à la création, `deleted` à la suppression |
| `created_by` / `updated_by` / `deleted_by` | FK `users` | Traçabilité |
| `created_at` / `updated_at` / `deleted_at` | timestamp | `deleted_at` : **SoftDeletes** |

Relations (`Receipt`) : `transaction`, `receiptType`, `status`, `createdBy`, `updatedBy`, `deletedBy`.
Côté transaction : `Transaction::receipts()` et `Transaction::invoices()` (hasMany).

### 2.2 Table `receipt_types`

| Code (`ReceiptTypeEnum`) | Libellé (seeder) | Utilisé aujourd'hui |
|---|---|---|
| `credit` | Crédit | **Oui** : achat de crédits (commande, transaction) |
| `work_fee` | Honoraires | Non : module expertise désactivé |
| `document_fee` | Frais de dossier | Non |
| `photo` | Photo | Non |

`ReceiptType` n'a **pas** de SoftDeletes, mais sa migration contient `deleted_at`/`deleted_by`.

---

## 3. Création des quittances

Seul le type `credit` est créé en pratique. Il est créé automatiquement, jamais saisi.

### 3.1 À la validation d'une commande — `PUT /api/v1/orders/{order}/validate`

Dans une transaction SQL, `OrderController::validate` :
1. crée la **transaction de dépôt**, au statut `performed` ;
2. crée **une** quittance `credit` au statut `active`, avec les montants de `Order::computeAmounts($quantity)` :

```
HT  = credit_cost × quantité
TVA = HT × tax_rate / 100
TTC = HT + TVA
```

`credit_cost` et `tax_rate` sont lus dans `app_settings`. Exemple : 5 crédits à 50 et une TVA de 18 % donnent HT 250, TVA 45, TTC 295. Voir [orders.md](orders.md) §4.

Après le commit, la **facture** de la transaction est générée : elle contient donc déjà la quittance. Voir [invoices.md](invoices.md).

### 3.2 À la création manuelle d'une transaction — `POST /api/v1/transactions`

`TransactionController::store` crée la transaction au statut `pending`, puis une quittance `credit` :

```
HT  = credit_cost × quantité
TVA = 0            (le calcul de TVA est commenté)
TTC = HT
```

La facture est générée plus tard, quand la transaction est validée (`PUT /api/v1/transactions/{id}/validate`).

> ⚠️ Les deux chemins n'appliquent **pas** la même TVA : 18 % pour une commande, 0 pour une transaction manuelle. Voir §8.

### 3.3 Via l'API dédiée — `POST /api/v1/receipts`

Voir §6.2. Inutilisable en l'état : la requête exige un dossier (`assignment_id`).

---

## 4. Calcul des montants (API `receipts`)

Les endpoints `store`, `calculate` et `update` du contrôleur partent d'un **montant HT** `total` et arrondissent **chaque montant à l'entier supérieur** (`ceil`) :

```
amount_excluding_tax = ceil(total)
amount_tax           = ceil(total × tax_rate / 100)
amount               = ceil(total + amount_tax)
```

Le montant HT `total` dépend du type :

| Type | `total` |
|---|---|
| `work_fee` (`calculate`, `update`) | `transaction.quantity × credit_cost`. Retourne 422 « La transaction n'est pas encore effectuée. » si `transaction.total_amount` est vide. |
| autres | `amount` envoyé dans la requête |

D'où vient `tax_rate` selon l'endpoint :
- `store` et `calculate` : `app_settings.tax_rate` ;
- `update` : `config('services.settings.tax_rate')`. Les deux valeurs peuvent différer.

---

## 5. Contrôle d'accès

### 5.1 Lecture au travers des transactions et commandes (chemin fiable)

Les quittances sont incluses dans :
- `GET /api/v1/transactions` et `GET /api/v1/transactions/{transaction}`. `TransactionResource` ne les renvoie que si la transaction est **`performed`** ; sinon `receipts: null` ;
- `GET /api/v1/orders` et `GET /api/v1/orders/{order}` (`transactions.receipts.receiptType`).

L'accès suit alors celui de la ressource parente : `TransactionBuilder` / `OrderBuilder`, et les permissions des commandes.

### 5.2 `ReceiptBuilder::accessibleBy` (API `receipts`)

| Rôle | Portée |
|---|---|
| `system_admin` | Toutes les quittances |
| `admin` | Toutes les quittances |
| `admin_organization` | Quittances dont la transaction appartient à son entité (`whereHas('transaction', entity_id = …)`) |
| autre (`unassigned`…) | **Toutes les quittances** (`return $this`) |

> ⚠️ Le cas par défaut ne filtre rien : un utilisateur `unassigned` voit toutes les quittances. Il devrait recevoir le même filtre que `admin_organization`. Voir §8.

Aucune route `receipts` n'a de middleware `can:` et `PermissionEnum` ne définit aucune permission sur les quittances.

---

## 6. Endpoints API

Préfixe : `/api/v1/receipts`, avec `auth:sanctum`. Le résultat de chaque endpoint a été vérifié sur la base de dev.

| Endpoint | Résultat constaté |
|---|---|
| `GET /receipts` | **500** : `Column 'id' in ORDER BY is ambiguous` |
| `POST /receipts` | **422** : `assignment_id` obligatoire |
| `POST /receipts/calculate` | **422** : `assignment_id` obligatoire |
| `GET /receipts/{receipt}` | 200, mais avec **l'id de la transaction** à la place de celui de la quittance |
| `PUT /receipts/{receipt}` | **500** : `Class "App\Http\Controllers\API\Transaction" not found` |
| `DELETE /receipts/{receipt}` | Non testé. Même jointure que `show` : risque de supprimer la mauvaise ligne |

### 6.1 Lister — `GET /api/v1/receipts`

- Joint `transactions` et applique `accessibleBy`, puis `useFilters()` et `dynamicPaginate()` (paramètre `per_page`).
- Tri : `orderBy('id')`, ambigu à cause de la jointure : **erreur 500**.
- Charge `receiptType` et `status`.

### 6.2 Créer — `POST /api/v1/receipts`

Requête `CreateMultipleReceiptRequest` :

```json
{
  "assignment_id": "<hashId dossier>",
  "receipts": [
    { "receipt_type_id": "<hashId type>", "amount": 10000 }
  ]
}
```

- Une quittance est créée par élément, au statut `active`, avec les calculs du §4.
- Retourne `201` avec `data: null`.

> ⚠️ La requête exige `assignment_id` (module expertise désactivé), mais le contrôleur enregistre `transaction_id`, qui n'est ni validé ni converti depuis le hashId. Voir §8.

### 6.3 Calculer (simulation) — `POST /api/v1/receipts/calculate`

Même corps que `store` (`CalculateReceiptRequest`). Rien n'est enregistré. Renvoie `201` :

```json
{
  "receipts": [ { "transaction_id": …, "receipt_type_id": …, "amount_excluding_tax": …, "amount_tax": …, "amount": … } ],
  "receipt_amount_excluding_tax": …,
  "receipt_amount_tax": …,
  "receipt_amount": …
}
```

### 6.4 Afficher — `GET /api/v1/receipts/{receipt}`

Recherche par hashId dans le périmètre `accessibleBy`. Charge `receiptType`, `status` et `transaction`.

### 6.5 Modifier — `PUT /api/v1/receipts/{receipt}`

Corps (`UpdateReceiptRequest`) : `receipt_type_id` (hashId, requis) et `amount` (numérique, requis).
- Retourne 422 « Le dossier est déjà réglé. » si la transaction est `paid`.
- Recalcule les trois montants (§4). Le type, lui, **n'est pas** modifié.

### 6.6 Supprimer — `DELETE /api/v1/receipts/{receipt}`

Passe le statut à `deleted`, remplit `deleted_by` et `deleted_at`, puis fait un soft delete.

### 6.7 Types — `/api/v1/receipt-types`

Opérations : `index`, `store`, `show`, `update`, `destroy`, `enable` et `disable` (activer/désactiver par le statut).

---

## 7. Format de réponse (`ReceiptResource`)

```json
{
  "id": "hashId",
  "amount_excluding_tax": "250.00",
  "amount_tax": "45.00",
  "amount": "295.00",
  "receipt_type": { "id": "…", "code": "credit", "label": "Crédit", … },
  "status": { … },
  "created_by": { … },
  "updated_by": { … },
  "created_at": "…",
  "updated_at": "…"
}
```

- Les montants sortent en **chaîne** : c'est le cast decimal de la base.
- `receipt_type`, `status`, `created_by` et `updated_by` n'apparaissent que si la relation est chargée.
- Le champ `assignment` est hérité de l'ancien modèle. Il est toujours absent : la relation `assignment` n'existe plus sur `Receipt`.
- Aucun champ `transaction` n'est exposé, même quand la relation est chargée.

---

## 8. Anomalies relevées (non corrigées)

| # | Anomalie | Effet |
|---|---|---|
| 1 | **Imports manquants** dans `ReceiptController` : `Transaction` et `AppSetting` | Erreur 500 sur `update` (constatée), et sur `calculate`/`store` dès que la validation passe |
| 2 | **`join('transactions')` sans `select('receipts.*')`** dans `index`, `show`, `update` et `destroy` | `index` : 500 (`id` ambigu). `show`, `update`, `destroy` : les colonnes de `transactions` écrasent celles de `receipts`, donc l'id renvoyé, modifié ou supprimé est celui de **la transaction** (constaté sur `show`) |
| 3 | **`ReceiptBuilder`** : le cas par défaut (`unassigned`…) renvoie tout | Un utilisateur sans rôle métier voit toutes les quittances |
| 4 | **`store`/`calculate` exigent `assignment_id`** (module expertise) mais enregistrent `transaction_id`, ni validé ni décodé du hashId | Endpoints inutilisables. Il faudrait valider un `transaction_id` |
| 5 | **Double conversion du hashId** de `receipt_type_id` dans `store` (requête puis contrôleur) | Le type enregistré vaut `null` ou est faux |
| 6 | **TVA incohérente** : 18 % (`app_settings`) pour une commande, 0 pour une transaction manuelle, et `config(...)` dans `update` | Montants différents pour la même quantité |
| 7 | `CreateReceiptRequest` et `UpdateReceiptService` sont encore basés sur `assignment_id`, une colonne qui n'existe plus | Code mort, en erreur s'il est appelé |
| 8 | `SendInvoiceJob` lit `Receipt::where('assignment_id', …)` | Erreur SQL si une facture FNE (`is_fne = true`) est générée. Les factures automatiques ont `is_fne = false` |
| 9 | `PaymentController` additionne `amount` de **toutes** les quittances de la transaction, sans filtrer le statut `active` | À surveiller si des quittances sont désactivées sans être supprimées |
| 10 | Pas de permission `can:` sur les routes `receipts` | Tout utilisateur authentifié peut appeler `store`, `update` et `destroy` |
| 11 | `ReceiptResource` n'expose ni `transaction` ni `transaction_id` | Le client ne peut pas relier une quittance à sa transaction depuis `/receipts` |

**À corriger en priorité**, puisque les routes sont actives : points 1, 2, 3 et 10.
