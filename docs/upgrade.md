# Namingo Registry Upgrade Guide

## Universal Upgrade System

Namingo Registry v1.0.33 and later use the universal upgrade script.

To upgrade from v1.0.32 or any later version to the latest release:

```bash
bash <(wget -qO- https://namingo.org/upgrade.sh)
```

### v1.0.43 — Registry identity and invoices

Review **Settings → General** before issuing invoices. Enter the registered company name and company number separately. The upgrade preserves the old combined field in the VAT field. If it contains a company number, move it to Company Number and clear VAT. For a registered business, use a VAT ID with its country prefix, such as GB. The panel checks the format locally. It does not verify registration with a tax authority.

The first upgrade records the highest existing invoice ID. Earlier invoices still marked unpaid display **Issued** without a deadline. Stored statuses and balances stay unchanged. New installations start at zero.

For applicants without their own services, WHOIS can be blank and RDAP defaults to the registry's configured HTTPS URL. Administrators creating a registrar in the panel must enter an RDAP server. WHOIS remains optional.

### v1.0.43 — Audit existing hostnames

Update the control panel, EPP and automation together. EPP clients must submit internationalized hostnames as ASCII A-labels (Punycode). The panel's host creation form still converts Unicode names.

On existing registries, run this read-only check once during the upgrade, before the next zone export.

```bash
cd /var/www/cp
php bin/audit-hostnames.php
```

Exit code 0 means all hosts passed, 2 lists hosts for review and 1 indicates an error. Check the reported host IDs and their delegations with the sponsoring registrars. Correct affected names and rerun the audit. Zone export logs and skips invalid NS targets and glue. A domain with no remaining valid nameservers loses its delegation and its DS records are omitted.

### v1.0.43 — Payment gateways and grace credits

The standard upgrade clears only exact matches for the old sample payment credentials in the control panel `.env`. It preserves configured values. Docker users should remove any sample credentials from their deployment environment.

