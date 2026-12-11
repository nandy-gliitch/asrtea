# Abadahigwa SACCO Tea Consumption System — Head Office Edition

PHP application for recording staff and guest tea consumption, managing employees and tea prices, and producing daily/monthly reports.

## Current deployment status

This repository contains application source files only. It does not contain a production database or employee records.

## Requirements

- PHP 7.4 or newer
- PDO SQLite extension enabled
- A writable `data/` directory for the SQLite database

## Important security notes

- Never commit `data/`, SQLite database files, passwords, API keys, or real employee information.
- Keep the GitHub repository private while the application is being prepared.
- Use sample records during deployment testing.
- Before production use, configure HTTPS, secure backups, access controls, and SACCO approval.

See `SETUP-INSTRUCTIONS.txt` for the original installation notes. Hosting compatibility, persistent storage, and database backups must be verified before production deployment.
