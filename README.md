# 💰 ERP Prix Spécifiques

**Module de synchronisation des tarifs personnalisés ERP pour la suite K-360.**  
Il récupère les prix finaux de chaque client depuis l'ERP et les applique dans PrestaShop via un système de groupes par **costLevel**, optimisant massivement le nombre d'entrées en base de données.

> 💡 Un client qui paye toujours le même tarif qu'un autre se retrouve dans le même groupe — un seul prix spécifique sert des dizaines de clients.

---

## 📖 Sommaire

1. [Concept — Le regroupement par costLevel](#-concept--le-regroupement-par-costlevel)
2. [Fonctionnement technique](#-fonctionnement-technique)
3. [Architecture](#-architecture)
4. [Installation](#-installation)
5. [Prérequis](#-prérequis)
6. [Tâches Automatisées (CRON)](#-tâches-automatisées-cron)
7. [Base de données](#-base-de-données)
8. [Bonnes pratiques](#-bonnes-pratiques)

---

## 🧠 Concept — Le regroupement par costLevel

L'ERP retourne pour chaque article et chaque client un champ `costlevelDesignation` (ex: `"Prix public"`, `"Tarif Pro"`, `"Tarif Revendeur"`).

Plutôt que de créer un prix spécifique par client et par produit (ce qui exploserait la table `ps_specific_price`), le module **regroupe tous les clients ayant le même costLevel** dans un groupe PrestaShop dédié.

### Exemple

| Client | Produit | Prix public | Prix final | costLevel |
|--------|---------|-------------|------------|-----------|
| Client A | Pompe X | 300 € | 240 € | Tarif Pro |
| Client B | Pompe X | 300 € | 240 € | Tarif Pro |
| Client C | Pompe X | 300 € | 270 € | Tarif Revendeur |

➡️ Résultat : **2 prix spécifiques** (un par groupe) au lieu de 3 prix individuels.  
Sur 644 articles × N clients, le gain est considérable.

---

## ⚙️ Fonctionnement technique

La synchronisation se déroule en **6 phases** :

### Phase 1 — Collecte des données ERP
Pour chaque client ayant un code ERP (via `ps_customer_erp`), l'API est interrogée pour récupérer tous ses articles avec `prixPublic`, `prixFinal` et `costlevelDesignation`.

Seuls les articles avec une réduction réelle sont retenus (`prixFinal < prixPublic`).

La réduction est calculée en **HT** :
```
reduction = prixPublic - prixFinal
```

### Phase 2 — Création des groupes costLevel
Pour chaque costLevel distinct détecté, un groupe PrestaShop est créé s'il n'existe pas déjà (`ps_group` / `ps_group_lang`). Les nouveaux groupes sont créés avec :
- `price_display_method = 1` (affichage HT)
- `show_prices = 1`
- Tous les modules activés pour ce groupe (`ps_module_group`)

### Phase 3 — Nettoyage des anciens prix
Les prix spécifiques (`ps_specific_price`) des groupes costLevel gérés par ce module sont supprimés avant recréation.

### Phase 4 — Création des prix spécifiques
Un prix spécifique est créé par combinaison **groupe costLevel × produit** :
- `reduction_type = 'amount'` (montant fixe HT)
- `reduction_tax = 0` (appliqué HT)
- `id_customer = 0` (s'applique à tout le groupe, pas à un client individuel)

### Phase 5 — Mapping clients
La table `ps_customer_costlevel` est reconstruite (TRUNCATE + INSERT) pour tracer quel client est associé à quel groupe pour quel produit.

### Phase 6 — Assignation aux groupes
Chaque client est ajouté aux groupes costLevel correspondants via `ps_customer_group`. Son groupe par défaut est mis à jour pour que PrestaShop applique les prix en priorité.

La priorité des prix spécifiques est configurée :
```
PS_SPECIFIC_PRICE_PRIORITIES = id_shop;id_currency;id_country;id_group
```

---

## 🏗 Architecture

```
erppricesync/
├── views/css/admin.css     Styles partagés avec la suite K-360
├── erppricesync.php        Module principal (sync, rendu, install)
└── cron.php                Point d'entrée CLI pour l'automatisation
```

---

## 🚀 Installation

1. Uploader `erppricesync.zip` via **Modules > Gestionnaire de modules > Uploader un module**
2. Installer le module
3. La table `ps_customer_costlevel` est créée automatiquement

---

## 📋 Prérequis

| Prérequis | Raison |
|-----------|--------|
| `erpsync` installé et configuré | Fournit `ErpApiClient`, `ERP_API_URL`, `ERP_USERNAME`, `ERP_SECRET` |
| `erpcustomer` avec codes ERP renseignés | Sans code ERP, aucun client n'est traité |
| Produits synchronisés via `erpsync` | Les articles doivent exister dans `ps_erp_mapping` pour être trouvés |

⚠️ **Ordre d'exécution obligatoire** :
```
1. erpsync    → synchroniser les produits
2. erppricesync → synchroniser les prix
```

---

## ⏲ Tâches Automatisées (CRON)

**Exécution recommandée : tous les jours à 3h** (après erpsync à 2h)

```bash
0 3 * * * php /chemin/absolu/modules/erppricesync/cron.php
```

### Sortie du CRON

```
=== ERP Prix Spécifiques - CRON (costLevel) ===
2026-01-01 03:00:00

Phase 1 : Collecte des données ERP...
  Client client@exemple.fr...

Phase 2 : Création des groupes costLevel...
  Groupe créé : Tarif Pro (id=12)

Phase 3 : Nettoyage des anciens prix...

Phase 4 : Création des prix spécifiques...
  856 prix créés

Phase 5 : Création des mappings et ajout aux groupes...
  4820 mappings créés

Phase 6 : Ajout des clients aux groupes...
  Client 42 : 1 groupes ajoutés

=== Résultats ===
Clients traités : 15
Groupes créés   : 3
Prix créés      : 856
Mappings créés  : 4820
Erreurs         : 0
Terminé à 2026-01-01 03:02:31
```

---

## 📊 Base de données

### Table créée par le module

**`ps_customer_costlevel`**

| Colonne | Type | Description |
|---------|------|-------------|
| `id_customer_costlevel` | INT AUTO_INCREMENT | Clé primaire |
| `id_customer` | INT | ID client PrestaShop |
| `id_product` | INT | ID produit PrestaShop |
| `costlevel_designation` | VARCHAR(100) | Nom du costLevel ERP |
| `id_group` | INT | ID groupe PrestaShop associé |
| `date_add` / `date_upd` | DATETIME | Horodatage |

Contrainte UNIQUE sur `(id_customer, id_product)`.

### Tables natives PrestaShop utilisées

| Table | Usage |
|-------|-------|
| `ps_specific_price` | Prix spécifiques créés par groupe costLevel |
| `ps_group` / `ps_group_lang` | Groupes costLevel créés automatiquement |
| `ps_customer_group` | Association client → groupes costLevel |
| `ps_module_group` | Activation des modules pour les nouveaux groupes |

---

## 🛠 Bonnes pratiques

- **Ne pas supprimer manuellement** les groupes costLevel dans PrestaShop — le module les regère à chaque sync
- Utiliser le bouton **"Nettoyer les prix"** avant de changer de stratégie tarifaire
- Vérifier que `PS_GROUP_FEATURE_ACTIVE = 1` dans la configuration PrestaShop (le module le fait automatiquement)
- Les prix s'affichent uniquement **quand le client est connecté** — comportement normal des prix de groupe
- Le CRON doit être lancé **après** celui d'erpsync pour que les nouveaux produits soient déjà dans `ps_erp_mapping`

---

## 👨‍💻 Support & Auteur

| | |
|-|-|
| **Développeur** | Dylan HEYRAUD |
| **Version** | 1.0.0 |
| **Compatibilité** | PrestaShop 1.7.x / 8.x |
| **Suite K-360** | `erpsync` · `erppricesync` · `erpcustomer` · `erpdocs` |

---

*© 2026 — Dylan HEYRAUD*
