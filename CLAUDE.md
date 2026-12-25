# wp-woo-selling-plans — Agent Operating Guide

AGPL-3.0-or-later WordPress plugin (requires WooCommerce): subscriptions and selling plans for WooCommerce, renewed through Square.
README.md is the contract. PHP rules: SOP *Stack Standards → PHP*.

## Layout

- `src/` (outside `Wp/`) — pure, WordPress-free logic. Everything here is unit-tested.
- `src/Wp/` — the WordPress and WooCommerce side; `Plugin` boots only when the required plugins are active.
- `tools/ci.sh` — the gate, on a build runner lane or GitHub Actions, never on the desktop. `tools/ratchet.py` and
  `tools/test_ratchet.py` are shared, byte-identical; change them in opnsense-alloy first.
- `tests/Unit/Wp/` runs the plugin inside WordPress and WooCommerce on SQLite (`tests/bootstrap.php`), in one process: what happens
  when two buyers come at once only the site test shows.
- `tools/site-test.sh` — the plugin on a throwaway WordPress with WooCommerce, on a build runner lane; `tests/WordPress/` holds its
  checks. It and `tests/WordPress/shop.py` are the same in every companion plugin: change them in all.

## Rules

- Enforce the concern exactly as the source stores do; never document a behaviour as unsupported without the
  operator's permission.
- The data model and PHP API are a public contract with wp-woo-idempotent-importer; change them only
  compatibly. Writes through the API are idempotent.
- Version stays 0.0.1 until a public release.
