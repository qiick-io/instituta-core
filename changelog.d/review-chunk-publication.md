### Changed

- **Review decisions.** A confirmed decision set applies its entries in chunks of 20. All approvals of a chunk publish into one new vault version. Before, each approval created its own version with a full copy of the snapshot's memberships. A 76-lesson set now creates 4 versions instead of 76, and writes about 27,000 rows instead of 465,000. Each entry still has its own result, revision, change record and audit. If an entry fails for another reason than a refusal, the chunk is applied again one entry at a time.
