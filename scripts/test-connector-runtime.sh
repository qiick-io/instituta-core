#!/usr/bin/env bash
set -euo pipefail

providers=$(php -r 'require "vendor/autoload.php"; echo implode(PHP_EOL, array_column(App\Enums\SourceProviderEnum::cases(), "value"));')
registered_groups=$(vendor/bin/pest tests/Feature --list-groups --colors=never | awk '/^ - / {print $2}')
runtime_groups=()

while IFS= read -r provider; do
  group="connector-runtime-$provider"
  if ! grep -Fxq "$group" <<< "$registered_groups"; then
    printf 'Missing runtime fixture for connector provider %s.\n' "$provider" >&2
    exit 1
  fi
  runtime_groups+=("--group=$group")
done <<< "$providers"

vendor/bin/pest tests/Feature/ConnectorSchemaTest.php --compact --fail-on-empty-test-suite --fail-on-skipped
vendor/bin/pest tests/Feature "${runtime_groups[@]}" --compact --fail-on-empty-test-suite --fail-on-skipped --fail-on-incomplete --fail-on-risky
