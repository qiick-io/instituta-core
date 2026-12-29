### Changed

- Update Laravel Access to rc.12 and use its first-admin bootstrap action for setup, with an audit entry after the grant commits.
- Use `instituta:create-user --role=super-admin` to bootstrap the first instance administrator. Authorized administrators grant subsequent instance super-admin access.
