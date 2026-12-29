# Security policy

Use the latest compatible OJS 3.5 plugin release and keep OJS and PHP updated.
OJS controls roles, journals, stages, review assignments, files and publication.
Check the release SHA-256 before installation. Back up files and the database
before upgrading. See [configuration and data flows](README.md#external-services-and-data).

Restrict plugin management and database backups to trusted administrators.
Use TLS, redact launch queries and authorization headers from logs, and issue
a different random secret for each journal and Studio connection. Rotate it
on both servers if exposure is suspected. Disable the integration while resolving
an incident and review active sessions with the Studio administrator.

## Reporting a vulnerability

Email [contact@openmanuscript.org](mailto:contact@openmanuscript.org) privately
with the subject `Security: OJS Studio Integration`. Include the plugin, PHP
and OJS versions, affected role and an example using synthetic data.
Keep reports out of public issues and pull requests. Omit real manuscripts,
personal data, signed launch URLs, credentials and logs containing secrets.
Coordinate disclosure with the maintainers before making details public.