Review `ENABLED_GATEWAYS` and [configure credentials](payment.md#required-configuration-variables) for each deposit provider. Clear the panel cache after changing `.env`. Disabled gateways and gateways with blank or old sample secrets no longer process returns or webhooks. Reconcile any pending payments with the provider.

Deploy the control panel and EPP together. New grace credits reverse the corresponding time on domains in redemption. Review earlier credits separately before restoring affected domains. The upgrade leaves historical balances and expiry dates unchanged.

### v1.0.43 — Stripe deposits

If you accept Stripe deposits, [configure the webhook](payment.md#stripe-deposits) before upgrading. The upgrade adds `STRIPE_WEBHOOK_SECRET=` to the control panel's `.env` only if missing. Docker reads it from the deployment environment. New Stripe deposits require the signing secret.

We recommend scheduling the optional [read-only reconciliation check](payment.md#check-for-missed-deposits) daily on the control panel host. Schedule it separately from `automation/cron.php` and monitor its output.

### v1.0.43 — Link earlier charges for grace-period refunds

If you are upgrading an existing registry to v1.0.43 or later for the first time, run this once after updating the control panel, EPP and automation. Use a maintenance window so a domain cannot be deleted before its earlier charges are linked. New installations can skip this step.

```bash
cd /var/www/cp
php bin/backfill-grace-charges.php --dry-run
```

The preview lists recent registration, renewal and transfer fees (five days) and auto-renewal fees (45 days). It shows the registrar ID, domain, amount, statement and payment IDs, and the proposed reference `domainID:currency:statementID`. The script defaults to a dry run.

**Verify the currency before applying.** Earlier charges do not record currency. Use the following command only if each selected registrar's current currency was also used for those charges. To process one verified registrar, append `--registrar=123` to both commands, replacing `123` with its numeric ID.

```bash
php bin/backfill-grace-charges.php --apply --assume-unchanged-currency
```

The script links a debit only when the registrar, domain, operation, period and amount match a unique statement and the two timestamps are within five seconds. It never issues refunds or changes balances. Already linked charges are skipped on reruns. Keep the output and reconcile any `REVIEW` entries against the original billing records. Check deletions that occurred before linking separately, since adding a reference cannot issue a missed credit retroactively.

Exit code `0` means the run completed without review items. Code `2` means some entries need review, even if other links succeeded. Code `1` indicates an error. Each link commits separately, so a stopped run can be repeated.

## Versions older than v1.0.32

> Older installations must use the legacy sequential upgrade scripts until they reach v1.0.32.
>
> Upgrade scripts **must be run sequentially** without skipping versions.
>
> For example, to upgrade from **v1.0.30** to **v1.0.32**, first run the **v1.0.31** upgrade, then the **1.0.32** upgrade. After reaching v1.0.32, use the universal upgrade system for all subsequent releases.

- v1.0.31 to v1.0.32 - download and run the [update1032.sh](update1032.sh) script.

- v1.0.30 to v1.0.31 - download and run the [update1031.sh](update1031.sh) script.

- v1.0.29 to v1.0.30 - download and run the [update1030.sh](update1030.sh) script.

- v1.0.28 to v1.0.29 - download and run the [update1029.sh](update1029.sh) script.

- v1.0.27 to v1.0.28 - download and run the [update1028.sh](update1028.sh) script.

- v1.0.26 to v1.0.27 - download and run the [update1027.sh](update1027.sh) script.

- v1.0.25 to v1.0.26 - download and run the [update1026.sh](update1026.sh) script.

- v1.0.24.1 to v1.0.25 - download and run the [update1025.sh](update1025.sh) script.

- v1.0.24 to v1.0.24.1 - download and run the [update1024-1.sh](update1024-1.sh) script.

- v1.0.23 to v1.0.24 - download and run the [update1024.sh](update1024.sh) script.

- v1.0.22 to v1.0.23 - download and run the [update1023.sh](update1023.sh) script.

- v1.0.21 to v1.0.22 - download and run the [update1022.sh](update1022.sh) script.

- v1.0.20 to v1.0.21 - download and run the [update1021.sh](update1021.sh) script.

- v1.0.19 to v1.0.20 - download and run the [update1020.sh](update1020.sh) script.

- v1.0.18 to v1.0.19 - download and run the [update1019.sh](update1019.sh) script.

- v1.0.17 to v1.0.18 - download and run the [update1018.sh](update1018.sh) script.

- v1.0.16 to v1.0.17 - download and run the [update1017.sh](update1017.sh) script.

- v1.0.15 to v1.0.16 - download and run the [update1016.sh](update1016.sh) script.

- v1.0.14 to v1.0.15 - download and run the [update1015.sh](update1015.sh) script.

- v1.0.13 to v1.0.14 - download and run the [update1014.sh](update1014.sh) script.

- v1.0.12 to v1.0.13 - download and run the [update1013.sh](update1013.sh) script.

- v1.0.11 to v1.0.12 - download and run the [update1012.sh](update1012.sh) script.

- v1.0.10 to v1.0.11 - download and run the [update1011.sh](update1011.sh) script.

- v1.0.9 to v1.0.10 - download and run the [update1010.sh](update1010.sh) script.

- v1.0.8 to v1.0.9 - download and run the [update109.sh](update109.sh) script.

- v1.0.7 to v1.0.8 - download and run the [update108.sh](update108.sh) script.

- v1.0.6 to v1.0.7 - download and run the [update107.sh](update107.sh) script.

- v1.0.5 to v1.0.6 - download and run the [update106.sh](update106.sh) script.

- v1.0.4 to v1.0.5 - download and run the [update105.sh](update105.sh) script.

- v1.0.3 to v1.0.4 - download and run the [update104.sh](update104.sh) script.

- v1.0.2 to v1.0.3 - download and run the [update103.sh](update103.sh) script.

- v1.0.1 to v1.0.2 - download and run the [update102.sh](update102.sh) script.

- v1.0.0 to v1.0.1 - download and run the [update101.sh](update101.sh) script.

## v1.0.0-RC4 to v1.0.0

This guide will walk you through the steps to update your registry system. The process involves backing up your current setup, cloning the latest code, making database changes, and updating configuration files.
**This update guide is a work in progress, and some instructions might be generic or unclear, so please tune them for your specific situation.**

### Step 1: Backup Your Current Setup

1. Backup Web and Registry Directories:

```bash
cp -r /var/www /var/www_backup
cp -r /opt/registry /opt/registry_backup
```

2. Backup Database:

```bash
mysqldump -u your_username -p your_database_name > database_backup.sql
```

### Step 2: Clone the Latest Code

1. Clone the Repository:

```bash
git clone https://github.com/getnamingo/registry /opt/update
```

### Step 3a: Make Database Changes (from v1.0.0-RC4)

1. Access MySQL Terminal:

```bash
mysql -u your_username -p
```

2. Update `registrar` Table:

```sql
USE registry;

ALTER TABLE registrar 
CHANGE COLUMN `vat_number` `vatNumber` varchar(30) DEFAULT NULL,
ADD COLUMN `companyNumber` varchar(30) DEFAULT NULL BEFORE `vatNumber`;

UPDATE settings SET value = NULL WHERE name = 'launch_phases';
```

### Step 3b: Make Database Changes (from v1.0.0-RC5)

1. Access MySQL Terminal:

```bash
mysql -u your_username -p
```

2. Update `registrar` Table:

```sql
USE registry;

ALTER TABLE `domain_price`
ADD `registrar_id` int(10) unsigned NULL AFTER `tldid`;

ALTER TABLE `domain_price`
ADD UNIQUE `tldid_command_registrar_id` (`tldid`, `command`, `registrar_id`),
DROP INDEX `unique_record`;

ALTER TABLE `domain_restore_price`
ADD `registrar_id` int(10) unsigned NULL AFTER `tldid`;

ALTER TABLE `domain_restore_price`
ADD UNIQUE `tldid_registrar_id` (`tldid`, `registrar_id`),
DROP INDEX `tldid`;
```

**Warning: If you have already activated the database audit feature, you will need to update the respective audit table to reflect these changes as well.**

### Step 4: Update Configuration Files

1. Add `minimum_data` Setting in `config.php`/`.env` Files:
Open your configuration files and add the following setting:

```php
// In config.php
'minimum_data' => false, // or true based on your requirement

// In .env
MINIMUM_DATA=false // or true based on your requirement
```

2. Add `zone_mode` Setting in `config.php`/`.env` Files:

```php
// In config.php
'zone_mode' => 'nice', // or 'default' based on your requirement

// In .env
ZONE_MODE=nice // or default based on your requirement
```

3. Change records `whois_ipv4`/`whois_ipv6`/`epp_host_ipv6`/`das_ipv4`/`das_ipv6` in `config.php` Files for WHOIS/DAS/EPP components to match the new version.

### Step 5: Replace Old Files with New Files

1. Make sure to preserve the old `.env` and `config.php` files.

2. Replace Files in `/opt/registry` and `/var/www`:

```bash
cp -r /opt/update/* /opt/registry/
cp -r /opt/update/cp/* /var/www/
cp -r /opt/update/whois/* /var/www/
```

### Step 6: Delete Panel Cache and Update Composer

1. Delete All Folders in `/var/www/cp/cache`:

```bash
find /var/www/cp/cache/* -type d -exec rm -rf {} +
```

2. Run `composer update` in each component directory:

```bash
/opt/registry/epp
/opt/registry/das
/opt/registry/rdap
/opt/registry/whois/port43
/var/www/cp
/var/www/whois
```

### Step 7: Restart Services

```bash
systemctl restart caddy
systemctl restart epp
systemctl restart whois
systemctl restart rdap
systemctl restart das
```