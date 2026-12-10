FROM mariadb:11@sha256:f9c8e1499321d4fef75cd16828bfa6e64a108710ab50c27a27e27812f22afc24

# Copia gli script di inizializzazione nella directory usata dall'image ufficiale
COPY initdb/ /docker-entrypoint-initdb.d/

USER mysql
