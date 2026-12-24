### Changed

- **Lessons from broader keys.** A key or app connection for the organisation or a client can now propose lessons, save their task records, receive approved lessons and report outcomes in every product it covers. It names the product with `product_id`. Lessons also arrive when the task text names exactly one of the products. A key for a single product works as before. The product must have lesson proposals on, and a person still approves every lesson. [Contract](docs/CONTRACTS.md#310-instituta_propose--post-proposals)
- **Limits for automatic lesson drafts.** The daily limit now counts each key or connected app in each product. It used to be shared by all keys of one person. At most 5 open drafts per person and product and 20 drafts a day per organisation still apply.
- **Clear lesson limits.** Refusals and `limits` in `instituta://me` say whether the `product_id` is missing, lesson proposals are off or a limit is reached, and which one.
