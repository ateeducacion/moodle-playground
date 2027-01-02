PORT ?= 8080
LOCAL_PORT ?= 8081
LOCAL_PHP ?= php84
DEFAULT_BRANCH ?= MOODLE_503_STABLE
JOBS ?= 2
# Auto-detect PHP 8.3 binary: check Homebrew paths (Apple Silicon, Intel), then system php
PHP_BIN ?= $(or \
  $(wildcard /opt/homebrew/opt/php@8.3/bin/php),\
  $(wildcard /usr/local/opt/php@8.3/bin/php),\
  $(shell command -v php 2>/dev/null))
export PHP_BIN

# Verify PHP 8.3 is available
check-php:
	@if [ -z "$(PHP_BIN)" ]; then \
		echo "ERROR: No PHP binary found. Install PHP 8.3 via: brew install php@8.3"; \
		exit 1; \
	fi
	@PHP_VER=$$($(PHP_BIN) -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;' 2>/dev/null); \
	if [ "$$PHP_VER" != "8.3" ]; then \
		echo "ERROR: PHP 8.3 required but $(PHP_BIN) is PHP $$PHP_VER"; \
		echo "Install PHP 8.3 via: brew install php@8.3"; \
		exit 1; \
	fi
	@echo "Using PHP 8.3: $(PHP_BIN)"

.PHONY: deps build-version build-worker build-moosh bundle bundle-all bundle-all-pretty bundle-legacy prepare prepare-dev prepare-dev-pretty prepare-all serve up up-local clean reset check-php test coverage test-mutation test-e2e test-e2e-chrome test-e2e-firefox lint format
.PHONY: bundle-MOODLE_404_STABLE bundle-MOODLE_405_STABLE bundle-MOODLE_500_STABLE bundle-MOODLE_501_STABLE bundle-MOODLE_502_STABLE bundle-MOODLE_503_STABLE bundle-main

deps:
	npm install

build-version:
	npm run build:version

build-worker:
	npm run build-worker

# moosh 2 for the console (ADR-0057). Only the console needs it, so a bundle that
# does not need Composer can still be built without it.
build-moosh:
	@if command -v composer >/dev/null 2>&1; then \
		npm run build-moosh; \
	else \
		echo "WARNING: moosh needs Composer, which was not found. Without moosh, the console only runs the scripts of admin/cli."; \
	fi

# Fast prepare for local iteration: install deps and rebuild the worker bundle only.
prepare: deps build-version build-worker

# Prepare a local dev runtime: worker + one Moodle branch bundle.
prepare-dev: deps build-version build-worker bundle

# Prepare the local dev runtime with colorized parallel output for the worker and bundle.
prepare-dev-pretty: deps build-version build-moosh check-php
	npm run prepare:dev:pretty

# Full prepare for CI/release: worker + all Moodle bundles.
prepare-all: deps build-version build-worker build-moosh bundle-all

# Build one branch (defaults to DEFAULT_BRANCH, override with BRANCH=...).
bundle: check-php build-moosh
	BRANCH=$${BRANCH:-$(DEFAULT_BRANCH)} npm run bundle

# Build all branches; use independent per-branch targets so recursive make can parallelize safely.
bundle-all: check-php
	$(MAKE) --no-print-directory -j $(JOBS) \
		bundle-MOODLE_404_STABLE \
		bundle-MOODLE_405_STABLE \
		bundle-MOODLE_500_STABLE \
		bundle-MOODLE_501_STABLE \
		bundle-MOODLE_502_STABLE \
		bundle-MOODLE_503_STABLE \
		bundle-main

# Colorized multi-branch build for local use.
bundle-all-pretty: deps check-php
	npm run bundle:all:pretty

# Legacy single-branch build via CHANNEL (backward compat)
bundle-legacy:
	CHANNEL=stable500 npm run bundle

# Per-branch bundle targets
bundle-MOODLE_404_STABLE:
	BRANCH=MOODLE_404_STABLE npm run bundle

bundle-MOODLE_405_STABLE:
	BRANCH=MOODLE_405_STABLE npm run bundle

bundle-MOODLE_500_STABLE:
	BRANCH=MOODLE_500_STABLE npm run bundle

bundle-MOODLE_501_STABLE:
	BRANCH=MOODLE_501_STABLE npm run bundle

bundle-MOODLE_502_STABLE:
	BRANCH=MOODLE_502_STABLE npm run bundle

bundle-MOODLE_503_STABLE:
	BRANCH=MOODLE_503_STABLE npm run bundle

bundle-main:
	BRANCH=main npm run bundle

serve:
	PORT=$(PORT) npm run serve

up: deps build-version build-worker build-moosh bundle-all-pretty serve

up-local: deps build-version bundle
	BRANCH=$${BRANCH:-$(DEFAULT_BRANCH)} ./scripts/setup-local.sh $(LOCAL_PORT) $(LOCAL_PHP)

# Generate build metadata first: src/generated/build-version.js is git-ignored,
# and several tests (and the modules they import) expect it to exist.
test: build-version
	node --test tests/**/*.test.js

coverage: build-version
	mkdir -p coverage
	npx c8 --all --src . --include='*.js' --include='*.mjs' --include='src/**' --include='lib/**' --include='scripts/**' \
		--exclude='src/generated/**' --exclude='**/*.config.*' --exclude='sw.bundle.js' \
		--reporter=lcovonly --reporter=text-summary --report-dir=coverage \
		node --test tests/**/*.test.js

# Mutation testing (StrykerJS, ADR-0053): incremental, scoped in
# stryker.config.json (src/shared, src/blueprint, persistence/recovery runtime,
# sw.js, php-worker.js). Report in reports/mutation/index.html.
test-mutation: build-version
	npx stryker run

test-e2e:
	npm run test:e2e

test-e2e-chrome:
	npx playwright test --project=chromium

test-e2e-firefox:
	npx playwright test --project=firefox

lint:
	npx @biomejs/biome check

format:
	npx @biomejs/biome check --fix

clean:
	rm -rf .cache
	rm -rf assets/moodle
	rm -rf assets/moosh
	rm -f assets/manifests/latest.json
	rm -f assets/manifests/MOODLE_*.json
	rm -f assets/manifests/main.json
	touch assets/manifests/.gitkeep

reset: clean
	rm -rf dist
