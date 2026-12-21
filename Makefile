# Deploy: make publish REMOTE=<rclone remote>:<path to app directory>,
# or set REMOTE=... in the optional, ignored deploy.env
-include deploy.env

.PHONY: test
test: vendor/autoload.php
	composer test

# Installs dependencies on first use and whenever composer.lock changes.
vendor/autoload.php: composer.lock
	composer install
	touch $@

# Fails unless config/config.php exists and is valid.
.PHONY: config
config: vendor/autoload.php
	@php -r 'require "vendor/autoload.php"; try { UptimeMonitor\Config::load("config/config.php", getcwd()); } catch (Throwable $$e) { fwrite(STDERR, $$e->getMessage() . "\n"); exit(1); }'

# Runtime files, config and production dependencies into build/.
.PHONY: build
build: config
	rm -rf build
	mkdir -p build/config build/data
	cp -r .htaccess bin public src composer.json composer.lock build/
	cp config/.htaccess config/config.php build/config/
	cp data/.htaccess build/data/
	cd build && composer install --no-dev --optimize-autoloader --no-interaction --quiet
	printf 'Require all denied\n' > build/vendor/.htaccess
	rm build/composer.json build/composer.lock

# Refuses to deploy when tests fail. Remote files missing in build/ are
# deleted, except the data directory.
.PHONY: publish
publish: remote config test build
	rclone sync -v \
		--filter '+ /data/.htaccess' \
		--filter '- /data/**' \
		build/ $(REMOTE)

.PHONY: remote
remote:
	@test -n "$(REMOTE)" || { echo "Set REMOTE, e.g. make publish REMOTE=mywebspace:uptime-monitor"; exit 1; }
