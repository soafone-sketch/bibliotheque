# Bibliothèque

Une bibliothèque de livres numériques à installer chez soi : on y dépose des PDF, des EPUB, des bandes dessinées (CBZ, CBR) et des fichiers Markdown, et on les lit dans le navigateur, sur ordinateur, tablette ou téléphone.

- **Lecture** : reprise à la bonne page sur tous vos appareils, police, taille et thème réglables. Le texte des PDF peut être remis en forme comme un vrai ebook.
- **Bandes dessinées** : une page par écran ou en pleine largeur, chargées au fur et à mesure pour s'ouvrir vite même quand le fichier est gros.
- **Fiches** : résumé, auteur, date, ISBN, genre et couverture, cherchés automatiquement sur Wikipédia, Wikidata, Open Library et la BnF.
- **Recherche** par titre et auteur, filtres par genre, année et auteur.
- **Comptes** : l'administrateur invite les lecteurs. Il n'y a pas d'inscription libre.
- **Application Android** : la même pour tout le monde, chacun y entre l'adresse de son serveur.

L'interface est en français.

![Page d'accueil de la bibliothèque : les lectures en cours, puis tous les livres avec leur couverture](docs/bibliotheque.webp)

## Sommaire

1. [Ce qu'il faut avoir](#1-ce-quil-faut-avoir)
2. [Installer](#2-installer)
3. [Créer le compte administrateur](#3-créer-le-compte-administrateur)
4. [Ajouter des livres et des lecteurs](#4-ajouter-des-livres-et-des-lecteurs)
5. [Y accéder depuis les autres appareils](#5-y-accéder-depuis-les-autres-appareils)
6. [Envoyer des e-mails](#6-envoyer-des-e-mails)
7. [Ouvrir l'accès depuis internet](#7-ouvrir-laccès-depuis-internet)
8. [Sauvegarder et restaurer](#8-sauvegarder-et-restaurer)
9. [Mettre à jour, arrêter, désinstaller](#9-mettre-à-jour-arrêter-désinstaller)
10. [Tous les réglages](#10-tous-les-réglages)
11. [Dépannage](#11-dépannage)

## 1. Ce qu'il faut avoir

- **Docker**, avec Docker Compose :
  - Windows ou Mac : installez [Docker Desktop](https://docs.docker.com/get-started/get-docker/) et lancez-le.
  - Linux ou NAS : installez [Docker Engine](https://docs.docker.com/engine/install/) avec le module Compose.
- Environ 1,5 Go d'espace libre, plus la place de vos livres.
- Une connexion internet pour l'installation et pour la recherche des fiches.

Pour vérifier que Docker est prêt, ouvrez un terminal (PowerShell sous Windows) et tapez :

```
docker compose version
```

Un numéro de version doit s'afficher. Sous Linux, si Docker répond « permission denied », ajoutez `sudo` devant les commandes `docker`.

## 2. Installer

**Étape 1. Récupérer les fichiers.** Sur la page GitHub du projet, cliquez sur **Code**, puis **Download ZIP**, et décompressez l'archive. Si vous utilisez git, vous pouvez cloner le dépôt à la place.

**Étape 2. Ouvrir un terminal dans le dossier**, celui qui contient `compose.yaml`. Sous Windows, ouvrez le dossier dans l'Explorateur, tapez `powershell` dans la barre d'adresse et validez.

**Étape 3. Créer le fichier de réglages.**

Windows (PowerShell) :

```powershell
Copy-Item .env.example .env
notepad .env
```

Mac ou Linux :

```sh
cp .env.example .env
nano .env
```

**Étape 4. Remplir deux lignes** dans ce fichier `.env`, puis enregistrer :

```
DB_PASSWORD=UnLongMotDePasseInvente2468
APP_URL=http://localhost:8088
```

- `DB_PASSWORD` : inventez votre propre mot de passe, avec des lettres et des chiffres seulement. Il protège la base de données et vous n'aurez pas à le saisir ailleurs. **Ne le changez plus après le premier démarrage.**
- `APP_URL` : laissez `http://localhost:8088` pour un essai sur votre ordinateur. Sur un NAS ou un serveur, mettez son adresse, par exemple `http://192.168.1.20:8088`.

**Étape 5. Démarrer.**

```
docker compose up -d
```

La première fois, comptez quelques minutes : Docker télécharge et prépare tout. La bibliothèque redémarrera ensuite toute seule avec Docker.

**Étape 6. Vérifier.**

```
docker compose ps
```

Les deux lignes, `web` et `db`, doivent indiquer `Up`, puis `healthy` au bout d'une minute.

## 3. Créer le compte administrateur

Ouvrez `http://localhost:8088` (ou l'adresse mise dans `APP_URL`). La page « Bienvenue » demande votre nom, votre e-mail et un mot de passe d'au moins 10 caractères.

<img src="docs/installation.webp" width="420" alt="Page « Bienvenue » : nom, e-mail, mot de passe et bouton Créer le compte">

> **Faites-le tout de suite après l'installation**, et avant d'ouvrir l'accès depuis internet : tant que ce compte n'existe pas, la première personne qui ouvre la page peut le créer à votre place.

## 4. Ajouter des livres et des lecteurs

**Des livres** : sur la page d'accueil, cliquez sur **Ajouter des livres** ou glissez-y vos fichiers PDF, EPUB, CBZ, CBR ou `.md`. Gardez la page ouverte jusqu'à la fin : la fiche de chaque livre est cherchée juste après l'envoi. Si elle est fausse ou incomplète, ouvrez le livre, puis **Modifier la fiche**. Les champs corrigés à la main ne sont plus remplacés automatiquement.

![Fiche d'un livre : couverture, auteur, genre, date, résumé et bouton Reprendre la lecture](docs/fiche.webp)

Pendant la lecture, le bouton **Aa** en haut à droite règle le thème, la police, la taille et la largeur du texte.

![Page de lecture en thème sépia, avec le panneau de réglages ouvert](docs/lecture.webp)

**Des bandes dessinées** : ajoutez vos CBZ et CBR comme les autres livres. Un CBR est converti en CBZ dans votre navigateur au moment de l'ajout, sans recompresser les images. C'est donc un CBZ que propose ensuite le bouton **Télécharger**. Si le fichier contient un `ComicInfo.xml`, le titre, l'auteur et le résumé en sont tirés.

Dans la liseuse, tournez les pages avec les flèches du clavier, la molette ou en touchant les bords de l'écran. Le bouton **Aa** permet de choisir entre **Page entière** et **Pleine largeur**, avec un zoom.

![Lecture d'une bande dessinée en page entière, avec le choix de la taille des pages](docs/bd.webp)

**Des lecteurs** : dans **Administration**, créez un compte avec l'e-mail de la personne. Sans envoi d'e-mails configuré, un lien s'affiche en haut de la page : transmettez-le vous-même. Il est valable 7 jours et permet de choisir son mot de passe.

![Administration : le lien d'invitation en haut, la création de compte à gauche, la liste des comptes à droite](docs/administration.webp)

Tous les lecteurs voient tous les livres et peuvent en ajouter. Chacun a sa propre progression. Seuls l'administrateur et la personne qui a ajouté un livre peuvent en modifier la fiche.

Les EPUB protégés par DRM ne peuvent pas être lus. Un PDF scanné, sans texte, se lit en mode page seulement. Les CBR protégés par un mot de passe ou découpés en plusieurs parties sont refusés, avec un message qui le dit.

## 5. Y accéder depuis les autres appareils

Depuis un téléphone ou un autre ordinateur du même réseau, `localhost` ne marche pas : il faut l'adresse de la machine où tourne Docker.

1. Trouvez cette adresse : `ipconfig` sous Windows (ligne « Adresse IPv4 »), `hostname -I` sous Linux, ou Réglages Système > Réseau sur Mac. Elle ressemble à `192.168.1.20`.
2. Dans `.env`, mettez `APP_URL=http://192.168.1.20:8088` avec votre adresse.
3. Appliquez : `docker compose up -d`.
4. Ouvrez cette adresse sur l'autre appareil. Si rien ne s'affiche, autorisez le port 8088 dans le pare-feu de la machine.

Demandez à votre box de toujours donner la même adresse à cette machine (« bail statique »), sinon l'adresse peut changer.

### Avec l'application Android

L'application affiche la bibliothèque en plein écran, garde l'écran allumé pendant la lecture et ajoute un livre avec le bouton « Partager » du téléphone. Elle demande Android 7 ou plus récent et une connexion au serveur : les livres ne se lisent pas hors ligne.

![L'application sur téléphone : écran de connexion, bibliothèque et lecture](docs/application.webp)

1. Sur le téléphone, ouvrez le site, puis **Mon compte** et **Installer l'application**. Le même fichier est dans ce dépôt : [android/bibliotheque.apk](android/bibliotheque.apk).
2. Ouvrez le fichier téléchargé. Android demande d'autoriser l'installation et signale que l'application ne vient pas du Play Store : c'est normal.
3. Ouvrez **Bibliothèque** et remplissez les trois champs :
   - **Adresse du serveur** : celle que vous ouvrez dans le navigateur, par exemple `livres.exemple.fr` ou `192.168.1.20:8088` ;
   - **E-mail** et **mot de passe** : ceux de votre compte sur le site.

L'application retient l'adresse et l'e-mail, jamais le mot de passe. Vous restez connecté jusqu'à 30 jours. Pour changer de serveur ou de compte, touchez **Déconnexion** : l'écran de connexion revient.

Une adresse sans `https` n'est acceptée que sur le réseau de la maison, car le mot de passe y circule sans chiffrement.

## 6. Envoyer des e-mails

C'est facultatif. Une fois configuré, les invitations et les liens « Mot de passe oublié » partent tout seuls. Exemple avec Gmail :

1. Activez la validation en deux étapes de votre compte Google.
2. Créez un mot de passe d'application sur <https://myaccount.google.com/apppasswords>. N'utilisez pas votre mot de passe habituel.
3. Dans `.env` :

   ```
   SMTP_HOST=smtp.gmail.com
   SMTP_PORT=587
   SMTP_SECURE=tls
   SMTP_USER=vous@gmail.com
   SMTP_PASS=les16lettresdonneesparGoogle
   MAIL_FROM=vous@gmail.com
   ```

4. Appliquez : `docker compose up -d`.
5. Dans **Administration**, cliquez sur **Envoyer un e-mail de test**. En cas d'échec, la raison s'affiche.

Pour un autre fournisseur, reprenez les réglages « SMTP » de son aide. Le port 465 va avec `SMTP_SECURE=ssl`.

## 7. Ouvrir l'accès depuis internet

N'exposez pas directement le port 8088 : les mots de passe circuleraient sans chiffrement. Passez par une adresse en `https`, puis mettez-la dans `APP_URL` et relancez `docker compose up -d`.

- **Tunnel Cloudflare** : faites pointer le tunnel vers `http://ADRESSE-DE-LA-MACHINE:8088`. Le site le reconnaît tout seul. Laissez `TRUST_PROXY=0`. Cloudflare limite les envois : la taille maximale d'un livre est alors ramenée à 99 Mo. Pour un fichier plus gros, passez par l'adresse locale.
- **Nginx, Caddy, Traefik ou autre proxy** : mettez `TRUST_PROXY=1` et vérifiez que le proxy transmet `X-Forwarded-For` et `X-Forwarded-Proto`. Avec Nginx, augmentez aussi `client_max_body_size`. Ne mettez pas `TRUST_PROXY=1` si le site est aussi joignable sans passer par le proxy.

Choisissez un mot de passe long et unique pour le compte administrateur. Ne mettez à disposition que des livres que vous avez le droit de partager.

## 8. Sauvegarder et restaurer

Il y a trois choses à garder : la base de données, le dossier `data` (vos livres) et le fichier `.env`.

**Sauvegarder :**

```
docker compose exec db sh -c 'mariadb-dump -ubooks -p"$MARIADB_PASSWORD" --single-transaction books > /tmp/sauvegarde.sql'
docker compose cp db:/tmp/sauvegarde.sql ./sauvegarde.sql
```

Copiez ensuite `sauvegarde.sql`, `data` et `.env` sur un autre disque. Ils contiennent des données privées.

**Restaurer** sur une nouvelle installation : remettez `data` et `.env` dans le dossier du projet, démarrez avec `docker compose up -d`, puis, sans créer de compte :

```
docker compose cp ./sauvegarde.sql db:/tmp/sauvegarde.sql
docker compose exec db sh -c 'mariadb -ubooks -p"$MARIADB_PASSWORD" books < /tmp/sauvegarde.sql'
docker compose restart web
```

Cette opération remplace le contenu actuel de la base.

## 9. Mettre à jour, arrêter, désinstaller

**Mettre à jour** : faites une sauvegarde, remplacez les fichiers du projet par la nouvelle version (ou `git pull`) en gardant `.env` et `data`, puis :

```
docker compose up -d --build
```

**Arrêter** sans rien perdre : `docker compose down`. **Redémarrer** : `docker compose up -d`.

**Désinstaller** : `docker compose down -v`. **Attention**, le `-v` efface définitivement la base de données (comptes, fiches et progression). Vos livres restent dans `data`.

## 10. Tous les réglages

Ils sont dans `.env`. Après chaque changement : `docker compose up -d`.

| Réglage | Par défaut | Rôle |
|---|---|---|
| `DB_PASSWORD` | aucun, obligatoire | Mot de passe de la base de données |
| `APP_URL` | `http://localhost:8088` | Adresse du site, utilisée dans les liens envoyés |
| `PORT` | `8088` | Port sur votre machine |
| `APP_NAME` | `Bibliothèque` | Nom affiché |
| `TZ` | `Europe/Paris` | Fuseau horaire |
| `BOOKS_PATH` | `./data` | Dossier des livres et des couvertures |
| `MAX_UPLOAD_MB` | `300` | Taille maximale d'un livre, en Mo |
| `TRUST_PROXY` | `0` | `1` derrière un proxy inverse (voir partie 7) |
| `SMTP_HOST`, `SMTP_PORT`, `SMTP_SECURE`, `SMTP_USER`, `SMTP_PASS`, `MAIL_FROM` | vides, `587`, `tls` | Envoi d'e-mails (voir partie 6) |
| `CONTACT_EMAIL` | vide | Contact transmis aux sites interrogés pour les fiches |
| `GOOGLE_BOOKS_KEY` | vide | Clé Google Livres, pour une source de plus |

Pour les fiches, votre serveur envoie le titre et l'auteur de chaque livre aux sites cités plus haut. Vos fichiers ne sont jamais envoyés.

## 11. Dépannage

Pour voir les messages d'erreur : `docker compose logs web` ou `docker compose logs db`.

| Problème | Solution |
|---|---|
| « Copiez .env.example en .env puis choisissez DB_PASSWORD » | Le fichier `.env` manque ou `DB_PASSWORD` est vide (partie 2, étapes 3 et 4). Sous Windows, vérifiez qu'il ne s'appelle pas `.env.txt`. |
| « port is already allocated » | Le port 8088 est pris. Mettez par exemple `PORT=8090` et changez aussi `APP_URL`. |
| « Cannot connect to the Docker daemon » | Docker n'est pas lancé. Ouvrez Docker Desktop et attendez qu'il soit prêt. |
| « Base de données indisponible » | Attendez une minute au premier démarrage. Si cela dure, `DB_PASSWORD` a sans doute été changé après coup : remettez l'ancien. |
| « le dossier des livres n'est pas accessible en écriture » | Le conteneur écrit avec l'utilisateur 33. Sous Linux : `sudo chown -R 33:33 data`. Sur un partage réseau, donnez les droits d'écriture ou choisissez un dossier local avec `BOOKS_PATH`. |
| Le lien d'invitation ne s'ouvre pas | `APP_URL` n'est pas la bonne adresse pour cette personne. Corrigez-la, puis renvoyez un lien depuis Administration. |
| L'application dit que l'adresse n'est pas celle d'une Bibliothèque | Ouvrez la même adresse dans le navigateur du téléphone : la page de connexion du site doit s'afficher, sans autre page de contrôle avant (Cloudflare Access, par exemple). |
| Un gros livre est refusé | Augmentez `MAX_UPLOAD_MB`. Derrière un proxy, vérifiez aussi sa propre limite. |
| Les fiches restent vides | Le serveur doit pouvoir joindre internet. Corrigez le titre et l'auteur, puis **Actualiser les infos**. |

## Composants utilisés

PHP 8.4 avec Apache, et MariaDB 11.4. Les bibliothèques et polices suivantes sont incluses, chacune sous sa propre licence :

- [PDF.js](https://github.com/mozilla/pdf.js) (Apache 2.0), [JSZip](https://github.com/Stuk/jszip) (MIT ou GPLv3), [marked](https://github.com/markedjs/marked) (MIT), [DOMPurify](https://github.com/cure53/DOMPurify) (Apache 2.0 ou MPL 2.0), [node-unrar-js](https://github.com/YuJianrong/node-unrar.js) (MIT), qui contient UnRAR d'Alexander Roshal ([licence UnRAR](public/assets/vendor/unrar-licence.txt), qui interdit de s'en servir pour créer un compresseur RAR) ;
- polices Literata, Source Serif 4, EB Garamond, Atkinson Hyperlegible, Lexend et Inter (SIL Open Font License).
