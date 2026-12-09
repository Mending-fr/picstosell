# Cahier des charges : module Inventaire (web + mobile)

**Version 2.1, 09/12/2026.**
Source : expression de besoin « Spéc appli inventaire » (concessions Audi et Seat/Cupra, 4 sociétés, Ifs et St Lo), complétée par les décisions MENDING et les éléments reçus du client (trames d'export VN, VO, VD ; DMS Eris Motors).

Objectif du client : rapprocher de façon fiable, rapide et sécurisée l'inventaire physique des véhicules avec le stock théorique, pour l'inventaire du **31/12 au matin**.

### Décisions de la version 2

| # | Décision |
|---|---|
| D1 | Deux notions coexistent, activées par paramètre et accordées par droit : **inventaire simple** et **inventaire complet** |
| D2 | Les types **VN / VO / VR / VD** s'activent par dossier : le **groupe** fixe les types par défaut de ses garages, et le groupe peut les modifier à la main garage par garage |
| D3 | Un filtre permet de voir les véhicules **présents dans l'inventaire mais pas dans le showroom** |
| D4 | Un véhicule a **toujours un type** (VN, VO, VR ou VD) et peut être **ajouté au showroom** si besoin |
| D5 | **VIN ou plaque** : l'un des deux suffit, au moins l'un des deux est obligatoire |
| D6 | Les **garages et les groupes** gèrent leur liste de **lieux**, et peuvent **affecter un ou plusieurs types de véhicule à une zone** |
| D7 | Chaque lecture est **horodatée** ; en cas de double scan, **la dernière lecture fait foi** |
| D8 | Pendant le comptage, on **scanne seulement**. Les OR (et les autres justificatifs) ne se scannent pas : ils se **signalent à la fin**, lors d'une **validation d'inventaire** où l'on relève et traite les anomalies |

---

## 1. Ce qui existe déjà

| Brique | Mobile (`picstosell-app`) | Web / serveur (`picstosell`) |
|---|---|---|
| Tour d'inventaire à pied, plaques lues en direct sur le téléphone | `app/inventory/index.tsx`, `src/inventory-tour.ts` | `InventoryController@reads`, `InventoryMatcher` |
| Lecture par l'IA d'une image quand le téléphone n'y arrive pas | `src/inventory-upload.ts` | `ReadInventoryFrame` |
| Hors ligne (tour enregistré, envoi repris au retour du réseau) | `inventory-tour.ts`, `fleet-cache.ts` | lectures horodatées acceptées en différé |
| Lieux d'inventaire par garage | choix du lieu au départ | `inventory_locations` |
| Position GPS et photo de preuve de chaque plaque | oui | `inventory_plates.lat/lng`, `frame_id`, carte |
| Heure de lecture, la plus récente donne la position | oui | `inventory_plates.seen_at` (dans un tour) |
| Écarts : trouvées / non vues / hors parc / vues dans un autre lieu | écran `inventory/[id].tsx` | `Inventory::toApi`, `InventoryView.vue` |

Ce socle devient l'**inventaire simple** (D1). L'**inventaire complet** s'ajoute par-dessus.

**Rôles actuels** : `super_admin`, `manager`, `photographer`. Un utilisateur est rattaché à un seul garage (`users.garage_id`). Pas de notion de groupe.

---

## 2. Deux notions d'inventaire (D1)

| | Inventaire simple | Inventaire complet |
|---|---|---|
| Usage | Contrôle ponctuel d'un lieu (« qu'y a-t-il sur le parc ce matin ? ») | Inventaire officiel (31/12), sur plusieurs garages du groupe |
| Périmètre | Un garage, un lieu | Une campagne : plusieurs garages, zones, équipes |
| Référence comparée | Les véhicules du garage, pour les types activés | Le **stock théorique importé** (export DMS), figé pour la campagne |
| Préparation | Aucune | Import du stock, zones, équipes et affectations |
| Pendant le comptage | Scan seul | Scan seul (aucune justification, aucun OR) |
| Fin | Trouvés / non vus / hors parc / ailleurs | **Validation d'inventaire** : relevé des anomalies, signalement (OR, atelier, VR…), correction, validation, exports |
| Activation | Paramètre `inventaire simple` du garage | Paramètre `inventaire complet` du garage (et du groupe pour une campagne multi-garages) |

