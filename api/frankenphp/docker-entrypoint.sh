#!/bin/sh
set -e

# Setup only for the web server or console commands, not for arbitrary commands
if [ "$1" = 'frankenphp' ] || [ "$1" = 'php' ] || [ "$1" = 'bin/console' ]; then
	if [ -z "$(ls -A 'vendor/' 2>/dev/null)" ]; then
		composer install --prefer-dist --no-progress --no-interaction
	fi

	# JWT key pair: generated once, kept in config/jwt/, never committed
	if [ ! -f config/jwt/private.pem ]; then
		php bin/console lexik:jwt:generate-keypair --skip-if-exists
	fi

	if [ -n "$DATABASE_URL" ] || grep -q ^DATABASE_URL= .env; then
		echo 'Waiting for database to be ready...'
		ATTEMPTS_LEFT=60
		until [ $ATTEMPTS_LEFT -eq 0 ] || DATABASE_ERROR=$(php bin/console dbal:run-sql -q "SELECT 1" 2>&1); do
			if [ $? -eq 255 ]; then
				ATTEMPTS_LEFT=0
				break
			fi
			sleep 1
			ATTEMPTS_LEFT=$((ATTEMPTS_LEFT - 1))
			echo "Still waiting for database... $ATTEMPTS_LEFT attempts left."
		done

		if [ $ATTEMPTS_LEFT -eq 0 ]; then
			echo 'The database is not up or not reachable:'
			echo "$DATABASE_ERROR"
			exit 1
		fi

		if [ "${RUN_MIGRATIONS:-1}" = '1' ] && [ -n "$(find ./migrations -iname '*.php' -print -quit)" ]; then
			php bin/console doctrine:migrations:migrate --no-interaction --all-or-nothing
		fi
	fi

	# Single-container hosting (Render free plan: no separate worker service):
	# the Messenger consumer runs next to the web server and is restarted when
	# it stops (time limit, memory limit, crash).
	if [ "${RUN_WORKER:-0}" = '1' ] && [ "$1" = 'frankenphp' ]; then
		(
			while true; do
				php bin/console messenger:consume async scheduler_default --time-limit=3600 --memory-limit=128M --no-interaction || true
				sleep 2
			done
		) &
		echo 'Messenger worker started in background.'
	fi

	setfacl -R -m u:www-data:rwX -m u:"$(whoami)":rwX var 2>/dev/null || true
	setfacl -dR -m u:www-data:rwX -m u:"$(whoami)":rwX var 2>/dev/null || true
fi

exec docker-php-entrypoint "$@"
