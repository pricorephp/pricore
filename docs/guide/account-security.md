---
description: Protect your Pricore account with two-factor authentication or passkeys, and get back in when you're locked out.
---

# Account security

These settings belong to your own account and are found under **Settings**, in the menu behind your name.

## Two-factor authentication

With two-factor authentication on, signing in with your password also asks for a code from an authenticator app.

1. Go to **Settings** > **Two-Factor Auth** and click **Enable 2FA**. Pricore asks for your password first.
2. Scan the QR code with an authenticator app, or enter the key by hand.
3. Enter the code the app shows.
4. Save the recovery codes in your password manager. Each one works once, for when you don't have the app.

**Disable 2FA** on the same page turns it off again.

## Passkeys

A passkey signs you in with your fingerprint, face or device PIN. It replaces both the password and the two-factor code, because your device has already checked that it's you.

Go to **Settings** > **Passkeys**, click **Add Passkey** and name it after the device or password manager that stores it. The page shows when each passkey was last used.

A passkey only works on the domain it was created on. When a self-hosted Pricore moves to another domain, everyone has to add new ones. Browsers only offer passkeys over HTTPS or on `localhost`.

## Access to your account

- **Settings** > **Access Tokens** lists your personal tokens. Revoke tokens you no longer use.
- **Settings** > **Connected Apps** lists the AI clients you signed in to the [MCP server](/guide/mcp).
- **Settings** > **Git Providers** holds the credentials Pricore uses for the repositories you added. Removing one stops their syncs.

## Locked out

**Forgot your password:** use the link on the sign-in page. It needs working [mail](/getting-started/configuration#mail).

**Lost your authenticator app:** use a recovery code. Without one, someone with access to the server can turn off two-factor authentication for your account:

```bash
php artisan tinker --execute="App\Models\User::firstWhere('email', 'you@example.com')->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();"
```

Sign in with your password afterwards and set it up again.