Les deux partagent le même écran de scan sur le mobile ; seul le contexte change (lieu libre ou zone affectée dans une campagne).

---

## 3. Organisation, paramètres et droits

### 3.1 Groupes et dossiers

- Nouveau niveau **groupe** au-dessus des garages (ex. le client : 4 sociétés, 4 sites, 1 groupe).
- Un **garage** (= un dossier) appartient au plus à un groupe. Un garage sans groupe garde son fonctionnement actuel.
- Un utilisateur peut accéder à **plusieurs garages** d'un groupe (table d'accès avec un rôle par garage) ; un administrateur de groupe accède à tous les garages du groupe.

### 3.2 Paramètres et héritage (D1, D2)

Valeur appliquée à un garage = **réglage du garage s'il existe**, sinon **défaut du groupe**, sinon **défaut de la plateforme**.

| Paramètre | Défaut plateforme | Réglé par |
|---|---|---|
| Inventaire simple activé | oui | groupe (défaut) / groupe, garage par garage |
| Inventaire complet activé | non | groupe (défaut) / groupe, garage par garage ; Mending pour l'ouvrir commercialement |
| Types actifs (VN, VO, VR, VD) | VO seul | groupe (défaut) / groupe, garage par garage |
| Showroom activé | oui | inchangé |

Règles :
- Un type désactivé n'apparaît ni dans les filtres, ni à l'import, ni à la création manuelle. Les véhicules existants de ce type ne sont pas supprimés : ils sont masqués et signalés à l'administrateur.
- Écran **Groupe › Paramètres** : défauts du groupe, puis tableau garage par garage avec « hérité » ou « personnalisé », et un bouton pour revenir à la valeur du groupe.
- Toute modification de paramètre est journalisée (qui, quand, ancienne et nouvelle valeur).

### 3.3 Droits

Droits élémentaires, regroupés en rôles :

| Droit | Description |
|---|---|
| `inventory.simple` | Lancer un inventaire simple et voir ses résultats |
| `inventory.full.count` | Compter dans une campagne, sur les zones affectées |
| `inventory.full.declare` | À la validation, signaler les anomalies (OR, atelier, Rent, VD en congé) et joindre des pièces |
| `inventory.full.manage` | Créer une campagne, importer le stock, affecter zones et équipes, clôturer le comptage, traiter les anomalies, valider, exporter |
| `vehicles.showroom` | Ajouter un véhicule au showroom ou l'en retirer |
| `settings.locations` | Gérer les lieux et zones du garage |
| `settings.group` | Gérer les paramètres, lieux et accès du groupe et de ses garages |

| Rôle | Droits |
|---|---|
| Mending (`super_admin`) | tous |
| Administrateur de groupe (nouveau) | tous, sur les garages du groupe |
| Gérant (`manager`) | `inventory.simple`, `inventory.full.manage`, `inventory.full.count`, `vehicles.showroom`, `settings.locations` (sur son garage) |
| Responsable atelier / Rent (nouveau) | `inventory.full.declare`, `inventory.full.count` |
| Compteur (nouveau) | `inventory.full.count`, `inventory.simple` |
| Photographe (`photographer`) | inchangé, plus `inventory.simple` si le garage le souhaite |

Un droit n'a d'effet que si le paramètre correspondant est activé sur le garage.

---

## 4. Véhicules (D3, D4, D5)

### 4.1 Un seul registre de véhicules

Le stock du garage et le showroom partagent la même table `vehicles` :

- **`type`** obligatoire : `VN`, `VO`, `VR` ou `VD`, parmi les types actifs du garage.
- **`in_showroom`** (oui/non) : le véhicule suit le circuit photo et peut être publié. Un véhicule importé du DMS arrive **hors showroom** ; on l'y ajoute en un clic si besoin (droit `vehicles.showroom`), ce qui le passe en « à photographier ».
- **Identifiant** : `vin` et `plate` deviennent tous deux facultatifs, avec la règle **au moins l'un des deux**. Un VN non immatriculé n'a que son VIN ; un VO saisi au parc peut n'avoir que sa plaque.
- Unicité dans un garage : un même VIN (ou, à défaut, une même plaque) ne peut exister qu'une fois parmi les véhicules non archivés.

