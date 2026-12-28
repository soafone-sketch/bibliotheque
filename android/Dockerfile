# Outil de fabrication de l'application Android. Voir android/README.md.
FROM ubuntu:24.04
RUN apt-get update \
 && apt-get install -y --no-install-recommends aapt apksigner zipalign dalvik-exchange libandroid-23-java default-jdk-headless \
 && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY . .
ENTRYPOINT ["sh", "/app/build.sh"]
