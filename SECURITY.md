# Security Policy

## Scope & Design Assumptions

**Localhost — Developer Command Center** is designed exclusively as a **local-only development utility** running on a developer's workstation (`127.0.0.1` / `::1`).

- By default, PHP enforces loopback-only access (`403 Forbidden` for non-loopback clients).
- Exposing this dashboard to a LAN or the public internet is **not recommended**. If you configure reverse-proxy or remote access, you must enforce strong authentication at both the web server and application layers (`allow_remote_access` + `remote_auth_token`).
- Your web server (e.g., Nginx) must block direct HTTP access to internal directories (`app/`, `views/`, `tests/`, `storage/`, `.git/`, and `config.local.php`). See `README.md` for the exact Nginx `location` deny rules.
- Git inspection is strictly read-only, uses bounded timeouts, and never reads `.env`, `wp-config.php`, private keys, or credentials.

## Reporting a Vulnerability

If you discover a security vulnerability in Localhost, please do **not** open a public issue with exploit details.

Instead, report it privately via GitHub Security Advisories on the repository:
https://github.com/itsmepronay/localhost/security/advisories/new

Please include:
- A clear description of the vulnerability and affected file(s).
- Steps to reproduce or a minimal proof of concept.
- Potential impact and any suggested remediation.
