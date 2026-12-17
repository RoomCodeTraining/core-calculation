# Calcul de la valeur vénale par libellés

`POST /api/v1/external/market-value-calculate`

Cet endpoint calcule la **valeur vénale** d'un véhicule à partir de libellés lisibles (marque, modèle, genre, usage, énergie) plutôt que d'identifiants. Il applique le même calcul que `POST /api/v1/depreciation-tables/calculate-theoretical-market-value` : dépréciation selon l'âge, puis incidences kilométrique et de marché.

| | |
|---|---|
| Méthode | `POST` |
| URL | `/api/v1/external/market-value-calculate` |
| Authentification | **Obligatoire** : `Authorization: Bearer {token}` (Sanctum, voir §1) |
| Content-Type | `application/json` |
| Coût | **1 crédit** par calcul réussi (voir §6) |
| Code | `DepreciationTableController::calculate_theoretical_market_value_by_labels` |
| Validation | `App\Http\Requests\DepreciationTable\CreateTheoricalMarketValueByLabelsRequest` |
| Route | `routes/api/v1.external.routes.php` |

> Cette route est dans le groupe `external`, mais contrairement aux autres routes de ce groupe elle **n'est pas publique** : sans token, la réponse est `401`.

---

## 1. Prérequis : obtenir un token

L'endpoint exige un **token d'accès** (Sanctum), généré à partir des identifiants d'un utilisateur de la plateforme.

**Le compte utilisé détermine l'entité facturée :** le crédit consommé et le Calculation enregistré sont rattachés à l'entité de cet utilisateur. Utilisez un compte de l'organisation cliente, par exemple un `admin_organization`.

### 1.1 Générer le token — `POST /api/v1/auth/tokens`

| Champ | Requis | Règles | Description |
|---|:-:|---|---|
| `email` | ✅ | email | E-mail du compte |
| `password` | ✅ | string | Mot de passe du compte |
| `expires_at` | — | entier | Durée de validité **en heures**. Par défaut : **12 h** (`config/auth.php` → `token_expires_hours`). |

```bash
curl --location 'https://{host}/api/v1/auth/tokens' \
  --header 'Content-Type: application/json' \
  --header 'Accept: application/json' \
  --data '{
    "email": "{email}",
    "password": "{mot_de_passe}",
    "expires_at": 24
  }'
```

