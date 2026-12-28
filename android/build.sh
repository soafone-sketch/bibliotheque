#!/bin/sh
# Fabrique l'APK. Se lance dans le conteneur décrit par android/Dockerfile.
#   /cle : clé de signature (créée au premier lancement)   /sortie : APK
set -e
cd "$(dirname "$0")"
J=/usr/lib/android-sdk/platforms/android-23/android.jar

if [ ! -f /cle/bibliotheque.keystore ]; then
  (umask 077; od -An -N24 -tx1 /dev/urandom | tr -d ' \n' > /cle/mot-de-passe.txt)
  keytool -genkeypair -keystore /cle/bibliotheque.keystore -storetype PKCS12 -alias books -keyalg RSA -keysize 3072 \
    -validity 10950 -dname "CN=Bibliotheque" -storepass:file /cle/mot-de-passe.txt
fi

mkdir -p out/gen out/stubs out/cls
aapt package -f -m -J out/gen -M AndroidManifest.xml -S res -I $J
javac -nowarn -source 8 -target 8 -encoding UTF-8 -bootclasspath $J -d out/stubs $(find stubs -name '*.java')
javac -nowarn -source 8 -target 8 -encoding UTF-8 -bootclasspath $J -cp out/stubs -d out/cls $(find src out/gen -name '*.java')
dalvik-exchange --dex --min-sdk-version=24 --output=out/classes.dex out/cls
aapt package -f -0 arsc -M AndroidManifest.xml -S res -I $J -F out/a.apk
(cd out && aapt add a.apk classes.dex >/dev/null)
zipalign -f 4 out/a.apk out/b.apk
apksigner sign --ks /cle/bibliotheque.keystore --ks-key-alias books --ks-pass file:/cle/mot-de-passe.txt \
  --v4-signing-enabled false --min-sdk-version 24 --out /sortie/bibliotheque.apk out/b.apk
echo "Application fabriquée : bibliotheque.apk"
