# Fety API — developer shortcuts (run `make` to list them)
DC      = docker compose
PHP     = $(DC) exec php
CONSOLE = $(PHP) php bin/console

.DEFAULT_GOAL := help
.PHONY: help up down build sh logs composer console db-reset migration migrate fixtures test cs cs-fix stan qa

help: ## List available commands
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[36m%-14s\033[0m %s\n", $$1, $$2}'

## —— Docker ————————————————————————————————————————————
up: ## Start the stack (API + Postgres + Mailpit + worker)
	$(DC) --profile worker up -d --wait

down: ## Stop the stack
	$(DC) --profile worker down --remove-orphans

build: ## Rebuild images
	$(DC) build --pull

sh: ## Shell inside the PHP container
	$(PHP) bash

logs: ## Follow logs
	$(DC) logs -f --tail=50

## —— Symfony ———————————————————————————————————————————
composer: ## Run composer, e.g. make composer c="require foo/bar"
	$(PHP) composer $(c)

console: ## Run bin/console, e.g. make console c="debug:router"
	$(CONSOLE) $(c)

migration: ## Generate a migration from entity changes
	$(CONSOLE) make:migration --no-interaction

migrate: ## Apply migrations
	$(CONSOLE) doctrine:migrations:migrate --no-interaction

fixtures: ## Load demo data (purges the database!)
	$(CONSOLE) doctrine:fixtures:load --no-interaction

db-reset: ## Drop, recreate, migrate and load fixtures
	$(CONSOLE) doctrine:database:drop --force --if-exists
	$(CONSOLE) doctrine:database:create
	$(CONSOLE) doctrine:migrations:migrate --no-interaction
	$(CONSOLE) doctrine:fixtures:load --no-interaction

## —— Quality ———————————————————————————————————————————
test: ## Run PHPUnit (creates the test database if needed)
	$(PHP) sh -c 'APP_ENV=test php bin/console doctrine:database:create --if-not-exists -q && APP_ENV=test php bin/console doctrine:migrations:migrate -n -q && php bin/phpunit $(c)'

cs: ## Check code style
	$(PHP) vendor/bin/php-cs-fixer fix --dry-run --diff

cs-fix: ## Fix code style
	$(PHP) vendor/bin/php-cs-fixer fix

stan: ## Static analysis (PHPStan level 8)
	$(PHP) vendor/bin/phpstan analyse --memory-limit=1G

qa: cs stan test ## Everything CI runs
