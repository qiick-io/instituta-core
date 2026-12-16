#!/usr/bin/env bash
set -euo pipefail

providers=$(php -r 'require "vendor/autoload.php"; echo implode(PHP_EOL, array_column(App\Enums\SourceProviderEnum::cases(), "value"));')
runtime_groups=()

while IFS= read -r provider; do
  runtime_groups+=("--group=connector-runtime-$provider")
done <<< "$providers"

runtime_report=$(mktemp)
trap 'rm -f "$runtime_report"' EXIT

vendor/bin/pest tests/Feature/ConnectorSchemaTest.php --compact --fail-on-empty-test-suite --fail-on-skipped
vendor/bin/pest tests/Feature "${runtime_groups[@]}" --compact --fail-on-empty-test-suite --fail-on-skipped --fail-on-incomplete --fail-on-risky --log-junit "$runtime_report"
php scripts/check-connector-runtime-report.php "$runtime_report"
