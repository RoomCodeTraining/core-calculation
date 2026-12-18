# Gestion des factures (`Invoice`) et facturation automatique

Une **facture** (`Invoice`) est le document numéroté qui accompagne une **transaction** (`Transaction`). Son PDF liste les **quittances** actives de la transaction (voir [receipts.md](receipts.md)).

**Depuis le 17/12/2026, chaque transaction qui devient « effectuée » (`performed`) reçoit automatiquement une facture de vente**, avec son PDF. Aucun appel supplémentaire n'est nécessaire.

---

## 1. Fichiers concernés

| Rôle | Fichier |
|---|---|
| Modèle | [app/Models/Invoice.php](../app/Models/Invoice.php) ; relation `Transaction::invoices()` dans [app/Models/Transaction.php](../app/Models/Transaction.php) |
| Migrations | [database/migrations/2025_06_23_104213_create_invoices_table.php](../database/migrations/2025_06_23_104213_create_invoices_table.php), [database/migrations/2025_12_02_130028_add_invoice_type_to_invoices_table.php](../database/migrations/2025_12_02_130028_add_invoice_type_to_invoices_table.php) |
| **Génération automatique** | [app/Observers/TransactionObserver.php](../app/Observers/TransactionObserver.php), [app/Services/Invoice/TransactionInvoiceService.php](../app/Services/Invoice/TransactionInvoiceService.php) |
| PDF | [app/Jobs/GenerateInvoicePdfJob.php](../app/Jobs/GenerateInvoicePdfJob.php), vue [resources/views/invoice/index.blade.php](../resources/views/invoice/index.blade.php) |
| Envoi FNE | `app/Jobs/SendInvoiceJob.php` (seulement si `is_fne = true`) |
| Contrôleur | [app/Http/Controllers/API/InvoiceController.php](../app/Http/Controllers/API/InvoiceController.php) |
| Routes | [routes/api/v1.invoices.routes.php](../routes/api/v1.invoices.routes.php) |
| Validation | [app/Http/Requests/Invoice/](../app/Http/Requests/Invoice/) (`Create`, `Update`) |
| Ressource JSON | [app/Http/Resources/Invoice/InvoiceResource.php](../app/Http/Resources/Invoice/InvoiceResource.php) |
| Contrôle d'accès | [app/Builders/Invoice/InvoiceBuilder.php](../app/Builders/Invoice/InvoiceBuilder.php) |
| Référence unique | [app/Support/UniqueReference.php](../app/Support/UniqueReference.php) |

---

## 2. Modèle de données (`invoices`)

| Colonne | Type | Description |
|---|---|---|
| `id` | bigint | Clé primaire, exposée en **hashId** |
| `reference` | string, unique | `FAAAA_MMJJHH_mmss`, suffixée `_XXXX` en cas de doublon |
| `date` | date | Date de la facture |
| `object` | string | Objet affiché sur le PDF |
| `transaction_id` | FK `transactions`, cascade | Transaction facturée |
| `type` | string | `sale` (facture) ou `credit_bill` (avoir) |
| `invoice_reference` | string | Pour un avoir : référence de la facture annulée |
| `payment_method` | string | `cash`, `card`, `check`, `mobile-money`, `transfer`, `deferred` |
| `template` | string | `B2C`, `B2B`, `B2F`, `B2G` (défaut `B2C`) |
| `is_fne` | bool | `true` : envoi à la FNE après génération du PDF |
| `foreign_currency`, `foreign_currency_rate`, `discount` | | Options FNE |
| `status_id` | FK `statuses` | `active`, puis `cancelled` |
| `cancelled_by` / `cancelled_at` | | Annulation |
| `created_by` / `updated_by` / `deleted_by` | FK `users` | Traçabilité |

Le PDF est enregistré dans `public/storage/invoice/{reference}.pdf`. Le dossier est créé s'il n'existe pas. Le champ `path` de la réponse API donne son URL.

---

## 3. Génération automatique après une transaction effectuée

### 3.1 Déclencheur

`TransactionObserver` est attaché au modèle `Transaction` (`#[ObservedBy]`). À chaque `save()` d'une transaction, il appelle `TransactionInvoiceService::generateFor()` si :
- la transaction vient d'être **créée**, ou son **`status_id` a changé** ;
- et son statut est maintenant **`performed`**.

