# Changelog

Every version of this plugin, newest first. The version is in `plugin.json`; it is installed from the plugin catalogue.

## [1.0.4] - 2026-12-09

- The notification's preview text is escaped like the message itself, so a ticket subject such as `<!channel>` no longer
  mentions the whole channel.

## [1.0.3] - 2026-11-22

- Moved out of GaiaCP into the plugin catalogue: install it under Settings → System → Plugin catalogue. An install that
  had it keeps it, with its settings and data, and updates it from the catalogue from now on. No change to how it
  works.

## [1.0.2] - 2026-10-26

- Translated into German, Spanish, French, Italian, Dutch, Polish, Brazilian Portuguese and Turkish (machine translated)

## [1.0.1] - 2026-10-24

- Its settings page is under Settings → Email & notifications (Settings regrouped)

## [1.0.0] - 2026-10-23

- Slack: GaiaCP's events (new orders, payments, tickets, servers down and up, …) posted to a Slack channel through
  its incoming webhook, one short message each with a link to its page in the admin area. Settings → Slack: the
  webhook URL (stored encrypted), the events and Send a test message.
