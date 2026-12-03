# Shortcuts for the local Docker development stack. Run `make help`.
DC = docker compose -f deploy/dev/docker-compose.yml
PHP = $(DC) run --rm app

.PHONY: help setup up down logs shell test test-app test-scanner check check-php check-admin check-scanner check-audit hooks migrate fresh lan lan-stop

help:
	@echo "make setup        first-time install (composer, npm, key, migrate, build)"
	@echo "make up           start everything (admin http://localhost:8100, scanner http://localhost:5181)"
	@echo "make down         stop everything (data is kept)"
	@echo "make logs         follow logs"
	@echo "make shell        bash inside the PHP container (artisan, composer, npm)"
	@echo "make test         run Pest + Vitest"
	@echo "make check        everything before a commit: format, static analysis, types, lint, all tests, audits"
	@echo "make hooks        run 'make check' automatically before every git commit (once per clone)"
	@echo "make migrate      run new migrations"
	@echo "make fresh        DROP all tables and re-migrate + seed (dev only!)"
	@echo "make lan          serve over HTTPS on your Wi-Fi to test with a phone"
	@echo "make lan-stop     stop LAN mode and go back to the normal dev server"

setup:
	$(DC) build
	$(DC) up -d mysql redis mailpit
	test -f app/.env || cp app/.env.example app/.env
	grep -q '^EMS_BLIND_INDEX_KEY=.' app/.env || sed -i "s/^EMS_BLIND_INDEX_KEY=.*/EMS_BLIND_INDEX_KEY=$$(openssl rand -hex 32)/" app/.env
	grep -q '^EMS_SYNC_SECRET=.' app/.env || sed -i "s/^EMS_SYNC_SECRET=.*/EMS_SYNC_SECRET=$$(openssl rand -hex 32)/" app/.env
	$(PHP) sh -c "composer install && php artisan key:generate --no-interaction && php artisan migrate --force && php artisan db:seed --force && php artisan ems:keys:generate ticket && php artisan ems:keys:generate walkin && php artisan ems:keys:generate bundle && npm install && npm run build"
	$(DC) run --rm scanner npm install

up:
	$(DC) up -d

down:
	$(DC) down

logs:
	$(DC) logs -f

shell:
	$(PHP) bash

test: test-app test-scanner

test-app:
	$(PHP) php artisan test

test-scanner:
	$(DC) run --rm --no-deps scanner npm test

# ---------------------------------------------------------------- checks (needs `make up`)
EXEC = $(DC) exec -T app

check: check-php check-admin check-scanner check-audit
	@echo "All checks passed."

check-php:
	$(EXEC) sh -c 'vendor/bin/pint --test && vendor/bin/phpstan analyse --memory-limit=1G --no-progress && php artisan test'

check-admin:
	cd app && npx tsc --noEmit && npx eslint resources/js && npx prettier --check resources/js

check-scanner:
	cd scanner && npx tsc -b --noEmit && npx oxlint src && npx vitest run

# Runtime dependencies only: build tools have accepted, documented advisories (docs/security-review-2026-12-03.md).
check-audit:
	$(EXEC) composer audit --no-interaction
	cd app && npm audit --omit=dev
	cd scanner && npm audit --omit=dev
	cd cloudflare && npm audit --omit=dev

hooks:
	git config core.hooksPath .githooks
	@echo "make check now runs before every commit (skip once with: git commit --no-verify)"

migrate:
	$(PHP) php artisan migrate

fresh:
	$(PHP) php artisan migrate:fresh --seed

lan:
	./deploy/dev/lan/setup.sh

lan-stop:
	$(DC) --profile lan stop lan-proxy
	$(DC) up -d vite
