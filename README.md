# Promenade Homeowners

Community events and airline-style table-seat booking for the Promenade Homeowners WordPress website.

## Current status

Version 2.0 foundation. The repository starts from the working Promenade Homeowners v1.2.0 plugin and provides a maintainable project structure for future development.

## Repository layout

- `wordpress-plugin/promenade-homeowners/` — installable WordPress plugin source
- `build/` — generated installable ZIP files
- `tests/` — automated and manual test notes
- `docs/` — technical project documentation
- `.github/workflows/` — automated PHP syntax checks

## Local requirements

- PHP 8.1 or newer
- WordPress 6.5 or newer
- MySQL/MariaDB supported by WordPress

## Building the plugin ZIP

From the repository root:

```bash
cd wordpress-plugin
zip -r ../build/promenade-homeowners.zip promenade-homeowners
```

## Installation

Upload `build/promenade-homeowners.zip` through:

WordPress Dashboard → Plugins → Add New Plugin → Upload Plugin
