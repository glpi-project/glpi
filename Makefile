SHELL=bash

COMPOSE = docker compose

PHP = $(COMPOSE) exec app
PHP_ROOT = $(COMPOSE) exec --user=root app
DB = $(COMPOSE) exec db
CONSOLE = $(PHP) bin/console
INI_DIR = /usr/local/etc/php/custom_conf.d

# Get playwright's version so that the correct docker image is used.
PLAYWRIGHT_VERSION = $(shell $(PHP) jq -r '.packages["node_modules/@playwright/test"].version' package-lock.json)

# Load E2E env files
include tests/e2e/.env
-include tests/e2e/.env.local

# See: https://playwright.dev/docs/docker
DOCKER_TTY_FLAGS = $(shell [ -t 0 ] && echo "-it")
PLAYWRIGHT = docker run \
	$(DOCKER_TTY_FLAGS) \
	--rm \
	--ipc=host \
	--user=$(shell id -u):$(shell id -g) \
	-v .:/app \
	-w /app \
	-e E2E_BASE_URL=$(E2E_BASE_URL) \
	--network host \
	mcr.microsoft.com/playwright:v$(PLAYWRIGHT_VERSION)-noble \
	npx playwright

# Helper variables
_TITLE := "\033[32m[%s]\033[0m %s\n" # Green text
_ERROR := "\033[31m[%s]\033[0m %s\n" # Red text

##
## This Makefile is used for *local development* only.
## Production or deployment should be handled following GLPI's documentation.
##

