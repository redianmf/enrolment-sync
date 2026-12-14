.PHONY: up down build migrate test test-web e2e test-stop cli

up:
	docker compose up -d --build

down:
	docker compose down

build:
	docker compose build

migrate:
	docker compose run --rm api php bin/sync create-schema

test:
	docker compose run --rm api vendor/bin/phpunit

test-web:
	docker compose run --rm web sh -c "npm run typecheck && npm run lint && npm test"

# Browser test runs on the host (needs Node and a Playwright browser):
#   npm --prefix web install && npx --prefix web playwright install chromium
# with `docker compose up -d --build` running first.
e2e:
	npm --prefix web run test:e2e

cli:
	docker compose run --rm api php bin/sync $(ARGS)
