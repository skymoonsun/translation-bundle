PHP_VERSION ?= 8.4
IMAGE := translation-bundle-dev:$(PHP_VERSION)
RUN := docker run --rm \
	--user "$$(id -u):$$(id -g)" \
	-e HOME=/tmp -e COMPOSER_HOME=/tmp/composer \
	-v "$(CURDIR)":/app -w /app $(IMAGE)

.PHONY: image install test

image:
	docker build --quiet --build-arg PHP_VERSION=$(PHP_VERSION) -t $(IMAGE) -f Dockerfile.dev .

install: image
	$(RUN) composer update --no-interaction --prefer-dist

test:
	$(RUN) vendor/bin/phpunit $(ARGS)
