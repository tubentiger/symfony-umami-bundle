# Alles läuft in einem Wegwerf-Container; lokal braucht es nur Docker
IMAGE ?= composer:2
RUN = docker run --rm -t -v "$(CURDIR)":/app -w /app $(IMAGE)

.DEFAULT_GOAL := help
.PHONY: help install check validate audit cs-fix cs phpstan test

help: ## Diese Hilfe
	@grep -E '^[a-z-]+:.*## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*## "}; {printf "  %-10s %s\n", $$1, $$2}'

install: ## Abhängigkeiten installieren
	$(RUN) composer update --no-interaction --prefer-dist --no-progress

check: validate audit cs phpstan test ## Alle Prüfungen wie in der CI

validate: ## composer.json prüfen
	$(RUN) composer validate --strict

audit: ## Bekannte Sicherheitslücken in Abhängigkeiten
	$(RUN) composer audit

cs-fix: ## Code-Stil anwenden
	$(RUN) php vendor/bin/php-cs-fixer fix

cs: ## Code-Stil prüfen
	$(RUN) php vendor/bin/php-cs-fixer fix --dry-run --diff

phpstan: ## Statische Analyse (Level 8)
	$(RUN) php vendor/bin/phpstan analyse --no-progress

test: ## Tests (Pest)
	$(RUN) php vendor/bin/pest