## —— General ——————————————————————————————————————————————————————————————————
.DEFAULT_GOAL := help
help: ## Show this help message
	@grep -hE '(^[0-9a-zA-Z_-]+:.*?##.*$$)|(^##)' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[32m%-25s\033[0m %s\n", $$1, $$2}' | sed -e 's/\[32m##/[33m/'
.PHONY: help

install: init-override build up vendor db-install test-db-install ## Install the project
.PHONY: install

## —— Docker ———————————————————————————————————————————————————————————————————
init-override:
	@\
	if [ ! -f "./docker-compose.override.yaml" ]; then \
		printf $(_TITLE) "Project" "Creating \"./docker-compose.override.yaml\" file for Docker Compose" ; \
		touch ./docker-compose.override.yaml ; \
	fi ;
.PHONY: init-override

build: ## Build the Docker images
	@printf $(_TITLE) "Project" "Pulling Docker images" \
	$(COMPOSE) pull
	$(COMPOSE) build --no-cache
.PHONY: build

up: ## Start all containers
	$(COMPOSE) up -d
.PHONY: start

down: ## Stop the containers
	$(COMPOSE) down --remove-orphans
.PHONY: stop

kill: ## Stop the containers and remove the volumes (use with caution)
	@$(COMPOSE) kill
	$(COMPOSE) down --volumes --remove-orphans
.PHONY: kill

bash: ## Start a shell inside the php container
	$(PHP) bash
.PHONY: bash

sql: ## Enter the database cli
	$(DB) sh -c 'mariadb --user=$$MARIADB_USER --password=$$MARIADB_PASSWORD $$MARIADB_DATABASE'
.PHONY: sql

## —— GLPI commands ————————————————————————————————————————————————————————————
console: ## Run a console command, example: make console c='glpi:mycommand'
	@$(eval c ?=)
	$(CONSOLE) $(c)
.PHONY: console

vendor: c=dependencies install ## Install dependencies
vendor: console
.PHONY: vendor

locales-extract: ## Extract locales
	$(CONSOLE) tools:locales:extract
.PHONY: locales-extract

locales-compile:
	$(CONSOLE) tools:locales:compile
.PHONY: locales-compile

cc: c=cache:clear ## Clear the cache
cc: console
.PHONY: cc

license-headers-check: ## Verify that the license headers is present all files
	$(CONSOLE) tools:licence_headers_check
.PHONY: license-headers-check

license-headers: ## Add the missing license headers in all files
	$(CONSOLE) tools:licence_headers_check --fix
.PHONY: license-headers

decorative-icons-check: ## Verify that decorative icons are hidden from assistive technologies
	$(CONSOLE) tools:check_decorative_icons
.PHONY: decorative-icons-check

decorative-icons: ## Hide the decorative icons that are still exposed to assistive technologies
	$(CONSOLE) tools:check_decorative_icons --fix
.PHONY: decorative-icons

## —— Database —————————————————————————————————————————————————————————————————
db-install: ## Install local development's database
	$(CONSOLE) database:install \
		-r -f \
		--db-host=db \
		--db-port=3306 \
		--db-name=glpi \
		--db-user=root \
		--db-password=glpi \
		--no-interaction \
		--no-telemetry
.PHONY: db-install

db-update: ## Update local development's database
	$(CONSOLE) database:update \
		-n \
		--allow-unstable \
		--force \
		--skip-db-checks
.PHONY: db-update

db-dump: ## Dump the database
	mkdir -p ./.dump; \
	DUMP_FILE="./.dump/dump_`date +%Y-%m-%d"_"%H_%M_%S`.sql.gz"; \
	printf $(_TITLE) "db-dump" "Dumping database to $$DUMP_FILE"; \
	$(DB) sh -c 'mariadb-dump --user $$MARIADB_USER --password=$$MARIADB_PASSWORD $$MARIADB_DATABASE | gzip' > $$DUMP_FILE; \
	printf $(_TITLE) "db-dump" "Database successfully dumped to $$DUMP_FILE"
.PHONY: db-dump

db-restore: ## Drop the database and restores it from a dump file, i.e: make db-restore f=./.dump/dump.sql.gz
	@$(eval f ?=)
	@if [ -z "$(f)" ]; then \
		printf $(_ERROR) "db-restore" "Please provide a file path, i.e: make db-restore f=./.dump/dump.sql.gz"; \
		exit 1; \
	fi
	@printf $(_TITLE) "db-restore" "Dropping and recreating database..."
	$(DB) sh -c 'mariadb --user=$$MARIADB_USER --password=$$MARIADB_PASSWORD -e "DROP DATABASE IF EXISTS \`$$MARIADB_DATABASE\`; CREATE DATABASE \`$$MARIADB_DATABASE\`;"'
	@printf $(_TITLE) "db-restore" "Restoring from $(f)"
	gunzip -c $(f) | $(COMPOSE) exec -T db sh -c 'mariadb --user=$$MARIADB_USER --password=$$MARIADB_PASSWORD $$MARIADB_DATABASE'
.PHONY: db-restore


test-db-install: ## Install testing's database
	$(CONSOLE) database:install \
		-r -f \
		--db-host=db \
		--db-port=3306 \
		--db-name=glpi_test \
		--db-user=root \
		--db-password=glpi \
		--no-interaction \
		--no-telemetry \
		--env=testing
.PHONY: test-db-install

test-db-update: ## Update testing's database
	$(CONSOLE) database:update \
		-n \
		--allow-unstable \
		--force \
		--skip-db-checks \
		--env=testing
.PHONY: test-db-update

test-db-clone: ## Set up DBs for parallel test execution, example: make test-db-clone p=8
	@$(eval p ?= 4)
	$(DB) bash -c ' \
		for i in $$(seq 2 $(p)); do \
			mariadb -u root -pglpi -e "DROP DATABASE IF EXISTS glpi_test_$$i"; \
			mariadb -u root -pglpi -e "CREATE DATABASE glpi_test_$$i CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"; \
			mariadb-dump -u root -pglpi --single-transaction glpi_test | mariadb -u root -pglpi glpi_test_$$i; \
			echo "Database glpi_test_$$i created and populated"; \
		done \
	'
.PHONY: test-db-clone

e2e-db-install: ## Install e2e testing's database
	$(CONSOLE) database:install \
		-r -f \
		--db-host=db \
		--db-port=3306 \
		--db-name=glpi_e2e \
		--db-user=root \
		--db-password=glpi \
		--no-interaction \
		--no-telemetry \
		--env=e2e_testing
.PHONY: e2e-db-install

e2e-db-update: ## Update e2e testing's database
	$(CONSOLE) database:update \
		-n \
		--allow-unstable \
		--force \
		--skip-db-checks  \
		--env=e2e_testing
.PHONY: e2e-db-update

e2e-db-check: ## Ensure the e2e database is up to date before running the tests
	@if $(CONSOLE) database:is_up_to_date --env=e2e_testing >/dev/null 2>&1; then \
		exit 0; \
	fi; \
	printf $(_ERROR) "playwright" "The e2e database is out of date or not yet installed."; \
	if [ -t 0 ]; then \
		read -p "Reinstall it now? [y/N] " answer; \
		if [ "$$answer" = "y" ] || [ "$$answer" = "Y" ]; then \
			$(MAKE) --no-print-directory e2e-db-install; \
		else \
			printf $(_ERROR) "playwright" "Aborted. Run \"make e2e-db-install\" to reinstall it."; \
			exit 1; \
		fi; \
	else \
		printf $(_ERROR) "playwright" "Run \"make e2e-db-install\" to reinstall it."; \
		exit 1; \
	fi
.PHONY: e2e-db-check

## —— Dependencies —————————————————————————————————————————————————————————————
composer: ## Run a composer command, example: make composer c='require mypackage/package'
	@$(eval c ?=)
	$(PHP) composer $(c)
.PHONY: composer

npm: ## Run a npm command, example: make npm c='install mypackage/package'
	@$(eval c ?=)
	$(PHP) npm $(c)
.PHONY: npm

## —— Testing and static analysis ——————————————————————————————————————————————
phpunit: ## Run phpunits tests, example: make phpunit c='tests/functional/Glpi/MySpecificTest.php'
	@$(eval c ?=)
	$(PHP) php vendor/bin/phpunit $(c)
.PHONY: phpunit

paratest: ## Run paratest, example: make paratest p=8
	@$(eval p ?= 4)
	@$(eval c ?=)
	$(PHP) php vendor/bin/paratest -p $(p) $(c)
.PHONY: paratest

phpstan: ## Run phpstan
	@$(eval c ?=)
	$(PHP) php vendor/bin/phpstan --memory-limit=1G $(c)
.PHONY: phpstan

phpstan-generate-baseline: c=--generate-baseline=.phpstan-baseline.php analyze  ## Generate phpstan baseline file
phpstan-generate-baseline: phpstan
.PHONY: phpstan-generate-baseline

parallel-lint:
	@$(eval c ?=.)
	$(PHP) php vendor/bin/parallel-lint \
		--show-deprecated \
		--colors \
		--exclude ./files/ \
		--exclude ./marketplace/ \
		--exclude ./plugins/ \
		--exclude ./vendor/ \
		$(c)
.PHONY: parallel-lint

psalm: ## Run psalm analysis
	@$(eval c ?=)
	$(PHP) php vendor/bin/psalm $(c)
.PHONY: psalm

rector-check: ## Run rector with dry run
	@$(eval c ?=)
	$(PHP) php vendor/bin/rector --dry-run $(c)
.PHONY: rector-check

rector: ## Run rector
	@$(eval c ?=)
	$(PHP) php vendor/bin/rector $(c)
.PHONY: rector

playwright: e2e-db-check ## Run playwright tests
	@$(eval c ?=)
	$(CONSOLE) config:set url_base $(E2E_BASE_URL) --env=e2e_testing
	$(PLAYWRIGHT) test $(c)
.PHONY: playwright

playwright-isolated: e2e-db-check ## Run the isolated playwright tests (tests that change global data)
	@$(eval c ?=)
	$(CONSOLE) config:set url_base $(E2E_BASE_URL) --env=e2e_testing
	$(PLAYWRIGHT) test -c playwright.isolated.config.ts $(c)
.PHONY: playwright-isolated

playwright-report: ## View playwright reports
	@$(eval c ?=)
	$(CONSOLE) config:set url_base $(E2E_BASE_URL) --env=e2e_testing
	$(PLAYWRIGHT) show-report tests/e2e/results --host=0.0.0.0 $(c)
.PHONY: playwright-report

playwright-isolated-report: ## View the isolated playwright reports
	@$(eval c ?=)
	$(CONSOLE) config:set url_base $(E2E_BASE_URL) --env=e2e_testing
	$(PLAYWRIGHT) show-report tests/e2e/results-isolated --host=0.0.0.0 $(c)
.PHONY: playwright-isolated-report

playwright-ui: e2e-db-check ## Open playwright's UI mode
	@$(eval c ?=)
	$(PLAYWRIGHT) test --ui-host=0.0.0.0 --ui-port=9323 $(c)
.PHONY: playwright-ui

## —— Knowledge base live collaboration tests —————————————————————————————————
collab-test-js: ## Run the shared document tests (Vitest, no PHP, database or browser)
	$(PHP) npm run test:run -- tests/js/modules/Knowbase/Collaboration
.PHONY: collab-test-js

collab-test-races: ## Run the race tests (several PHP processes on the test database)
	$(PHP) php vendor/bin/phpunit tests/functional/Glpi/Knowbase/Collaboration
.PHONY: collab-test-races

collab-test-http: ## Run the real HTTP tests (against the running test instance)
	$(PHP) php vendor/bin/phpunit tests/web/Glpi/Knowbase/Collaboration
.PHONY: collab-test-http

collab-test-browser: e2e-db-check ## Run the two-browser and round-trip tests (Playwright)
	@$(eval c ?=)
	$(CONSOLE) config:set url_base $(E2E_BASE_URL) --env=e2e_testing
	$(PLAYWRIGHT) test tests/e2e/specs/Knowbase/Collaboration $(c)
.PHONY: collab-test-browser

collab-perf: ## Run the performance harness, example: make collab-perf hardware='my machine' requests=50
	@$(eval requests ?= 50)
	$(PHP) php tests/src/Knowbase/Collaboration/bin/performance.php --hardware="$(hardware)" --requests=$(requests)
.PHONY: collab-perf

## —— Coding standards —————————————————————————————————————————————————————————
phpcsfixer-check: ## Check for php coding standards issues
	$(PHP) vendor/bin/php-cs-fixer check --diff -vvv
.PHONY: phpcsfixer-check

phpcsfixer: ## Fix php coding standards issues
	$(PHP) vendor/bin/php-cs-fixer fix
.PHONY: phpcsfixer

## —— Linters ——————————————————————————————————————————————————————————————————
lint: lint-php lint-scss lint-twig lint-js lint-playwright ## Run all linters
.PHONY: lint

lint-php: ## Run the php linter script
	$(PHP) .github/actions/lint_php-lint.sh
.PHONY: lint-php

lint-scss: ## Run the scss linter script
	$(PHP) .github/actions/lint_scss-lint.sh
.PHONY: lint-scss

lint-twig: ## Run the twig linter script
	$(PHP) .github/actions/lint_twig-lint.sh
.PHONY: lint-twig

lint-js: ## Run the js linter script
	$(PHP) .github/actions/lint_js-lint.sh
.PHONY: lint-js

lint-playwright: ## Run the ts linter script
	$(PHP) npx tsc -p tsconfig.json --noEmit
.PHONY: lint-playwright

## —— Xdebug ———————————————————————————————————————————————————————————————————
XDEBUG_FILE = xdebug-mode.ini

xdebug-off: ## Disable xdebug
	$(PHP_ROOT) bash -c 'echo "xdebug.mode=off" > $(INI_DIR)/$(XDEBUG_FILE)'
	$(PHP_ROOT) service apache2 reload
.PHONY: xdebug-off

xdebug-on: ## Enable xdebug
	$(PHP_ROOT) bash -c 'echo "xdebug.mode=debug" > $(INI_DIR)/$(XDEBUG_FILE)'
	$(PHP_ROOT) bash -c 'echo "xdebug.start_with_request=1" >> $(INI_DIR)/$(XDEBUG_FILE)'
	$(PHP_ROOT) service apache2 reload
.PHONY: xdebug-on

xdebug-profile: ## Enable xdebug performance profiling
	$(PHP_ROOT) bash -c 'echo "xdebug.mode=profile" > $(INI_DIR)/$(XDEBUG_FILE)'
	$(PHP_ROOT) bash -c 'echo "xdebug.start_with_request=1" >> $(INI_DIR)/$(XDEBUG_FILE)'
	$(PHP_ROOT) service apache2 reload
.PHONY: xdebug-profile

xdebug-reset: ## Reset xdebug config by deleting custom ini file
	$(PHP_ROOT) bash -c 'test -e $(INI_DIR)/$(XDEBUG_FILE) && rm $(INI_DIR)/$(XDEBUG_FILE) || true'
	$(PHP_ROOT) service apache2 reload
.PHONY: xdebug-reset
