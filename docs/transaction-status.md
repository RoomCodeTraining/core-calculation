# Vérifier le statut d'une transaction

`GET /api/v1/transactions/{transaction}/status` renvoie `{"status": true}` si une transaction est **effectuée**, `{"status": false}` sinon. Si elle attend un paiement Wave, Wave est interrogé et la transaction est mise à jour quand le paiement est confirmé.

| | |
|---|---|
| Méthode | `GET` |
| URL | `/api/v1/transactions/{transaction}/status` (`{transaction}` : hashId) |
| Authentification | `Authorization: Bearer <token>` (Sanctum) |
| Périmètre | `Transaction::accessibleBy` : un `admin_organization` ne voit que les transactions de son entité, sinon **404** |
| Service | [app/Services/Transaction/TransactionStatusService.php](../app/Services/Transaction/TransactionStatusService.php) |
| Contrôleur | `TransactionController::status` |

---

## 1. Réponse

```json
{
  "status": true
}
```

`status` vaut `true` si la transaction est effectuée, `false` sinon. La réponse n'utilise pas l'enveloppe habituelle (`status`/`message`/`data`).

---

## 2. Règles

| Situation | Appel à Wave | `status` | Effet |
|---|---|---|---|
| Transaction `performed` | Non | `true` | Aucun |
| `pending`, rechargement Wave payé (`complete` + `succeeded`) | Oui | `true` | Rechargement et transaction passent à `performed` |
| `pending`, paiement Wave en cours (`open`) | Oui | `false` | Aucun |
| `pending`, session Wave expirée ou annulée | Oui | `false` | Le rechargement passe à `failed`. La transaction reste `pending` : un nouveau rechargement est possible |
| `pending`, Wave injoignable ou session introuvable | Oui | `false` | Aucun (journalisé) |
| `pending` sans rechargement en attente | Non | `false` | Aucun |
| `cancelled`, `rejected`, `failed`… | Non | `false` | Aucun |

Seul le **dernier rechargement en attente** de la transaction est vérifié.

Quand la transaction passe à `performed` :
- ses crédits sont comptés dans le solde de l'entité ;
- sa **facture** est générée automatiquement (voir [invoices.md](invoices.md)).

Appeler la route plusieurs fois est sans risque : une transaction déjà effectuée renvoie `true` sans rappeler Wave et sans créer de seconde facture.

---

## 3. Utilisation dans le code

```php
use App\Services\Transaction\TransactionStatusService;

$performed = app(TransactionStatusService::class)->isPerformed($transaction);        // base + Wave
$performed = app(TransactionStatusService::class)->isPerformed($transaction, false); // base seulement
```

---

## 4. Prérequis et limites

- **`WAVE_SEARCH_API_KEY`** doit être renseignée. Sans elle, Wave refuse la recherche et une transaction en attente renvoie toujours `false`.
- ⚠️ `POST /api/v1/recharges` passe aujourd'hui la transaction à `performed` **dès la création de la session Wave**, avant le paiement. Pour une transaction créée par ce chemin, cette route renvoie donc `true` même si le client n'a pas encore payé. La vérification Wave ne joue que pour les transactions restées `pending`.
