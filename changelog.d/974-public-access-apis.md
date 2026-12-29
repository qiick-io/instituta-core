### Changed

- Update Laravel Access to rc.12 and use its first-admin bootstrap action for setup, with an audit entry after the grant commits.
- Use `instituta:create-user --role=super-admin` to bootstrap the first instance administrator. Authorized administrators grant subsequent instance super-admin access.
- Instance group writes record `group-membership`, `group-member-removal` and `group-role-sync` access activity. Membership changes advance the affected user's instance-member authorization epoch.

### Fixed

- After instance super-admin bootstrap, `db:seed` warns and skips the optional initial account. The `instituta:create-user` command reports how to recover access when asked to create another super-admin.