L'observer implémente `ShouldHandleEventsAfterCommit` : il s'exécute **après le commit SQL**. Conséquences :
- les quittances créées dans la même transaction SQL (ex. validation d'une commande) existent déjà quand la facture est générée ;
- si la transaction SQL est annulée (rollback), **aucune facture** n'est créée.

> Les mises à jour en masse (`Transaction::where(...)->update(...)`) ne déclenchent pas les observers Eloquent. Aujourd'hui, aucun code ne change le statut d'une transaction de cette manière.

### 3.2 Chemins couverts

| Chemin | Moment où la transaction devient `performed` | Moyen de paiement |
|---|---|---|
| `PUT /api/v1/orders/{order}/validate` | Création de la transaction de dépôt | `cash` |
| `PUT /api/v1/transactions/{transaction}/validate` | Validation manuelle | `cash` |
| `POST /api/v1/recharges` | Session de paiement Wave créée | `mobile-money` |
| `GET /api/v1/external/recharges/get-by-reference/{reference}` | Paiement Wave confirmé (si la transaction n'était pas déjà `performed`) | `mobile-money` |
| `GET /api/v1/transactions/{transaction}/status` | Paiement Wave confirmé lors de la vérification (voir [transaction-status.md](transaction-status.md)) | `mobile-money` |

Le moyen de paiement vaut `mobile-money` si la transaction a un rechargement (`recharges.transaction_id`), sinon `cash`.

> ⚠️ `RechargeController::store` passe la transaction à `performed` **dès que la session Wave est créée**, avant que le client ait payé. La facture est donc émise à ce moment-là. C'est le comportement existant des crédits ; il n'a pas été modifié.

### 3.3 Contenu de la facture créée

| Champ | Valeur |
|---|---|
| `reference` | `UniqueReference::for(Invoice::class, 'F'.date('Y_mdH_is'), '_')` |
| `date` | Date du jour |
| `object` | `Achat de {quantité} crédit(s) - transaction {référence}` |
| `type` | `sale` |
| `payment_method` | voir §3.2 |
| `template` | `B2C` |
| `is_fne` | `false` : pas d'envoi FNE automatique |
| `status_id` | `active` |
| `created_by` / `updated_by` | Utilisateur connecté, sinon l'auteur de la transaction |

Puis `GenerateInvoicePdfJob` est mis en file (`afterCommit`). La file est `QUEUE_CONNECTION=database` : **un worker doit tourner** (`php artisan queue:work`) pour que le PDF soit produit.

### 3.4 Une seule facture par transaction

Le service ne crée rien si la transaction a déjà une facture `sale` **non annulée**. Valider deux fois une transaction ne crée donc pas de doublon.

Si la facture est annulée et que la transaction redevient `performed`, une **nouvelle** facture est générée.

### 3.5 Erreurs

Une erreur pendant la génération **ne fait pas échouer** la transaction : elle est journalisée (`Invoice generation failed`, avec `transaction_id`). La facture peut ensuite être créée à la main (`POST /api/v1/invoices`).

---

## 4. Contrôle d'accès (`InvoiceBuilder::accessibleBy`)

| Rôle | Portée |
|---|---|
| `system_admin`, `admin` | Toutes les factures |
| `admin_organization` | Factures dont la transaction appartient à son entité |
| autre (`unassigned`…) | **Toutes les factures** (`return $this`) : voir §7 |

Aucune route `invoices` n'a de middleware `can:`.

---

## 5. Endpoints API

Préfixe : `/api/v1/invoices`, avec `auth:sanctum`.

| Méthode | URL | Action |
|---|---|---|
| GET | `/` | Lister (filtres ci-dessous, pagination `per_page`) |
| POST | `/` | Créer une facture à la main |
| GET | `/{invoice}` | Afficher |
| PUT | `/{invoice}` | Modifier `date` et `object`, puis régénérer le PDF |
| PUT | `/{invoice}/generate` | Régénérer le PDF |
| PUT | `/{invoice}/cancel` | Annuler la facture **et la transaction** |
| DELETE | `/{invoice}` | Sans effet (suppression commentée), renvoie 204 |
| GET | `/get/statistics` | Nombre et montant par mois, avec export Excel |

### 5.1 Lister — `GET /api/v1/invoices`

Paramètres : `start_date`, `end_date` (sur `invoices.date`), `entity_id` (hashId), `status_code` (`active`, `cancelled`), `per_page`.

En plus de `data`, `links` et `meta`, la réponse contient :
- `total_amount` : quantité totale × `credit_cost` (HT) ;
- `export_url` : fichier Excel, seulement quand un filtre est passé.

### 5.2 Créer à la main — `POST /api/v1/invoices`

Utile pour un **avoir** (`credit_bill`) ou pour refaire une facture annulée.

```json
{
  "transaction_id": "<hashId transaction>",
  "date": "2026-12-17",
  "object": "Achat de crédits",
  "type": "sale",
  "payment_method": "cash",
  "template": "B2C"
}
```

- Pour un avoir : `type = credit_bill` et `invoice_reference` (référence de la facture d'origine). La facture d'origine passe à `cancelled`.
- `taxpayer_account_number` est requis si `template = B2B`.
- Le contrôleur ne vérifie pas qu'une facture existe déjà (contrôle commenté).

### 5.3 Annuler — `PUT /api/v1/invoices/{invoice}/cancel`

Passe la facture **et sa transaction** à `cancelled`. La transaction n'étant plus `performed`, **ses crédits ne comptent plus** dans le solde de l'entité.

---

## 6. Format de réponse (`InvoiceResource`)

```json
{
  "id": "invoice_3G9dLjoJ7KZY8",
  "reference": "F2026_121723_2108",
  "date": "2026-12-17",
  "object": "Achat de 5 crédit(s) - transaction TR-20261217232108",
  "type": "sale",
  "invoice_reference": null,
  "payment_method": "cash",
  "template": "B2C",
  "is_fne": false,
  "path": "https://…/storage/invoice/F2026_121723_2108.pdf?v=…",
  "transaction": { "id": "…", "reference": "TR-20261217232108", "quantity": 5, "amount": "…" },
  "status": { "code": "active", "label": "…" },
  "created_at": "…"
}
```

`transaction`, `status`, `created_by`… n'apparaissent que si la relation est chargée (c'est le cas pour `index` et `show`).

---

## 7. Historique des corrections (17/12/2026)

| Problème | Correction |
|---|---|
| Aucune facture n'était créée à la validation d'une transaction | `TransactionObserver` + `TransactionInvoiceService` (§3) |
| `GET /invoices` et `GET /invoices/{id}` : **500** (colonnes `amount_excluding_tax`, `amount_tax` absentes de `transactions`) | Chargement de `transaction:id,reference,quantity,amount,entity_id` |
| `show`, `update`, `generate`, `cancel` : jointure sans `select('invoices.*')`, donc l'id et la référence étaient ceux de **la transaction**. `cancel` annulait la mauvaise facture et `generate` régénérait le mauvais PDF | `select('invoices.*')` ajouté |
| `show` : 500 au lieu de 404 si la facture n'existe pas | `firstOrFail()` |
| Filtre `status_code` : colonne `status_id` ambiguë avec la jointure | `invoices.status_id` |
| Référence manuelle et automatique dans la même seconde : doublon sur une colonne unique | `UniqueReference` dans `store` et dans le service |
| `PUT /transactions/{id}/validate` (et `show`, `update`, `reject`, `cancel`, `destroy`) : **500** `Call to a member function builder() on int` | `Transaction::accessibleBy(...)->findOrFail(...)` |
| PDF non enregistré si `public/storage/invoice` n'existe pas | `File::ensureDirectoryExists` dans le job |

### Anomalies restantes (non corrigées)

| # | Anomalie | Effet |
|---|---|---|
| 1 | `InvoiceBuilder` : le cas par défaut renvoie tout | Un utilisateur `unassigned` voit toutes les factures |
| 2 | `store` utilise `EntityType`, `EntityTypeEnum::INSURER` (supprimé) et `Client` (importé depuis Guzzle) quand `address` ou `taxpayer_account_number` est envoyé | Erreur 500 dans ce cas |
| 3 | Le PDF recalcule HT, TVA et TTC à partir de `quantity × credit_cost × tax_rate` au lieu des montants des quittances. Il affiche `config('services.settings.tax_rate')` comme taux | Pour une transaction manuelle (TVA 0 dans la quittance), le PDF affiche quand même la TVA |
| 4 | `SendInvoiceJob` lit `Receipt::where('assignment_id', …)` | Erreur si `is_fne = true` |
| 5 | `statistics` filtre toujours sur l'entité de l'utilisateur connecté, même pour un admin | Un admin ne voit que les factures de sa propre entité |
| 6 | Pas de permission `can:` sur les routes | Tout utilisateur authentifié peut créer ou annuler une facture de son périmètre |
