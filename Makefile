.DEFAULT_GOAL := test
RUNTIME_ASSETS := ember-proto.tar.gz
include runtime.mk

PHP ?= php
COMPOSER ?= composer
LARAVEL ?= ^12.0 || ^13.0
# A checkout of ember.php to test instead of its published release, as the version composer.json requires.
PHP_SDK_DIR ?=
CONSUMER := .require["laravel/framework"] = $$laravel | if $$sdk == "" then . else \
	.repositories["ember.php"] = {type: "path", url: $$sdk, options: {versions: {"cloudproud/ember.php": $$version}}} | .require["cloudproud/ember.php"] = "*@dev" end

.PHONY: lint test test-all

lint:
	$(COMPOSER) validate --strict --no-check-publish
	find config src tests -name '*.php' -print0 | xargs -0 -n1 $(PHP) -l >/dev/null

# Install the package in a fresh application and exercise Laravel's discovery of it.
test: runtime
	@set -e; app=$$(mktemp -d); trap 'rm -rf "$$app"' EXIT; \
	  mkdir -p "$$app/bootstrap/cache" "$$app/storage/logs" "$$app/proto" "$$app/packages/ember.laravel"; \
	  cp -r composer.json config src "$$app/packages/ember.laravel/"; \
	  jq --arg laravel '$(LARAVEL)' --arg sdk '$(abspath $(PHP_SDK_DIR))' \
	    --arg version "$$(jq -r '.require["cloudproud/ember.php"] | ltrimstr("^")' composer.json).x-dev" '$(CONSUMER)' tests/composer.json > "$$app/composer.json"; \
	  $(COMPOSER) -d "$$app" update --no-interaction --no-plugins --no-scripts --no-progress --quiet; \
	  (cd "$(RUNTIME_DIR)/proto" && protoc -I . --php_out="$$app/proto" ember/v1/event.proto ember/v1/sensor.proto \
	    opentelemetry/proto/*/v1/*.proto opentelemetry/proto/collector/trace/v1/*.proto); \
	  $(PHP) -d zend.exception_ignore_args=1 tests/run.php "$$app"; \
	  $(PHP) -d zend.exception_ignore_args=1 tests/run.php "$$app" scheduler; \
	  $(PHP) -d zend.exception_ignore_args=1 tests/redaction.php "$$app"

# Laravel 13 needs PHP 8.3.
test-all:
	$(MAKE) test LARAVEL='^12.0'
	@if $(PHP) -r 'exit((int) (PHP_VERSION_ID < 80300));'; then $(MAKE) test LARAVEL='^13.0'; fi