Réponse **200** (elle n'est pas enveloppée dans `status` / `data`) :

```json
{
  "token": "12|aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789abcd",
  "token_name": "api_token",
  "expires_at": "2026-12-18T20:14:24.013976Z"
}
```

| Champ | Description |
|---|---|
| `token` | Valeur à envoyer dans `Authorization: Bearer {token}`. **Elle n'est renvoyée qu'une seule fois** : conservez-la. |
| `token_name` | Nom du token (`api_token`) |
| `expires_at` | Date d'expiration (UTC, ISO 8601) |

Erreur **422** si l'e-mail ou le mot de passe est faux :

```json
{ "message": "Adresse e-mail ou mot de passe invalide" }
```

### 1.2 Utiliser le token

Ajoutez l'en-tête suivant à chaque appel :

```
Authorization: Bearer {token}
```

- Le token reste valable jusqu'à `expires_at`. Après, l'endpoint répond **401** `Unauthenticated.` : générez-en un nouveau.
- Chaque appel à `/auth/tokens` crée un **nouveau** token, sans révoquer les précédents. Générez-en un et réutilisez-le jusqu'à son expiration plutôt qu'à chaque requête.
- Ne mettez jamais le token ni le mot de passe dans une URL, un dépôt de code ou un log : stockez-les dans un coffre de secrets ou une variable d'environnement.

---

## 2. Exemple

```bash
curl --location 'https://{host}/api/v1/external/market-value-calculate' \
  --header 'Authorization: Bearer {token}' \
  --header 'Content-Type: application/json' \
  --header 'Accept: application/json' \
  --data '{
    "brand": "Toyota",
    "vehicle_model": "Corolla",
    "vehicle_genre": "Voiture Particulière",
    "usage": "Privé / Personnel",
    "vehicle_energy": "ESSENCE",
    "first_entry_into_circulation_date": "2021-03-15",
    "vehicle_mileage": 60000
  }'
```

Réponse **200** :

```json
{
  "status": 200,
  "message": "DepreciationTable created successfully",
  "data": {
    "vehicle_market_value": 5961600,
    "price": 12000000,
    "remaining_credit": 49
  }
}
```

| Champ | Type | Description |
|---|---|---|
| `data.vehicle_market_value` | nombre | Valeur vénale finale, incidences kilométrique et de marché comprises (arrondie à l'unité supérieure). |
| `data.price` | nombre | Valeur à neuf retenue (`prices.value`), qui sert de base au calcul (voir §4). |
| `data.remaining_credit` | entier | Crédit restant de l'entité **après** ce calcul : transactions effectuées − calculs réussis (voir §6). Peut être négatif. |

> Envoyez toujours `Accept: application/json` : sans cet en-tête, les erreurs d'authentification peuvent renvoyer une redirection au lieu d'un JSON.

---

## 3. Paramètres

| Champ | Requis | Règles | Description |
|---|:-:|---|---|
| `brand` | ✅ | string, ≤ 255 | Libellé (ou code) de la marque |
| `vehicle_model` | ✅ | string, ≤ 255 | Libellé (ou code) du modèle, **dans cette marque** |
| `vehicle_genre` | ✅ | string, ≤ 255 | Libellé (ou code) du genre |
| `usage` | ✅ | string, ≤ 255 | Libellé (ou code) de l'usage |
| `vehicle_energy` | ✅ | string, ≤ 255 | Libellé (ou code) de l'énergie |
| `first_entry_into_circulation_date` | ✅ | `AAAA-MM-JJ`, au plus aujourd'hui | Date de première mise en circulation |
| `vehicle_mileage` | ✅ | entier ≥ 0 | Kilométrage au compteur |
| `expertise_date` | — | `AAAA-MM-JJ`, après la mise en circulation, au plus aujourd'hui | Date de référence du calcul. **Par défaut : aujourd'hui.** |
| `market_incidence_rate` | — | numérique | Incidence marché en % de la valeur à neuf (positif ou négatif). Par défaut : `0`. |
| `license_plate` | — | string, ≤ 255 | Immatriculation (enregistrée dans le Calculation et le PDF) |
| `serial_number` | — | string, ≤ 255 | Numéro de série / châssis |
| `insured` | — | string, ≤ 255 | Nom de l'assuré |

### Comment les libellés sont reconnus

- La comparaison **ignore la casse** et les **espaces au début et à la fin** : `"  toyota "` correspond à `Toyota`.
- Le **code** est accepté à la place du libellé, par exemple `VE02` pour `GASOIL` ou `VP` pour `Voiture Particulière`.
- Les **accents sont ignorés** (collation MariaDB `utf8mb4_unicode_ci`) : `voiture particuliere` correspond à `Voiture Particulière`.
- Le modèle n'est cherché que **dans la marque indiquée**.

Valeurs de référence actuelles :

| Énergie (code → libellé) | Genre (code → libellé) |
|---|---|
| `VE01` → ESSENCE | `VP` → Voiture Particulière |
| `VE02` → GASOIL | `CTTE` → Camionnette |
| `VE03` → ELECTRIQUE | `CAM` → Camion |
| `VE04` → HYBRIDE | `TCP` → Transport en Commun de Personnes |
| | `MT` → Motocyclette |
| | `REM` → Remorque |
| | `TRR` → Tracteur Routier |
| | `ENG` → Engin Spécial |
| | `VASP` → Véhicule Automoteur Spécialisé |
| | `CITE` → Citerne |

Les listes complètes (marques, modèles, usages) sont disponibles via les routes publiques `GET /api/v1/external/brands`, `/vehicle-models`, `/vehicle-genres` et `/usages`.

---

## 4. Choix de la valeur à neuf

Une même combinaison marque + modèle + énergie + genre/usage peut correspondre à **plusieurs caractéristiques** (versions), et chacune peut avoir **plusieurs prix datés**. L'endpoint procède ainsi :

1. Il cherche toutes les caractéristiques (`vehicle_characteristics`) du modèle, avec cette énergie, et liées à ce genre/usage (`vehicle_characteristic_genre_usages`).
2. Parmi tous leurs prix (`prices`) **datés** et **strictement positifs**, il retient celui dont la date est **la plus proche de `first_entry_into_circulation_date`**, avant ou après.
3. À écart égal, c'est le prix **le plus récent** qui l'emporte.
4. La caractéristique de ce prix est celle enregistrée dans le Calculation.

Exemple, pour une mise en circulation le 15/03/2021 :

| Version | Date du prix | Valeur | Écart | |
|---|---|---|---|---|
| V1 | 10/01/2019 | 10 000 000 | 795 j | |
| V2 | 01/05/2021 | 12 000 000 | 47 j | ✅ retenu |
| V1 | 01/06/2022 | 11 000 000 | 443 j | |

---

## 5. Calcul

Les étapes sont les mêmes que pour l'endpoint par identifiants. Le code est partagé (`MarketValueService::calculateTheoreticalMarketValue` puis `buildEvaluation`).

1. **Âge** : nombre de mois entre la mise en circulation et `expertise_date`.
2. **Taux de dépréciation théorique**, lu dans la table de dépréciation du genre/usage (`depreciation_tables`) :
   - jusqu'à 60 mois : valeur de la table pour cet âge ;
   - de 60 à 84 mois : interpolation linéaire par tranches de 6 mois ;
   - de 84 à 120 mois : interpolation linéaire par tranches de 12 mois ;
   - âge absent de `vehicle_ages` : taux forfaitaire de **90 %**.
3. **Valeur théorique** = valeur à neuf × (1 − taux / 100).
4. **Incidence kilométrique** : écart entre le kilométrage attendu et le kilométrage réel.
   - Kilométrage attendu = plafond annuel ÷ 12 × âge en mois. Le plafond vient du genre/usage, ou à défaut du genre (`max_mileage_essence_per_year` ou `max_mileage_diesel_per_year`).
   - Valeur par km d'écart : **25** pour l'essence (`VE01`), **40** pour les autres énergies.
   - Elle s'ajoute si le véhicule a roulé moins que prévu, et se retranche s'il a roulé plus.
   - Elle est plafonnée à **50 %** de la valeur théorique.
5. **Incidence marché** = valeur à neuf × `market_incidence_rate` / 100.
6. **Valeur vénale** = valeur théorique ± incidence kilométrique + incidence marché. Elle est convertie en taux de dépréciation final (2 décimales), puis réappliquée à la valeur à neuf (arrondi supérieur). C'est `vehicle_market_value`.

Le détail complet (âge, taux, incidences) n'est pas dans la réponse, mais il est enregistré dans `calculations.evaluation` (JSON) et figure dans le rapport PDF.

---

## 6. Crédit et effets de bord

À chaque appel réussi, l'endpoint :

1. **Vérifie le crédit** de l'entité de l'utilisateur, uniquement si l'entité est de type **organisation** :
   `crédit = somme des quantités des transactions « performed » − nombre de calculs « success »`.
   Si le crédit est négatif, la réponse est 422 `Vous n'avez pas assez de crédit pour effectuer cette action`.
2. **Enregistre un `Calculation`** (statut `success`) : référence `EV-{AAAAMMJJHHmmss}`, avec un suffixe `-{XXXX}` si deux calculs tombent dans la même seconde. Il est rattaché à l'entité et à la caractéristique retenue. Ce calcul **consomme 1 crédit**, puisque le crédit est dérivé du nombre de calculs.
3. **Génère le rapport PDF** en file d'attente (`GenerateEvaluationReportPdfJob`) : `storage/evaluation_report/{référence}.pdf`.

Les vérifications des libellés et du prix ont lieu **avant** l'enregistrement : un appel en erreur 422 ne consomme pas de crédit.

> La vérification refuse seulement un crédit **déjà négatif**. Une organisation à 0 crédit peut donc encore faire un calcul et passer à −1. C'est la même règle que sur l'endpoint par identifiants.

---

## 7. Erreurs

| Code | Cas | Format |
|---|---|---|
| `401` | Token absent ou invalide | `{"message": "Unauthenticated."}` |
| `422` | Validation des champs | `{"message": "…", "errors": {"champ": ["message"]}}` |
| `422` | Erreur métier (tableau ci-dessous) | `{"errors": [{"status": 422, "title": "…", "detail": "<message>"}]}` |

Exemple de validation :

```json
{
  "message": "La marque est requise. (et 1 erreur en plus)",
  "errors": {
    "brand": ["La marque est requise."],
    "vehicle_mileage": ["Le kilométrage du véhicule est requis."]
  }
}
```

Exemple d'erreur métier :

```json
{
  "errors": [{
    "status": 422,
    "title": "Oops. Something went wrong. Please try again or contact support",
    "detail": "L'usage Transport marchandises n'est pas défini pour le genre Voiture Particulière"
  }]
}
```

Messages métier (`errors[0].detail`), dans l'ordre où ils sont vérifiés :

| Message | Cause |
|---|---|
| `Vous n'avez pas assez de crédit pour effectuer cette action` | Organisation au crédit négatif |
| `Marque introuvable : {brand}` | Aucune marque avec ce libellé ou ce code |
| `Modèle introuvable pour la marque {marque} : {vehicle_model}` | Le modèle n'existe pas dans cette marque |
| `Genre de véhicule introuvable : {vehicle_genre}` | |
| `Usage introuvable : {usage}` | |
| `Énergie introuvable : {vehicle_energy}` | |
| `L'usage {usage} n'est pas défini pour le genre {genre}` | Pas de ligne `vehicle_genre_usages` pour ce couple |
| `Aucune caractéristique pour {marque} {modèle} ({énergie}, {genre} / {usage})` | Aucune version de ce modèle avec cette énergie et ce genre/usage |
| `Aucun prix enregistré pour {marque} {modèle} ({énergie})` | Les versions trouvées n'ont aucun prix daté et positif |
| `Impossible de calculer la dépreciation de ce usage de véhicle` | Taux théorique ≤ 0 : table de dépréciation absente ou incomplète pour ce genre/usage et cet âge |

---

## 8. Différences avec l'endpoint par identifiants

| | `depreciation-tables/calculate-theoretical-market-value` | `external/market-value-calculate` |
|---|---|---|
| Désignation du véhicule | hashIds : caractéristique, genre, usage, prix | Libellés ou codes |
| Valeur à neuf | Prix choisi par le client (`price_id`) | Prix le plus proche de la mise en circulation (§4) |
| `expertise_date` | Obligatoire | Facultative (aujourd'hui par défaut) |
| `license_plate`, `serial_number`, `insured` | Obligatoires | Facultatifs |
| Réponse | Calculation complet, crédit restant, lien PDF | `vehicle_market_value`, `price` et `remaining_credit` |
| Crédit, Calculation, PDF | Oui | Oui (identique) |
