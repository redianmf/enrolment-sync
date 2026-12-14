.PHONY: up down build migrate test test-stop cli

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

cli:
	docker compose run --rm api php bin/sync $(ARGS)
