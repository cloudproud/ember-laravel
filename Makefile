PACKAGE_VERSION := 0.1.0
PHP ?= php
COMPOSER ?= composer
LARAVEL ?= ^12.0 || ^13.0
PHP_SDK_DIR ?=
RUNTIME_ASSETS := ember-proto.tar.gz

.PHONY: build lint test test-all test-consumer
build:
	mkdir -p dist
	@set -e; tmp=$$(mktemp -d); trap 'rm -rf "$$tmp"' EXIT; \
	  jq --arg version '$(PACKAGE_VERSION)' '.version = $$version' composer.json > "$$tmp/composer.json"; \
	  tar --mtime=@0 --owner=0 --group=0 -czf dist/ember-laravel.tar.gz \
	    README.md config/*.php src/*.php src/Console/*.php -C "$$tmp" composer.json
	cd dist && sha256sum ember-laravel.tar.gz > SHA256SUMS

include runtime.mk

lint:
	$(COMPOSER) validate --strict --no-check-publish composer.json
	find config src tests -name '*.php' -print0 | xargs -0 -n1 $(PHP) -l

test: build runtime
	$(MAKE) test-consumer

test-all: build runtime
	$(MAKE) test-consumer LARAVEL='^12.0'
	@if $(PHP) -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);'; then $(MAKE) test-consumer LARAVEL='^13.0'; fi

# Composer ignores repositories from dependencies. Register the SDK in the test application's root.
CONSUMER = .require["laravel/framework"] = $$version | .repositories.ember = \
	(if $$sdk == "" then $$provider[0].repositories.ember else \
	{type: "path", url: $$sdk, options: {versions: {"cloudproud/ember.php": "0.4.0"}}} end)

# Install exactly the release archive and exercise Laravel's Composer discovery in a fresh application.
test-consumer:
	@set -e; app=$$(mktemp -d); trap 'rm -rf "$$app"' EXIT; \
	  mkdir -p "$$app/bootstrap/cache" "$$app/storage/logs" "$$app/proto" "$$app/packages/ember-laravel"; \
	  tar -xzf dist/ember-laravel.tar.gz -C "$$app/packages/ember-laravel"; \
	  jq --arg version '$(LARAVEL)' --arg sdk '$(abspath $(PHP_SDK_DIR))' --slurpfile provider composer.json \
	    '$(CONSUMER)' tests/composer.json > "$$app/composer.json"; \
	  $(COMPOSER) -d "$$app" update --no-interaction --no-plugins --no-scripts --no-progress; \
	  cd "$(RUNTIME_DIR)/proto"; \
	  protoc -I . --php_out="$$app/proto" ember/v1/event.proto ember/v1/sensor.proto \
	    opentelemetry/proto/*/v1/*.proto opentelemetry/proto/collector/trace/v1/*.proto; \
	  cd "$(CURDIR)"; \
	  $(PHP) -d zend.exception_ignore_args=1 tests/run.php "$$app"; \
	  $(PHP) -d zend.exception_ignore_args=1 tests/run.php "$$app" scheduler
