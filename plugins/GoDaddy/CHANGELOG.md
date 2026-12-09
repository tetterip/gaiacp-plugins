# Changelog

Every version of this plugin, newest first. The version is in `plugin.json`; it is installed from the plugin catalogue.

## [1.0.2] - 2026-12-09

- The domain is URL-encoded where it is part of the API address.

## [1.0.1] - 2026-11-17

- Moved out of GaiaCP into the plugin catalogue: install it under Settings → System → Plugin catalogue. An install that
  had it keeps it, with its settings and data, and updates it from the catalogue from now on. No change to how it
  works.

## [1.0.0] - 2026-11-12

- Domains at GoDaddy: register, transfer, renew, nameservers, the daily expiry sync and the EPP code
- Contact details (registrant, admin, tech, billing) and the registrar lock
- Tells the client area's domain search whether a domain is free
- Test environment switch, for GoDaddy's OTE (api.ote-godaddy.com)
