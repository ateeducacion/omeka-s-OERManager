#!/usr/bin/env bash
# A disposable Omeka S with this module, to verify it against the real core.
# The repository is mounted READ ONLY and the data live in an anonymous volume
# that `down` deletes. It never touches the containers of `make up`.
#
# Usage: disposable-omeka.sh up                      start, wait and seed
#        disposable-omeka.sh check <name> [args...]  run test/container/<name>.php
#        disposable-omeka.sh probe                   role x action matrix over HTTP
#        disposable-omeka.sh logs                    container log
#        disposable-omeka.sh down                    remove the container and its data
#
# VERIFY_PORT (default 8099) is the port on 127.0.0.1. VERIFY_DB=sqlite uses the
# database of docker-compose.yml instead of MariaDB, the family of production.
set -euo pipefail

root=$(git rev-parse --show-toplevel)
name=oermanager-verify
port=${VERIFY_PORT:-8099}
module=/var/www/html/volume/modules/OERManager
database=$name-db
scripts=$module/.agents/skills/verify/scripts

require_ours() {
    [ "$(docker inspect -f '{{index .Config.Labels "oermanager.verify"}}' "$name" 2> /dev/null)" = disposable ] || {
        echo "No disposable container «$name»: run «$0 up» first" >&2
        exit 2
    }
}

case ${1:-} in
    up)
        [ -f "$root/vendor/autoload.php" ] || { echo "Run composer install first" >&2; exit 2; }
        # The image the project develops on: one place to change it.
        image=$(sed -n 's/^[[:space:]]*image:[[:space:]]*\(.*alpine-omeka-s.*\)$/\1/p' "$root/docker-compose.yml" | head -1)
        ! docker inspect "$name" > /dev/null 2>&1 || { echo "«$name» already exists: run «$0 down» first" >&2; exit 2; }
        docker network create --label oermanager.verify=disposable "$name" > /dev/null
        if [ "${VERIFY_DB:-mariadb}" = sqlite ]; then
            db=(-e DB_DRIVER=pdo_sqlite)
        else
            password=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')
            docker run -d --name "$database" --label oermanager.verify=disposable --network "$name" \
                -e MARIADB_DATABASE=omeka -e MARIADB_USER=omeka -e MARIADB_PASSWORD="$password" \
                -e MARIADB_RANDOM_ROOT_PASSWORD=1 mariadb:11.4 > /dev/null
            for _ in $(seq 60); do
                if docker exec "$database" healthcheck.sh --connect --innodb_initialized > /dev/null 2>&1; then break; fi
                sleep 1
            done
            db=(-e DB_HOST="$database" -e DB_NAME=omeka -e DB_USER=omeka -e DB_PASSWORD="$password")
        fi
        docker run -d --name "$name" --network "$name" --label oermanager.verify=disposable \
            -p "127.0.0.1:$port:8080" \
            -e OER_VERIFY_DISPOSABLE=1 \
            "${db[@]}" \
            -e APPLICATION_ENV=development \
            -e OMEKA_BLUEPRINT="$module/blueprint.json" \
            -e OMEKA_BLUEPRINT_ON_ERROR=warn \
            -v /var/www/html/volume \
            -v "$root:$module:ro" \
            "$image" > /dev/null
        for _ in $(seq 60); do
            if docker logs "$name" 2>&1 | grep -q 'ready to handle connections'; then break; fi
            sleep 2
        done
        docker logs "$name" 2>&1 | grep -E 'Omeka S v|OERManager|WARNING' || true
        # The core's own copy of jQuery instead of a CDN, so a page needs no network.
        docker exec "$name" sh -c 'printf "%s\n" "<?php return [\"assets\" => [\"use_externals\" => false]];" \
            > /var/www/html/config/local.config.php'
        docker exec "$name" php "$scripts/seed-disposable.php"
        echo "Ready: http://127.0.0.1:$port/admin (admin@example.com / password, from blueprint.json)"
        ;;
    check)
        require_ours
        check=${2:?name of a file of test/container, without .php}
        shift 2
        docker exec "$name" php "$module/test/container/$check.php" "$@"
        ;;
    probe)
        require_ours
        docker exec "$name" php "$scripts/probe-access.php"
        ;;
    logs)
        require_ours
        docker logs "$name" 2>&1
        ;;
    down)
        # Only what `up` created, found by its label; also after a failed `up`.
        ids=$(docker ps -aq --filter label=oermanager.verify=disposable)
        [ -z "$ids" ] || docker rm -f -v $ids > /dev/null
        docker network prune -f --filter label=oermanager.verify=disposable > /dev/null
        echo "Removed $name and its data"
        ;;
    *)
        sed -n '2,14s/^# \{0,1\}//p' "$0" >&2
        exit 2
        ;;
esac
