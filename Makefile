SAIL := ./vendor/bin/sail

.PHONY: up down test test-js lint check sync verify demo

up:
	$(SAIL) up -d
	$(SAIL) artisan migrate --force
	$(SAIL) npm ci
	$(SAIL) npm run build

down:
	$(SAIL) down

test:
	$(SAIL) test

test-js:
	$(SAIL) npm run typecheck
	$(SAIL) npm run lint
	$(SAIL) npm test
	$(SAIL) npm run build

lint:
	$(SAIL) bin pint --test
	$(SAIL) php vendor/bin/phpstan analyse --memory-limit=1G

check: lint test test-js

sync:
	$(SAIL) artisan sales:sync

verify:
	$(SAIL) artisan sales:verify

demo:
	$(SAIL) artisan demo:seed
