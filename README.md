# FinanceFlow Invoice Manager

Invoice capture, private original attachments, editable transactions, filtered CSV, and optional one-way Google sync. Requires WordPress 6.4+, PHP 8.1+, Fileinfo, and MySQL or MariaDB with InnoDB and named-lock support. PHP Sodium or OpenSSL with AES-256-GCM is required for encrypted database credentials and Google OAuth refresh tokens. Previously saved Sodium credentials still require Sodium. Use HTTPS in production.

## Install and use

1. In WordPress, open **Plugins → Add New → Upload Plugin**, upload the release ZIP, and activate.
2. Administrators can open **FinanceFlow → Upload invoice** or publish a private intake page with `[financeflow_invoice_upload]`. The shortcode enforces authorization regardless of page visibility. Exclude the page from public or shared-user caching so each session gets its own REST nonce.
3. Assign **Invoice Staff** to submitters who should view only their own active records. Administrators have all FinanceFlow capabilities. A role manager can grant `ff_submit`, `ff_view`, `ff_manage`, `ff_export`, and `ff_integrations` independently. Without manage access, exports are limited to the user's own active records.
4. Upload the dummy PDF or PNG. Open the transaction, compare its original, and fill or correct the fields. There is no approval step. Missing amounts remain blank. The register assumes up to two decimal places for money, four for line-item unit prices/quantities, and six for the manual exchange rate.
5. Use the register filters and **Export filtered CSV**. Use **Export all CSV** to include every record your role can export. CSV includes an original-file link and a record-state column.

Originals are stored in private database chunks, never in the public media uploads directory. Size storage and backups accordingly. PHP's upload/post limits must exceed the chosen upload size. By default deactivation and uninstall preserve financial data. The opt-in uninstall checkbox removes local FinanceFlow tables and options. Trash preserves originals. Permanent deletion removes the local record and attachment. Google copies are preserved and may be deleted separately through Google's own access controls.

## AI configuration

Open **FinanceFlow → Settings → AI & uploads**. Choose Gemini, OpenAI, or OpenRouter, add the API key, and use **Save and test connection**, then select a model from the refreshed list. A manually entered model requires you to confirm its documented file capabilities if it is not in the catalog. The connection test checks the account/catalog, not a paid invoice inference.

- Gemini uses inline PDF or image inputs and structured JSON. The model list is a conservative filter of documented model families. Provider quotas and billing are account-specific.
- OpenAI uses Responses with PDF or image inputs and a strict JSON schema. Your ChatGPT subscription is separate from API usage.
- OpenRouter uses an exact selected model, with provider fallback disabled. PDF requires native file support. Free-only mode is limited to image extraction with a currently zero-priced OpenRouter `:free` listing. Catalog availability and rate limits may change. Free-only mode does not run PDF parsing, and it excludes custom model IDs without verified pricing. Other modes require the metered checkbox.
- Use the original record's **Re-extract** button after correcting setup or switching providers. Manually entered or changed fields stay protected. Re-extraction does not create a new transaction. A cloud provider receives the invoice bytes, so use providers/account settings approved for those documents.

Optional environment variables or `wp-config.php` constants are `FINANCEFLOW_GEMINI`, `FINANCEFLOW_OPENAI`, `FINANCEFLOW_OPENROUTER`, and `FINANCEFLOW_GOOGLE_CLIENT` (OAuth client secret). Values entered in the UI are encrypted with the site's WordPress authentication salt as external key material. Changing salts invalidates saved secrets; re-enter keys and reconnect Google afterward. Restrict administrator access to the settings page.

## Google Drive and Sheets

1. In a Google Cloud project, enable **Google Drive API** and **Google Sheets API**. Configure the OAuth consent screen and create a **Web application** OAuth client. Register the exact redirect URL displayed in the settings. Add your account as a test user if the Google app is in testing. Google may expire refresh tokens for an external app in Testing; use the appropriate published or internal configuration for ongoing use.
2. Enter the client ID and secret, then use **Save and connect Google**. Confirm consent for `drive.file`. The plugin does not request mailbox access.
3. Click **Create dedicated destinations** to create and verify a private Drive folder and a spreadsheet. To use an existing destination, enable **Google Picker API** in the same project, use a browser API key restricted to the WordPress site's origin and Google Picker API, and enter its project number and key. Set the OAuth client's authorized JavaScript origin to your site's origin. Save, then use **Choose Drive folder** and **Choose spreadsheet**. If the destination was already granted to this OAuth app, entering its ID also works.
4. Use an empty tab or the FinanceFlow layout shown in the sample CSV; avoid inserting data above its header. Set the tab name and test access, then enable automatic sync. The Picker receives a short-lived, per-file Google token for its interactive chooser. The refresh token and AI credentials stay server-side.
5. Files organize into `YYYY-MM/YYYY-MM-DD` using the invoice date if present when the file ID is reserved and the Dhaka upload date otherwise. The register links to the existing Drive file without changing sharing permissions. Sync looks up the row by reference, so row reordering does not require reconfiguration. WordPress edits overwrite the synced row. Avoid simultaneous editing, sorting, or inserting rows in the mirror during a sync run.
6. Use **Retry Google sync** on an existing record to queue it, including records created before sync was enabled. Changing the Google destinations does not move originals already linked to the old folder. Keep stable destinations for an established register. Check that the intended Google users can access both the spreadsheet and the invoice folder.

## Queue and diagnostics

A one-minute WP-Cron event handles one eligible sync and one eligible extraction per run. Initial Google sync can write a basic row before extraction; extraction queues a follow-up sync with the fields. Jobs are serialized using a database named lock. Failed network requests and rate limits get bounded retries. Check the transaction's status and error message before retrying manually.

On a low-traffic production site, disable page-load cron by defining `DISABLE_WP_CRON` as true and run the following every minute as the web site's operating-system user. Use the actual path to the WP-CLI binary and WordPress installation:

```cron
* * * * * /usr/local/bin/wp --path=/path/to/wordpress cron event run --due-now
```

If a model returns malformed or unsupported fields, its extraction fails without deleting the upload. If a Sheets write times out, the retry searches for the reference first. An invoice's Drive ID is reserved before upload, allowing retries to recover the same file. Do not run queue workers from separate databases against the same spreadsheet.

## Examples

`examples/` contains a sample CSV layout, a synthetic PDF, a synthetic PNG, and a mock AI response. No example contains real financial or company information.
