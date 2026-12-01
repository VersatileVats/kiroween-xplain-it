# Storybook mode: verification results

Browser verification for tasks 8.1-8.3 was waived by the user. The user will test in their own browser and give feedback. No screenshots were taken for these tasks.

Checked instead:
- `node --check` on the changed storybook scripts (syntax check).
- PHPUnit for the Markup helpers (`php vendor/bin/phpunit --exclude-group db,live`).
