### Fixed

- **Governing rules reach the agent** (#815). `instituta_context` often returned an empty `rules` list although a rule applied, because long documents on the same topic outscored it. Rules now compete with each other, at most five are returned, and the rest are listed in `omitted` with `rule_limit`. A task that names a product now gets that product's rules and decisions as governing, and its exception replaces the fleet default, without a `product_id`. [Contract](docs/CONTRACTS.md#321-instituta_context--get-context)
