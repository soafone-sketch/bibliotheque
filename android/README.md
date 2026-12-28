# Application Android

[bibliotheque.apk](bibliotheque.apk) est l'application prête à installer. Elle convient à tous les serveurs : l'adresse se saisit à l'ouverture. Son utilisation est expliquée dans le [mode d'emploi principal](../README.md#avec-lapplication-android).

Ce dossier contient aussi son code. La suite ne sert qu'aux personnes qui veulent la modifier.

## Fabriquer sa propre version

Dans un terminal ouvert à la racine du projet (PowerShell sous Windows) :

```
docker build -t bibliotheque-android android
docker run --rm -v "${PWD}/android/cle:/cle" -v "${PWD}/android:/sortie" bibliotheque-android
docker compose up -d --build
```

La nouvelle application remplace `android/bibliotheque.apk`, et le site la propose dans **Mon compte**.

Au premier lancement, une clé de signature est créée dans `android/cle`. **Sauvegardez ce dossier et ne le publiez jamais.** Android refuse d'installer une version signée avec une autre clé par-dessus une version existante : il faut alors désinstaller l'ancienne d'abord.

Pour publier une nouvelle version, augmentez son numéro aux trois endroits suivants :

- `versionCode` et `versionName` dans `AndroidManifest.xml` ;
- `VERSION` dans `src/org/bibliotheque/reader/MainActivity.java` ;
- `APK_VERSION` et `APK_NAME` dans `../src/bootstrap.php`.
