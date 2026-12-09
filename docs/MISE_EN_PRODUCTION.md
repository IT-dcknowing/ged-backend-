# Mise en production sur cPanel

Hébergement cPanel avec Terminal (SSH), PHP 8.3 ou plus, application sur le domaine principal (`public_html`). Le code se déploie depuis la branche `main` du dépôt GitHub `IT-dcknowing/GED-DC-KNOWING`.

## Organisation sur le serveur

```
/home/UTILISATEUR/
├── ged-dc-knowing/          application Laravel (code, vendor, .env, storage) : HORS du web
└── public_html/             seul dossier accessible depuis le navigateur
    ├── .well-known/  cgi-bin/  .htaccess  .user.ini  php.ini   ← créés par cPanel : à CONSERVER
    ├── index.php             point d'entrée de l'API (deploy/cpanel/index.php)
    ├── index.html, assets/…  interface compilée (frontend/dist)
    └── favicon.svg, …
```

Ni le `.env`, ni les clés de chiffrement, ni les fichiers chiffrés ne sont dans `public_html`.

## Limites d'un hébergement mutualisé

| Fonction | Sur cPanel mutualisé |
|----------|----------------------|
| Chiffrement des documents, toutes les fonctions de l'application | Oui |
| Lecture du texte des PDF, recherche dans le contenu, valeurs proposées | Oui (bibliothèque PHP) |
| Traitements en arrière-plan | Oui, par le cron (`GED_QUEUE_VIA_SCHEDULER=true`), chaque minute |
| Antivirus ClamAV | En général non (sauf si l'hébergeur fournit un démon `clamd` accessible) : fichiers « Non analysés » |
| OCR des images et des PDF scannés, aperçu des fichiers Office | Non (Tesseract, LibreOffice et dossier en mémoire non installables) |

Pour l'antivirus, l'OCR et la conversion Office, un serveur VPS est nécessaire (voir `docs/conception/TRAITEMENTS_DOCUMENTS.md`).

## 1. Préparation dans cPanel

1. **Version de PHP** (MultiPHP Manager) : PHP 8.3 (ou 8.4) pour le domaine.
2. **Extensions PHP** (« Select PHP Version » › Extensions, selon l'hébergeur) : `openssl`, `sodium`, `pdo_mysql`, `mbstring`, `fileinfo`, `gd`, `zip`, `xml`, `curl`, `bcmath`, `intl`, OPcache.
3. **Base de données** (MySQL Database Wizard) : créer une base et un utilisateur avec tous les droits sur elle. Noter les noms complets (préfixés par l'utilisateur cPanel) et le mot de passe.
4. **Adresse d'envoi des e-mails** (Email Accounts) : par exemple `noreply@domaine`. Noter le serveur SMTP, le port (465) et le mot de passe.
5. **SSL** (SSL/TLS Status) : vérifier que AutoSSL a délivré le certificat du domaine.

## 2. Récupérer le code (Terminal)

Le dépôt est privé : autoriser le serveur à le lire avec une clé de déploiement en lecture seule.

```bash
ssh-keygen -t ed25519 -C "deploiement GED" -f ~/.ssh/ged_deploy -N ""
cat ~/.ssh/ged_deploy.pub
```

Ajouter cette clé publique dans GitHub : dépôt › Settings › Deploy keys › Add deploy key (sans écriture). Puis :

```bash
cat >> ~/.ssh/config <<'EOF'
Host github-ged
    HostName github.com
    User git
    IdentityFile ~/.ssh/ged_deploy
EOF
cd ~
git clone -b module/gestion-documents git@github-ged:IT-dcknowing/GED-DC-KNOWING.git ged-dc-knowing
cd ged-dc-knowing
php -v          # doit afficher 8.3 ou plus ; sinon utiliser /opt/cpanel/ea-php83/root/usr/bin/php
composer -V     # si absent : php -r "copy('https://getcomposer.org/installer','composer-setup.php');" && php composer-setup.php
composer install --no-dev --optimize-autoloader     # ou : php composer.phar install --no-dev --optimize-autoloader
```

## 3. Fichier .env de production

```bash
cp .env.example .env
php artisan key:generate
php artisan ged:keys-generate --id=k2026     # clé maîtresse : copier la ligne affichée
php artisan ged:keys-generate --id=index     # clé d'empreinte : garder seulement la partie après « index: »
```

Éditer `.env` (Gestionnaire de fichiers de cPanel ou `nano .env`) :

```
APP_NAME="GED DC-KNOWING"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://DOMAINE
APP_LOCALE=fr
APP_FALLBACK_LOCALE=fr
APP_FAKER_LOCALE=fr_FR
LOG_LEVEL=warning

DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=utilisateur_ged
DB_USERNAME=utilisateur_ged
DB_PASSWORD=...

SESSION_DRIVER=database
SESSION_LIFETIME=60
SESSION_SECURE_COOKIE=true
SANCTUM_STATEFUL_DOMAINS=DOMAINE,www.DOMAINE
FRONTEND_URL=https://DOMAINE
# Seulement si l'interface est servie sur un autre sous-domaine que l'API (CORS) :
# CORS_ALLOWED_ORIGINS=https://INTERFACE.DOMAINE   (jamais « * »)
# SESSION_DOMAIN=.DOMAINE                          (cookie partagé entre les sous-domaines)

CACHE_STORE=file
QUEUE_CONNECTION=database
GED_QUEUE_VIA_SCHEDULER=true

MAIL_MAILER=smtp
MAIL_HOST=mail.DOMAINE
MAIL_PORT=465
MAIL_SCHEME=smtps
MAIL_USERNAME=noreply@DOMAINE
MAIL_PASSWORD=...
MAIL_FROM_ADDRESS=noreply@DOMAINE
MAIL_FROM_NAME="GED DC-KNOWING"
GED_PLATFORM_NAME=GED

GED_DOCUMENT_KEYS=k2026:CLE_MAITRESSE_BASE64
GED_DOCUMENT_ACTIVE_KEY=k2026
GED_DOCUMENT_INDEX_KEY=CLE_EMPREINTE_BASE64
GED_CLAMAV_ENABLED=false
```

**Sauvegarder immédiatement les trois valeurs `GED_DOCUMENT_*` (et `APP_KEY`) dans un coffre de mots de passe, hors du serveur.** Leur perte rend les documents définitivement illisibles. Ne jamais reprendre les clés du poste de développement.

## 4. Base de données et premier compte

```bash
php artisan migrate --force
php artisan db:seed --force                       # rôles, arborescence, référentiel documentaire (aucune donnée de test)
php artisan ged:create-admin adresse@dcknowing.com --name="Nom Prénom"
```

La dernière commande demande le mot de passe du compte (8 caractères au moins, avec une majuscule, une minuscule et un chiffre), puis sa confirmation. Ce compte est le Super Administrateur de la plateforme, désigné compte principal. Le mot de passe est saisi masqué dans le terminal : il n'apparaît ni dans l'historique, ni dans les journaux, ni dans le code.

**Aucune organisation n'est créée par les migrations sur une installation neuve.** Le Super Administrateur crée chaque organisation dans le module Compagnies, en choisissant son type (Cabinet ou Entreprise, définitif), puis son administrateur, qui paramètre services ou départements, comptes et, pour un cabinet, clients. DC-KNOWING se crée comme les autres (type Cabinet).

Si le Super Administrateur existe déjà mais que son mot de passe est inconnu (base reprise d'un autre poste, par exemple) :

```bash
php artisan ged:admin-password adresse@dcknowing.com
```

La commande ne crée aucun compte : elle accepte uniquement un Super Administrateur existant, demande le nouveau mot de passe masqué avec confirmation, réactive le compte, lève un éventuel verrouillage, ferme ses sessions ouvertes et journalise l'opération (jamais le mot de passe).

## 5. Dossier public_html

1. **Interface** : sur le poste de développement, `cd frontend`, `npm ci`, `npm run build`, puis compresser le **contenu** de `frontend/dist` en `dist.zip`. Dans cPanel, envoyer `dist.zip` dans `public_html`, l'extraire, puis supprimer le zip.
2. **Point d'entrée de l'API** : `cp ~/ged-dc-knowing/deploy/cpanel/index.php ~/public_html/index.php`.
3. **Règles** : ouvrir `~/public_html/.htaccess` et **ajouter à la fin** le contenu de `deploy/cpanel/htaccess-ged.txt`, sans supprimer les lignes existantes (version de PHP).

## 6. Mise en cache, cron, droits

```bash
cd ~/ged-dc-knowing
chmod -R ug+rwX storage bootstrap/cache
php artisan optimize
```

Dans cPanel › Cron Jobs, ajouter (chaque minute) :

```
* * * * * cd /home/UTILISATEUR/ged-dc-knowing && /opt/cpanel/ea-php83/root/usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

Le cron lance le traitement des documents (file), l'ouverture des exercices au 1er janvier, la synthèse du lundi et la reprise des traitements.

## 7. Vérifications

0. `php artisan ged:diagnostic` : PHP et extensions, limites d'envoi, clés de chiffrement, droits d'écriture, tables, antivirus. Chaque ligne « ERREUR » indique quoi corriger ; à relancer jusqu'à « Tout est prêt pour le dépôt de documents ».
1. `https://DOMAINE/up` affiche une page « Application up ».
2. `https://DOMAINE` affiche l'écran de connexion ; se connecter avec le compte créé.
3. Créer l'organisation DC-KNOWING (type Cabinet) et son administrateur, puis (avec lui) un département, un client, et déposer un document : la fiche indique « Contenu indexé » (texte, PDF avec texte) dans la minute qui suit.
4. `php artisan ged:documents-verify` : tous les fichiers intacts.
5. Mot de passe oublié : l'e-mail arrive.

## Mises à jour suivantes

Depuis le 03/12/2026, le backend a son propre dépôt (`https://github.com/IT-dcknowing/ged-backend-.git`) et l'interface le sien (`GED-frontend`). Sur le serveur, vérifier que `git remote -v` pointe vers le dépôt backend ; sinon : `git remote set-url origin https://github.com/IT-dcknowing/ged-backend-.git`.

```bash
cd ~/ged-dc-knowing
php artisan down
git pull origin module/gestion-documents
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan optimize
php artisan queue:restart
php artisan ged:diagnostic
php artisan up
```

Puis, si l'interface a changé : nouvelle compilation (`npm run build`) et remplacement du contenu de `public_html` (sauf `index.php`, `.htaccess`, `.user.ini`, `php.ini`, `.well-known`, `cgi-bin`).

## Dépannage : « Le serveur a rencontré une erreur » au dépôt d'un document

1. `php artisan ged:diagnostic` : la plupart des causes y apparaissent (clés `GED_DOCUMENT_*` absentes du `.env`, extension `fileinfo` désactivée, `storage/` non accessible en écriture, tables manquantes).
2. Après toute modification du `.env` : `php artisan config:clear && php artisan optimize`.
3. Depuis le 03/12/2026, une configuration incomplète renvoie une erreur 503 avec sa raison (« le chiffrement des documents n'est pas configuré sur le serveur »…) au lieu d'une erreur 500 muette.
4. Sinon, la cause exacte est dans `storage/logs/laravel.log` (dernière entrée « production.ERROR ») : `tail -n 60 storage/logs/laravel.log`.

## Comptes de recette sur un serveur de test

Uniquement sur un serveur qui sert aux tests, jamais sur une plateforme utilisée par de vrais clients.

```bash
php artisan ged:recette-comptes
```

- Crée (ou remet à zéro) un compte par rôle : 1 Super Administrateur de recette, 7 rôles dans le cabinet DC-KNOWING (code DCK) et 7 rôles dans ENTREPRISE RECETTE, adresses `@recette.dc-knowing.com`.
- Les mots de passe sont **aléatoires**, affichés une seule fois dans le terminal : à noter aussitôt. Les mots de passe connus du poste local (`db:seed --class=RecetteAccountsSeeder`) n'existent jamais en ligne.
- Relancer la commande remet les comptes à zéro avec de nouveaux mots de passe (les anciens cessent de fonctionner). Chaque compte créé ou remis à zéro est inscrit au journal d'audit.
- Confirmation demandée ; `--force` pour s'en passer.
- Refusée quand `APP_ENV=production` (09/12/2026) : sur un serveur qui sert uniquement aux tests, ajouter `GED_RECETTE_ACCOUNTS_ALLOWED=true` au `.env`, puis `php artisan config:clear`.

## Mise à jour du 04/12/2026 (sécurité, Super Administrateur, erreurs)

À faire une fois sur le serveur, après `git pull` :

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan db:seed --class=RolesAndPermissionsSeeder --force   # droits du Super Administrateur limités à la plateforme
php artisan config:clear && php artisan optimize
php artisan ged:diagnostic
```

- **`APP_DEBUG=false` obligatoire.** Avec `true`, une erreur montrait la classe, les chemins du serveur et la trace. L'API ne les renvoie plus jamais en production, mais le mode débogage reste à couper ; `ged:diagnostic` le signale.
- **Dossier de l'application** : toujours **hors** de `public_html` (par exemple `/home/UTILISATEUR/ged-dc-knowing`, voir « Organisation sur le serveur »). Si l'application est dans un sous-dossier de `public_html` (`public_html/api-ged`…), le `.env`, les clés, les journaux et les fichiers stockés peuvent être lus depuis le web par une autre adresse que celle prévue (domaine principal + chemin) : la déplacer hors de `public_html`, et en attendant bloquer tout accès qui ne passe pas par le sous-domaine de l'API (règle `RewriteCond %{HTTP_HOST}` dans le `.htaccess` du sous-dossier).
- **`GED_DOCUMENT_INDEX_KEY`** : la valeur base64 seule (sans `index:`). Les erreurs de copie courantes (préfixe `index:` ou `base64:`, guillemets, espaces) sont désormais tolérées ; `ged:diagnostic` précise ce qui ne va pas (valeur vide, tronquée, mauvaise longueur). **Ne jamais régénérer `GED_DOCUMENT_KEYS`** : les documents déjà déposés deviendraient illisibles. Régénérer la seule clé d'empreinte (`GED_DOCUMENT_INDEX_KEY`) ne fait perdre aucun document, mais casse la détection des doublons et la recherche dans le contenu jusqu'à la réindexation (`php artisan ged:documents-process --all`).
- **Erreur 500 sur `PUT /admin/users/{id}/permissions`** : provoquée par une table des permissions pas à jour ; corrigée (la permission manquante est créée) et signalée par `ged:diagnostic`. Le `db:seed` ci-dessus remet la table à jour.
- **Formats et types de documents** : `migrate --force` ajoute à chaque organisation les types de documents manquants (aucun n'est supprimé). Les formats autorisés se règlent ensuite dans Paramètres › Formats autorisés ; l'extension PHP `zip` (déjà contrôlée par `ged:diagnostic`) sert au contrôle des documents Office.
- **Confidentialité des rubriques (07/12/2026)** : `migrate --force` classe les rubriques internes (Modèles, Documentation, Services et la nouvelle rubrique « Partagés avec tous » ouvertes à tous, les autres restreintes) et ajoute le type « Document partagé avec tous ». Après la mise à jour, un Collaborateur ne voit plus les rubriques sensibles : ouvrez-les au besoin dans Paramètres › Confidentialité des rubriques, ou par un accès nominatif (Utilisateurs › Accès).
- **Circuits de validation (07/12/2026)** : `migrate --force` crée pour chaque organisation le circuit « Validation standard » (une étape : valideurs du périmètre, le fonctionnement d'avant), y rattache les types soumis à validation et les documents en attente ou en vérification. Rien ne change tant qu'aucun autre circuit n'est créé dans Paramètres › Circuits de validation.
- **Partage nominatif et session (08/12/2026)** : `migrate --force` crée la table `document_shares`. La règle d'inactivité suit `SESSION_LIFETIME` (minutes) ; l'en-tête `X-GED-Background` est autorisé en CORS (`config/cors.php`) : vider le cache de configuration (`php artisan config:cache`) après la mise à jour.
- **Moteur de recherche (08/12/2026)** : aucune migration. Une fois après `git pull`, lancer `php artisan ged:search-reindex` : l'index de recherche des documents déjà déposés est reconstruit à partir du texte déjà extrait (débuts de mots : « fact » trouve « facture »), sans relire les fichiers. Les nouveaux dépôts sont indexés automatiquement par la file (`queue:work` ou la tâche planifiée) : sans file active, leur contenu reste « en attente » et n'est trouvable que par le nom, l'emplacement et les métadonnées.
- **Invitations des comptes (08/12/2026)** : une migration (`php artisan migrate --force`, ajout de colonnes seulement). Dans le `.env` du serveur, renseigner la messagerie SMTP de la boîte d'envoi (cPanel LWS, « Comptes de messagerie » > « Connecter les appareils ») : `MAIL_MAILER=smtp`, `MAIL_SCHEME=smtps`, `MAIL_HOST`, `MAIL_PORT=465`, `MAIL_USERNAME` (adresse complète), `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` (la même adresse que `MAIL_USERNAME`), `MAIL_FROM_NAME="GED DC-KNOWING"`, puis `php artisan optimize`. Facultatif : `MAIL_TIMEOUT` (15 s), `GED_TEMP_PASSWORD_TTL_MINUTES` (10 min depuis le 09/12/2026 ; l'ancienne variable `GED_TEMP_PASSWORD_TTL_HOURS` n'est plus lue), `GED_INVITATION_COOLDOWN_SECONDS` (60 s). Avec `MAIL_MAILER=log`, aucune invitation n'est envoyée (état « non envoyée », cause « messagerie non configurée »). Vérifier l'envoi en créant un compte de test sur une vraie adresse, puis en le désactivant.
- **Mon profil, invitations et fluidité (08/12/2026)** : une migration (`php artisan migrate --force`, ajout des colonnes `photo_path`, `phone`, `job_title` aux comptes, sans perte de données), puis `php artisan optimize`. Les photos de profil sont rangées dans `storage/app/private/photos` (inclus dans la sauvegarde de `storage`). L'invitation part juste après la réponse, dans le même processus PHP : aucune file d'attente ni tâche cron supplémentaire. Facultatif : `MAIL_SOURCE_IP` (par défaut `0.0.0.0`, connexion SMTP en IPv4 ; laisser vide pour le choix automatique du système).
- **Logo, session d'une heure et valideurs choisis (09/12/2026)** : une migration (`php artisan migrate --force`, ajout de la colonne `designated_validators` aux documents, sans perte de données). Dans le `.env` du serveur : `SESSION_LIFETIME=60` (déconnexion après une heure d'inactivité), puis `php artisan optimize`. Le logo est livré avec l'interface (`public/brand`) et l'e-mail d'invitation (`resources/brand`) : rien à configurer.
- **Audit de sécurité (09/12/2026)** : `composer install --no-dev --optimize-autoloader` (Laravel 13.46, Symfony à jour), une migration additive (`php artisan migrate --force` : colonne `account_hash` du verrouillage des connexions, aucune donnée supprimée), puis `php artisan optimize` et `php artisan ged:diagnostic`. Dans `public_html/.htaccess`, remplacer le bloc GED par le contenu actuel de `deploy/cpanel/htaccess-ged.txt` (nouveaux en-têtes de sécurité de l'interface). Dans le `.env` : `SESSION_SECURE_COOKIE=true` (cookie de session envoyé en HTTPS seulement) et, si une ancienne ligne `GED_TEMP_PASSWORD_TTL_HOURS` existe, la remplacer par `GED_TEMP_PASSWORD_TTL_MINUTES=10`. Antivirus : sans ClamAV, `ged:diagnostic` affiche désormais un avertissement en production ; une fois ClamAV activé (`GED_CLAMAV_ENABLED=true`), les fichiers « non analysés » sont retenus jusqu'à leur réanalyse (désactivable par `GED_CLAMAV_REQUIRED=false`, déconseillé). Facultatif : `GED_PDF_DECODE_MEMORY_LIMIT`, `GED_OCR_PAGE_PIXELS`, `GED_MAX_IMAGE_SIDE`, `GED_MAX_IMAGE_PIXELS` (garde-fous contre les fichiers piégés, valeurs par défaut adaptées). Après toute modification du `.env`, `php artisan optimize` (la configuration en cache évite aussi des déconnexions aléatoires sous Apache).

## Sauvegardes

- Base : cPanel › Backup, ou `mysqldump` planifié.
- Fichiers : `~/ged-dc-knowing/storage/app/private` (documents chiffrés et logos).
- Clés et `.env` : dans un coffre, à part.
- Tester une restauration avant la mise en service.

## Avant la mise en ligne

- Corriger les 5 alertes de sécurité signalées par `composer audit` (composants Symfony).
- Faire valider les pages légales et les textes du cabinet.
