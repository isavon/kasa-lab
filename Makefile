# ==============================================================================
# Configuration
# ==============================================================================
SHELL          := /bin/bash
.SHELLFLAGS    := -eu -o pipefail -c
.DEFAULT_GOAL  := help
ARGS ?=

DOCKER_COMPOSE := docker compose
PHP_SERVICE    := php
DOCKER_EXEC    := $(DOCKER_COMPOSE) exec -T $(PHP_SERVICE)

PHP            := $(DOCKER_EXEC) $(PHP_SERVICE)
CONSOLE        := $(PHP) bin/console
CONSOLE_TEST   := $(DOCKER_EXEC) env APP_ENV=test $(PHP_SERVICE) bin/console

# Colors for terminal output
GREEN  := \033[0;32m
YELLOW := \033[0;33m
CYAN   := \033[0;36m
RESET  := \033[0m

# ==============================================================================
# Help
# ==============================================================================
.PHONY: help
help:
	@echo -e "$(CYAN)Available targets:$(RESET)"
	@awk 'BEGIN {FS = ":.*##"; printf "\n"} /^[a-zA-Z0-9_-]+:.*##/ { printf "  $(GREEN)%-22s$(RESET) %s\n", $$1, $$2 } /^##@/ { printf "\n$(YELLOW)%s$(RESET)\n", substr($$0, 5) } ' $(MAKEFILE_LIST)

##@ Infrastructure & Lifecycle
.PHONY: up down restart logs sh

up: ## Start all containers in detached mode
	$(DOCKER_COMPOSE) up -d --wait

down: ## Stop all containers
	$(DOCKER_COMPOSE) down

restart: down up ## Restart all containers

logs: ## Tail logs from PHP container
	$(DOCKER_COMPOSE) logs -f $(PHP_SERVICE)

sh: ## Open interactive shell inside PHP container
	$(DOCKER_COMPOSE) exec $(PHP_SERVICE) bash

##@ Cache
.PHONY: cc

cc: ## Clear and warmup Symfony cache
	$(CONSOLE) cache:clear

##@ Database & Doctrine
.PHONY: db-prepare db-status db-migrate db-diff db-reset db-validate

db-prepare: ## Create database and run migrations
	$(CONSOLE) doctrine:database:create --if-not-exists
	$(CONSOLE) doctrine:migrations:migrate --no-interaction --allow-no-migration

db-status: ## Status Doctrine migrations
	$(CONSOLE) doctrine:migrations:status --no-interaction

db-migrate: ## Execute pending Doctrine migrations
	$(CONSOLE) doctrine:migrations:migrate --no-interaction

db-diff: ## Generate a new migration by comparing entities with database
	$(CONSOLE) doctrine:migrations:diff --no-interaction

db-reset: ## Drop, recreate, and migrate database from scratch
	$(CONSOLE) doctrine:database:drop --force --if-exists
	$(MAKE) db-prepare

db-validate: ## Validate Doctrine mapping and database schema sync
	$(CONSOLE) doctrine:schema:validate

##@ Static Analysis
.PHONY: cs-check cs-fix phpstan

cs-check: ## Check code style without modifying files
	$(DOCKER_EXEC) vendor/bin/php-cs-fixer fix --dry-run --diff

cs-fix: ## Automatically fix code style violations
	$(DOCKER_EXEC) vendor/bin/php-cs-fixer fix

phpstan: cc ## Run PHPStan static analysis
	$(DOCKER_EXEC) vendor/bin/phpstan analyse --memory-limit=512M $(ARGS)

##@ Dependencies
.PHONY: audit

audit: ## Check locked dependencies for security advisories
	$(DOCKER_EXEC) composer audit --locked

##@ Testing
.PHONY: test-db-prepare test

test-db-prepare: ## Recreate clean test database and apply migrations
	$(CONSOLE_TEST) doctrine:database:drop --force --if-exists
	$(CONSOLE_TEST) doctrine:database:create
	$(CONSOLE_TEST) doctrine:migrations:migrate --no-interaction --allow-no-migration

test: ## Run all PHPUnit test suites
	$(DOCKER_EXEC) vendor/bin/phpunit $(ARGS)