**Migration de l'existant** : tous les véhicules actuels deviennent `type = VO`, `in_showroom = oui`. Rien ne change pour les garages qui n'utilisent que le showroom.

Le site public, le showroom et les documents ne montrent que les véhicules `in_showroom = oui`.

### 4.2 Filtres de la liste des véhicules (web)

- **Où** : Tous / Dans le showroom / **Hors showroom (inventaire seul)** (D3)
- **Type** : VN, VO, VR, VD (seulement les types actifs)
- **Dernière lecture** : lieu, date, jamais vu
- **Source** : saisi à la main / importé du DMS
- Recherche par VIN complet, 6 derniers caractères du VIN, ou plaque.

### 4.3 Mobile

Saisie ou scan : plaque **ou** VIN, le type est demandé à la création (pré-rempli selon la zone, voir 5.2).

---

## 5. Lieux et zones (D6)

### 5.1 Deux niveaux de lieux

- **Lieux du groupe** : lieux partagés par plusieurs garages, par ex. le **local de stockage déporté** d'Ifs. Gérés avec `settings.group`.
- **Lieux du garage** : parc, hall d'exposition, atelier, carrosserie, aire de préparation… Gérés avec `settings.locations`.
- Un garage voit ses lieux et ceux de son groupe. Les lieux actuels (`inventory_locations`) deviennent des lieux du garage.

### 5.2 Types de véhicule affectés à une zone

- Un lieu peut être découpé en **zones** (ex. « Parc VO rangée A », « Hall Audi »). Une zone sans découpage = le lieu entier.
- On peut affecter **un ou plusieurs types** à une zone (ex. Hall Audi : VN, VD ; Parc arrière : VO).
- Effets :
  - au scan, un véhicule dont le type ne correspond pas à la zone est **signalé** (« VN trouvé dans une zone VO »), sans bloquer ;
  - à la création d'un véhicule depuis une zone, le type est pré-rempli ;
  - dans une campagne, les véhicules attendus d'une zone sont ceux de ses types et de son garage, ce qui donne à chaque binôme une liste « à trouver ici ».

---

## 6. Lectures : horodatage et dernière lecture (D7)

