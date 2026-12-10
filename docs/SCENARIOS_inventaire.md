# Inventaire : scénarios d'utilisation

Chaque scénario indique qui agit, où, et ce qui le vérifie (test automatique `backend/tests/Feature/FullInventoryTest.php` ou parcours navigateur).

## 1. Mending installe le groupe

1. Mending (super admin) ouvre **Groupes**, crée « Groupe Normandie » et y range Audi Ifs et Audi St Lo. Il choisit les modules et les types par défaut.
2. Dans **Utilisateurs**, il invite l'administrateur du groupe (rôle « Administrateur du groupe », rattaché au groupe et pas à un garage).

Vérifié : création du groupe par l'API admin, garages rattachés, refus pour un non super admin.

## 2. Le groupe règle ses garages

1. L'administrateur du groupe ouvre **Groupe** : il coche l'inventaire complet et les types VN, VO, VD par défaut.
2. Il règle un garage à la main, par exemple l'inventaire simple coupé à St Lo. Chaque garage peut « hériter » du groupe, ou être activé ou coupé.
3. Dans « Accès aux autres garages », il ouvre Ifs à Bruno (compteur de St Lo, renfort) et St Lo au responsable d'Ifs.

Vérifié : héritage plateforme, puis groupe, puis garage. Un gérant de garage ne peut pas modifier les réglages du groupe (403). Les modules désactivés coupent les droits correspondants.

## 3. Droits par personne et type de véhicule

1. Dans **Réglages, Équipe et droits**, le gérant ouvre « Rôle et droits » d'une personne : il change son rôle (photographe, compteur, déclarant, gérant) et ajoute ou retire des droits précis (changer le type d'un véhicule, mettre au showroom, compter, signaler, piloter l'inventaire…).
2. Une personne autorisée change le type d'un véhicule (VO vers VD) depuis sa fiche. Le changement est historisé : il apparaît dans **Historique** sur la fiche et dans le **Journal**.
3. Un véhicule créé sans plaque mais avec un VIN est accepté ; sans les deux, il est refusé.

Vérifié : droit `vehicles.change_type` requis, historique, droit showroom, VIN ou plaque obligatoire.

## 4. Lieux et zones

Le gérant (ou le groupe pour les lieux communs) ouvre **Gestion de parc, Lieux et zones** : lieu « Parc », zones « Rangée VN » (VN seulement) et « Rangée VO » (VO seulement).

Vérifié : création des lieux et zones, restriction par type, utilisée ensuite pour l'anomalie « hors zone ».

## 5. Préparer un inventaire complet

1. Le responsable ouvre **Inventaire complet**, crée « Inventaire fin d'année » sur Ifs et St Lo (garages du même groupe auxquels il a accès).
2. Il importe le fichier « Déversement stock » d'Eris Motors (CSV, un par type). L'aperçu donne le nombre de lignes, la date du stock et les « Lieux » du DMS à faire correspondre : il associe « IFS PARC » à Ifs / Parc et « SAINT-LÔ » à St Lo, puis applique.
3. Les véhicules sont créés ou complétés (rapprochement par VIN puis par plaque) ; une fiche déjà au showroom garde ses données et y reste ; les véhicules importés sont hors showroom (**Gestion de parc, Stock, Hors showroom**).
4. Il crée les équipes : membres choisis parmi les personnes qui peuvent compter dans ces garages, et pour chacune des affectations (garage entier, lieu ou zone).

Vérifié : import (5 lignes, date 09/12/2026, correspondances), 4 créés et 1 mis à jour, showroom préservé, refus d'un membre sans accès au garage (« Alice n'a pas accès au garage Audi St Lo »), refus d'ouvrir sans équipe. Sans fichier importé, le stock attendu est celui des véhicules connus des types activés.

## 6. Compter

1. Le responsable clique **Ouvrir le comptage**.
2. Dans l'appli, Alice voit **Mes zones**, démarre une zone et scanne plaques et VIN (ou les saisit). Chaque lecture est horodatée ; si un véhicule est lu deux fois, la dernière lecture fait foi.
3. Le responsable suit l'onglet **Comptage** : avancement, par garage et par type, par équipe, dernières lectures (actualisé toutes les 15 secondes).

Vérifié : impossible de compter avant l'ouverture, zones de l'équipe visibles dans l'appli, « la dernière lecture fait foi » (un VO lu d'abord en zone VN puis en zone VO est conforme), suivi exact.

## 7. Clôturer et relever les anomalies

**Clôturer le comptage** calcule les anomalies :

- **Manquant** : attendu, jamais lu ;
- **Vu sur un autre site** : lu dans un autre garage du groupe ;
- **Hors zone** : lu dans une zone réservée à un autre type ;
- **Hors stock** : lu nettement mais absent du stock attendu ;
- **Plaque et VIN discordants** : la plaque et le VIN lus désignent deux véhicules différents ;
- **Lecture incertaine**.

Une lecture qui arrive après la clôture (téléphone resté hors réseau) est acceptée, marquée « en retard », et les anomalies sont recalculées.

Vérifié : tous les cas ci-dessus, et la lecture tardive.

## 8. Signaler les anomalies (OR, VR…) et valider

1. Un déclarant (ou le responsable) ouvre **Validation** et signale chaque anomalie avec un motif adapté à son type : OR en cours, véhicule à l'atelier, VR chez un client, transfert confirmé, à ajouter au stock (avec son type)… Il peut ajouter une référence, un commentaire et une pièce jointe (bon d'OR, contrat).
2. Pour aller vite, il importe la liste des OR en cours ou des VR prêtés (CSV) : PicsToSell propose les signalements des manquants qui s'y trouvent. Il peut aussi signaler plusieurs anomalies en lot, avec un motif commun.
3. Le responsable clique **Valider l'inventaire**. S'il reste des anomalies non signalées, il valide « avec réserves » et doit les décrire.
4. Après validation, l'inventaire est verrouillé (plus de lecture ni de signalement), les véhicules « à ajouter au stock » sont créés hors showroom, le **Procès-verbal PDF** et l'**Export Excel** sont disponibles.
5. Tant que l'inventaire n'est pas validé, **Rouvrir le comptage** reste possible ; les signalements déjà faits sont gardés.

Vérifié : un compteur ne peut pas signaler, motif hors liste refusé, type requis pour « à ajouter au stock », le déclarant ne peut pas valider, validation refusée si une anomalie reste ouverte sans réserves, réserves obligatoires, verrouillage, ajout au stock, suggestions depuis la liste d'OR, signalement en lot, réouverture, PV et export. Parcours complet aussi rejoué dans le navigateur (signalement des 5 anomalies, validation, téléchargement du PV et de l'Excel).

## 9. Inventaire simple

Quand le module est actif pour le garage, un compteur lance un tour du parc depuis l'appli (sans fichier ni équipes) ; le gérant consulte les **Inventaires simples** dans **Gestion de parc**. Coupé par le groupe pour un garage, il est refusé (403).

## 10. Journal

Chaque action est tracée (création, import, ouverture, lectures, clôture, signalements, validation, changements de type, de droits et d'accès). Le journal est consultable dans **Réglages, Journal** et dans l'onglet **Journal** de chaque inventaire.
