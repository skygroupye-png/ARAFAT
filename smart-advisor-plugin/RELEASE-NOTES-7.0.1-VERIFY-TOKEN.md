# Smart Advisor 7.0.1 — Verify Token Settings Management

- Migrates the existing `SA_META_WA_VERIFY_TOKEN` constant into the encrypted `sa_whatsapp_meta_secrets` option on first use.
- Uses the encrypted database value as the sole Verify Token source after migration; other Meta credentials retain their existing `wp-config.php` precedence.
- Allows administrators to rotate or clear Verify Token from Smart Advisor settings even while the legacy constant remains in `wp-config.php`.
- Preserves the legacy constant as a temporary runtime fallback only if encryption/migration cannot complete, avoiding an immediate webhook outage.
- Adds reveal/hide, cryptographically secure 32-byte token generation, and copy controls. Saved secrets are never prefilled into HTML.
- Clearing the settings-managed Verify Token does not silently reactivate the old constant.
- Keeps the existing webhook URL, GET challenge behavior, POST signature verification, Access Token, App Secret, Graph API version, and AutoMate integration unchanged.