- Chaque scan crée une **lecture** : véhicule (ou plaque/VIN inconnu), utilisateur, appareil, garage, lieu, zone, position GPS, photo éventuelle, **heure du téléphone** et heure de réception.
- L'heure retenue est celle du téléphone, plafonnée à l'heure du serveur (un téléphone en avance ne doit pas l'emporter). C'est déjà la règle de l'inventaire simple.
- **La dernière lecture fait foi** : pour chaque véhicule, la lecture la plus récente donne son lieu, sa zone, sa position et la personne qui l'a vu en dernier. Ça vaut dans un tour, entre les tours d'une campagne, et entre deux équipes qui scannent le même véhicule.
- Une lecture arrivée en retard (téléphone hors réseau) avec une heure plus ancienne **n'écrase pas** une lecture plus récente.
- Toutes les lectures restent visibles dans l'historique du véhicule : un double scan n'est jamais une erreur, il apparaît comme « vu 2 fois, dernière fois par l'équipe B à 9 h 14, zone Atelier ».

---

## 7. Import du stock théorique (Eris Motors)

Le DMS du client est **Eris Motors** (ex-Ericauto), édité par Nextlane. Les trames reçues (VN, VO, VD) sont des exports « Déversement stock … Tous lieux Toutes marques au JJ/MM/AAAA ».

### 7.1 Format constaté

| Élément | Valeur |
|---|---|
| Encodage | Windows-1252 (à convertir en UTF-8) |
| Séparateur, fins de ligne | point-virgule, CRLF |
| Structure | ligne d'en-tête, une ligne par véhicule, une ligne vide, ligne de pied avec le **type** et la **date du stock** |
| Colonnes | 36, identiques pour VN, VO, VD |

### 7.2 Colonnes retenues

| Colonne Eris Motors | Champ |
|---|---|
| Chassis | `vin` |
| Immatriculation | `plate` |
| Vn-Vo, Groupe Veh, ligne de pied | `type` (contrôle de cohérence entre les trois) |
| Lieu | garage et lieu attendus (table de correspondance à paramétrer par groupe) |
| Dossier | n° de dossier DMS, affiché et exporté |
| Marque, Libellé Modèle, Couleur, Puissance, Date mise circulation, KMS | fiche véhicule |
| Date Réception, Stock Au | ancienneté dans le stock |

**Colonnes ignorées et non stockées** : prix d'achat HT/TTC, prix options, réparations, prix de vente, montant d'expertise, cotes, primes, ventes annexes, n° et nom du client, acheteur, vendeur, compagnie. Elles ne servent pas à l'inventaire et contiennent des données personnelles et financières.

### 7.3 Comportement de l'import

1. Dépôt d'un ou plusieurs fichiers ; détection automatique du format Eris Motors, sinon correspondance des colonnes à la main (mémorisée).
2. **Aperçu** avant validation : nouveaux véhicules, véhicules mis à jour, lignes en erreur (ni VIN ni plaque, VIN invalide, type désactivé, lieu inconnu), doublons dans le fichier.
3. À la validation : rapprochement avec les véhicules existants **par VIN, puis par plaque** ; création des nouveaux véhicules **hors showroom** ; mise à jour des champs DMS sans toucher aux photos ni aux prix du showroom.
4. Pour une campagne, l'import est **figé** (instantané) : les changements ultérieurs du stock ne modifient pas une campagne en cours ou clôturée.
5. Un véhicule présent avant mais absent du nouvel export est signalé « sorti du stock DMS », jamais supprimé automatiquement.

---

## 8. Fin d'inventaire : validation et anomalies (D8)

Le comptage et le traitement des écarts sont **deux temps séparés**. Sur le terrain, on scanne ; tout ce qui explique un écart (OR en cours, véhicule à l'atelier, VR chez un client, VD chez un salarié…) se **signale à la fin**, au bureau, sur le web.

### 8.1 Étapes

1. **Clôture du comptage**
   - Chaque équipe termine ses zones sur le mobile (récapitulatif « attendus non vus dans la zone » pour un dernier passage).
   - Le responsable (droit `inventory.full.manage`) clôt le comptage de la campagne. Plus aucun scan n'est accepté, sauf les lectures hors ligne **faites avant la clôture** et envoyées ensuite (elles sont intégrées et signalées comme « arrivées après la clôture »).
2. **Relevé des anomalies** : calculé automatiquement sur la **dernière lecture** de chaque véhicule (D7).
3. **Signalement et traitement** des anomalies, une par une ou par lot, par les responsables (droits `inventory.full.manage` et `inventory.full.declare`).
4. **Validation de l'inventaire** par un responsable : l'inventaire est verrouillé, le PV et les exports sont produits.

### 8.2 Ce qui est relevé

| Situation | Anomalie ? |
|---|---|
| Vu sur son site, dans une zone compatible | non (conforme) |
| **Manquant** : attendu, jamais vu | oui |
| **Vu sur un autre site du groupe** | oui (à confirmer : transfert ou erreur de stock) |
| **Hors stock** : scanné, absent du stock théorique | oui |
| **Hors zone** : vu, mais dans une zone qui n'accepte pas son type | oui, information (peut être validé tel quel) |
| **Plaque et VIN discordants** : la plaque lue correspond à un véhicule et le VIN à un autre | oui |
| **Lecture incertaine** : plaque lue une seule fois, sans photo nette | oui, à confirmer |
| Vu plusieurs fois | non : la dernière lecture fait foi, l'historique reste consultable |

### 8.3 Signalements possibles

| Pour un manquant | Pour un hors stock |
|---|---|
| **OR en cours** (n° d'OR, pièce jointe facultative) | **Véhicule client** à l'atelier (n° d'OR) |
| À l'atelier / en carrosserie / sur l'aire de prépa | Véhicule d'un autre site du groupe |
| VR chez un client (n° de contrat, pièce jointe facultative) | Pas à nous (autre) |
| VD chez un salarié (nom, en congé) | Erreur de lecture (ignorer) |
| Sur un autre site du groupe | À ajouter au stock (création du véhicule, hors showroom) |
| Vendu / sorti du stock (erreur du stock théorique) | |
| Toujours manquant (reste en anomalie, avec commentaire) | |

Chaque signalement garde son **auteur**, son **heure** et un **commentaire**. Il peut être modifié tant que l'inventaire n'est pas validé.

**Aide au signalement** : si le client peut exporter d'Eris Motors la liste des **OR en cours** ou des **VR chez les clients**, on l'importe au moment de la validation ; les correspondances (par VIN ou plaque) sont **proposées** en un clic, jamais appliquées sans confirmation. Sans export, la saisie se fait à la main.

### 8.4 Validation

- Écran récapitulatif : nombre de véhicules attendus, vus conformes, anomalies traitées par motif, anomalies restantes.
- **Validation impossible** tant qu'une anomalie n'a ni signalement ni « toujours manquant » assumé ; le responsable peut toutefois **valider avec réserves**, la liste des réserves figurant alors au PV.
- Une fois validé : verrouillé (lecture seule), PV PDF, export Excel (détail, anomalies et signalements), journal. Une réouverture n'est possible qu'avec le droit `inventory.full.manage`, et elle est journalisée.

### 8.5 Inventaire simple

L'inventaire simple garde son fonctionnement actuel : on termine le tour et on voit trouvés / non vus / hors parc / ailleurs, sans validation formelle (voir question 11).

---

## 9. Modèle de données (serveur Laravel)

Nouvelles tables :

- `groups` (id, name, settings json) ; `garages.group_id` nullable.
- `garage_user` (garage_id, user_id, role) pour l'accès multi-garages ; `users.group_id` + rôle `group_admin` pour l'administrateur de groupe.
- `settings` hérités : `groups.settings` et `garages.settings` (déjà présent) avec les clés `inventory_simple`, `inventory_full`, `vehicle_types` ; un service `EffectiveSettings` applique l'héritage.
- `settings_audit` (cible, clé, ancienne valeur, nouvelle valeur, user, date).
- `inventory_locations` : `group_id` nullable en plus de `garage_id` (l'un des deux).
- `inventory_zones` : location_id, name, `vehicle_types` json, position.
- `inventory_campaigns` : group_id ou garage_id, name, scheduled_at, status (`draft`, `open`, `counting`, `validating`, `validated`), counting_closed_by, counting_closed_at, validated_by, validated_at, `with_reserves`.
- `inventory_teams`, `inventory_team_members`, `inventory_team_zones`.
- `inventory_expected` (instantané du stock d'une campagne) : campaign_id, vehicle_id, garage_id attendu, location_id attendu, type, dossier, import_id.
- `inventory_imports` : fichier, auteur, date du stock lue dans le pied, compteurs, rapport d'erreurs.
- `inventory_reads` : une ligne par lecture (vehicle_id nullable, plate, vin, user_id, device_id, garage_id, location_id, zone_id, inventory_id, campaign_id, lat, lng, frame_id, read_at, received_at).
- `inventory_anomalies` : campaign_id, vehicle_id ou plate/vin, kind (`missing`, `other_site`, `not_in_stock`, `wrong_zone`, `id_mismatch`, `uncertain`), computed_at.
- `inventory_resolutions` : anomaly_id, outcome (`repair_order`, `workshop`, `bodyshop`, `prep_area`, `customer_rental`, `employee`, `other_site`, `sold_or_stock_error`, `customer_vehicle`, `not_ours`, `read_error`, `add_to_stock`, `still_missing`), reference (n° d'OR, de contrat…), comment, user, date.
- `inventory_attachments` : resolution_id, kind (`repair_order`, `rental_contract`, `other`), path, uploaded_by.
- `inventory_reference_lists` : listes importées au moment de la validation (OR en cours, VR chez les clients), pour proposer des correspondances.

Changements :

- `vehicles` : `type` (non nul, défaut `VO`), `in_showroom` (défaut oui pour l'existant), `plate` nullable, contrainte « VIN ou plaque », `dms_dossier`, `source` (`manual`, `dms_import`), `last_read_id`.
- `inventories` (tours) : `campaign_id`, `zone_id`, `team_id` nullables. Sans campagne = inventaire simple.
- `inventory_plates` reste le résumé d'un tour (pour l'existant) ; la traçabilité et la règle « dernière lecture » s'appuient sur `inventory_reads`.
- `PlateReader` : normalisation et contrôle du VIN (17 caractères, sans I, O, Q ; clé de contrôle en indication seulement, elle n'est pas obligatoire en Europe).

---

## 10. Web (back-office Vue)

1. **Groupe › Paramètres** : défauts (modules, types), tableau par garage (hérité / personnalisé), accès des utilisateurs, lieux du groupe.
2. **Garage › Lieux et zones** : lieux, zones, types affectés à chaque zone.
3. **Véhicules** : colonne et filtre de type, filtre « Hors showroom », action « Ajouter au showroom », fiche avec l'historique des lectures.
4. **Inventaires** : onglet *Simples* (existant) et onglet *Campagnes* (si inventaire complet activé).
5. **Campagne** : préparation (import Eris Motors avec aperçu, zones, équipes, affectations), suivi en direct le jour J (avancement par zone et par équipe, carte), clôture du comptage.
6. **Validation d'inventaire** : liste des anomalies (filtres par site, type, catégorie), signalement un par un ou par lot (OR, atelier, VR, VD, autre site, vendu…), import facultatif des OR en cours et des VR pour proposer des correspondances, récapitulatif, validation (avec ou sans réserves), PV PDF et export Excel.

## 11. Mobile (Expo, iPhone)

1. Accueil selon les droits : **Inventaire simple** (choix du lieu) et/ou **Mes zones** (campagne du jour, équipe, zones, avancement). Tout est téléchargé à l'avance pour démarrer sans réseau.
2. **Scan plaque ou VIN** dans le même écran : OCR du VIN à travers le pare-brise (torche, validation du format), code-barres si présent, saisie assistée par les derniers caractères à partir du stock attendu.
3. **Retour immédiat** après chaque scan : attendu ici / attendu sur un autre site / hors zone (type) / déjà vu par l'équipe X à 8 h 12 (la nouvelle lecture devient la dernière) / inconnu.
4. **Pas de justification ni d'OR sur le terrain** : le mobile sert à scanner. Seule la photo de preuve reste possible (horodatage incrusté par le serveur).
5. Fin de zone : véhicules attendus dans la zone et non vus, pour un dernier passage.
6. Chaque lecture part avec utilisateur, appareil, heure du téléphone, position ; la file hors ligne existante s'en charge.

---

## 12. Concurrents (pour mémoire)

| | PixVIN (Pixy / groupe Thorax, Nancy) | FleetSnap (lancé en 2025) |
|---|---|---|
| Plateformes | appli iOS et Android + web | application web seulement, **pas de hors ligne** |
| Tarif | licence annuelle par nombre de concessions, sur devis | dès 250 €/mois + 1 500 € de mise en service (5 sites) ; 425 €/mois avec envoi au DMS |
| Intégration DMS | aucune citée | DCSnet, I'Car ; Nextlane/Imaweb par fichiers plats, « aucun partenariat officiel » |
| Zones affectées, justification des écarts, pièces jointes | non | non |
| Références clients publiques | aucune | un cas anonymisé |

Personne n'a d'intégration native avec Eris Motors. Nos différences : hors ligne, zones et types, justifications, double niveau simple/complet, lien avec le showroom.

---

## 13. Distribution sur les iPhone (chemin critique)

Pas de configuration de build iOS de production dans le dépôt aujourd'hui. Il faut une version installable par le service informatique avant le 21/12.

- **Option A** (si le client a un outil de gestion des iPhone) : Apple Business Manager, app personnalisée réservée au client. Revue Apple de plusieurs jours.
- **Option B** (la plus rapide) : TestFlight (testeurs internes sans revue, ou externes avec revue bêta courte). Versions valables 90 jours.
- Dans les deux cas : compte Apple Developer de MENDING, `eas.json`, build iOS de production, textes d'autorisation caméra et localisation, compte de démo pour la revue. **À lancer cette semaine.**

---

## 14. Rétroplanning (au 09/12)

| Dates | Serveur | Web | Mobile | Autre |
|---|---|---|---|---|
| 09-10/12 | Groupes, accès multi-garages, paramètres hérités, droits | | `eas.json`, premier build iOS | Questions au client (section 16) |
| 10-11/12 | `vehicles.type`, `in_showroom`, VIN ou plaque, migration ; lieux groupe, zones et types | Paramètres groupe/garage ; lieux et zones ; filtres véhicules | Scan VIN (OCR + code-barres + saisie) | Soumission TestFlight / ABM |
| 12-14/12 | Import Eris Motors, `inventory_reads` et dernière lecture, campagnes, équipes | Import avec aperçu, campagnes, équipes et affectations | « Mes zones », retour immédiat, hors zone | |
| 15-16/12 | Clôture du comptage, anomalies, signalements, validation, exports, tests | Validation d'inventaire, suivi en direct, exports | Fin de zone | Build de recette |
| **17-18/12** | **Tests avec le client** sur un vrai parc et un vrai export | | | Corrections au fil de l'eau |
| 19-20/12 | Corrections | Corrections | Build final | |
| **21/12** | | | **Installation et formation** | Guide d'une page pour les compteurs |
| 22-30/12 | Gel des fonctions | | | Import du stock définitif le 30/12 au soir |
| **31/12** | Astreinte le matin | | | **Inventaire** |

La version 2 ajoute du périmètre (groupes, paramètres hérités, droits, type et showroom sur les véhicules) sur un calendrier déjà serré. Priorités si quelque chose doit glisser :

- **P1** : groupe et paramètres (au minimum les types et l'activation des deux modes), type + VIN ou plaque + hors showroom, import Eris Motors, scan VIN, dernière lecture, clôture du comptage, relevé des anomalies, signalement manuel (dont OR), validation, export Excel.
- **P2** : zones et types de zone, équipes et affectations, validation avec réserves, écran de paramètres par garage avec héritage complet, rôles responsable et compteur.
- **P3** : import des OR et VR pour proposer les correspondances, pièces jointes des signalements, photo datée, PV PDF, suivi en direct, journal des paramètres.

---

## 15. Risques

- **Distribution iOS** : délai de revue Apple, risque principal.
- **Périmètre de la version 2** : la refonte des droits et des véhicules touche tout le back-office existant (showroom, site public, documents). Tests de non-régression indispensables sur un garage qui n'utilise que le showroom.
- **Lecture du VIN** à travers le pare-brise (reflets, gravure fine, lumière de décembre) : torche, code-barres, saisie assistée.
- **Correspondance des « Lieu » Eris Motors** avec nos garages et lieux : inconnue tant qu'on n'a pas de données réelles.
- **Horloges des téléphones** : la règle « dernière lecture » dépend de l'heure du téléphone ; plafonnée à l'heure du serveur, mais un téléphone en retard peut perdre face à un autre. Prévoir une vérification de l'heure au lancement de l'appli.
- **Données personnelles** : photos de collaborateurs, positions, contrats clients ; colonnes sensibles de l'export non stockées ; durée de conservation à fixer.

---

## 16. Questions ouvertes

Au client :
1. Le **fichier VR** (absent des trames reçues) et un **exemple avec une ligne remplie** (format des dates, des kilomètres, du VIN).
2. Les **valeurs possibles de « Lieu »** dans Eris Motors et leur correspondance avec les sites et sociétés.
3. Les **OR en cours** et les **VR chez les clients** peuvent-ils s'exporter d'Eris Motors ?
4. Comment le service informatique **installe les applis** sur les iPhone (outil de gestion, Apple Business Manager, à la main) ?
5. Nombre de **binômes** le jour J ; volume confirmé (estimation : environ 80 VO, 56 VN, 25 VD, plus les VR).
6. Usage attendu de la **photo avec le véhicule** (preuve de présence, contrôle, VD chez les salariés).
7. Pourquoi les solutions concurrentes n'ont pas été retenues.

En interne :
8. Un administrateur de groupe peut-il créer des garages, ou seulement Mending ?
9. Un gérant de garage peut-il **restreindre** les types activés par le groupe sur son garage, ou seul le groupe décide ?
10. Faut-il pouvoir changer le type d'un véhicule (ex. VD repris en VO) en gardant son historique ? (proposition : oui, changement journalisé)
11. L'inventaire simple doit-il aussi avoir une étape de validation avec relevé des anomalies, ou reste-t-il sans validation ?
12. Qui valide l'inventaire complet : le gérant de chaque garage pour son site, ou un responsable unique pour tout le groupe ?
