---
title: Login & authentication
---

# Login & authentication

The login screen ([`/login`](/)) is the entry point to every BraDypUS
application hosted on an instance. Pick an application from the **Application**
dropdown, then sign in with email + password, or with a configured SSO
provider.

![Login form with email and password fields, and the Forgot password? / Create account links below the Login button](/images/v5/usage/login-auth-links.png)

## Single sign-on

If an administrator has configured Google or ORCID for the selected
application, a matching button appears below the login form. With Google,
signing in the first time links that identity to your existing BraDypUS
account automatically, by matching your email address.

ORCID doesn't share an email address, so there's nothing to auto-match on —
and the same screen also covers a genuinely new user on either provider. If
no account is found, you're offered a choice instead of a dead end:

![No BraDypUS account is linked to this identity yet, with two options: sign in with your password to link this account, or create a new account with this identity](/images/v5/usage/oauth-no-account.png)

- **Sign in with your password to link this account** — if you already have a
  BraDypUS account, entering its password once links this identity to it. All
  future sign-ins can then use either method.
- **Create a new account with this identity** — only shown when
  self-registration is enabled for this application (see
  [Self-registration](#self-registration) below); creates a new account from
  just an email, at the same **Pending** privilege level, awaiting admin
  approval.

## Is email sending required?

No. An account's **email address** is always required — it is the login name and
must be unique — but the **sending of emails** is an optional, instance-wide service
(Resend, configured with environment variables, see
[Deploy → environment variables](/guide/deploy/)). Without it:

| Still works | Not available |
|---|---|
| Sign in with email and password | **Forgot password?** (the link is hidden) |
| Sign in with SSO (Google, GitHub, ORCID…) and linking an identity to an existing account | **Create account**, including the "create a new account" choice after an SSO sign-in; the *Allow self-registration* setting cannot be turned on |
| Users created, edited and given a new password by an administrator | Any notification email to the user or to the administrators |

With no email service, a user who forgets the password asks an administrator, who
sets a new one from **Users**. Nothing sends credentials to a new user either: the
administrator tells them the password.

## Forgot password <Badge type="tip" text="v5.6.0" />

The link in the email points to the server's own name, or to one of the application's
[CORS origins](../deploy/#cross-origin-access-cors): an interface hosted elsewhere must be listed there.

The **Forgot password?** link only appears when the instance has email
sending configured (see [Deploy → environment variables](/guide/deploy/)) —
on an installation that hasn't set this up, the link is hidden rather than
leading to a broken form.

![Reset your password panel with an email field and Send reset link button](/images/v5/usage/forgot-password-form.png)

1. Click **Forgot password?**, enter your email, and click **Send reset link**.
2. You always see the same confirmation message, whether or not that email
   matches an account — this is deliberate, so the form can't be used to
   check which addresses are registered.
3. If it matches, an email arrives with a reset link, valid for **one hour**
   and usable only once.
4. Opening the link takes you to a page to choose a new password:

![Choose a new password page with two password fields and a Reset password button](/images/v5/usage/reset-password-page.png)

Successfully resetting your password also lifts any temporary lock from too
many failed login attempts (see [below](#too-many-failed-attempts)) — proving
you own the account this way is just as good as a correct password.

## Self-registration <Badge type="tip" text="v5.6.0" />

The **Create account** link, like **Forgot password?**, only appears when
email sending is configured — and additionally only when an administrator has
turned it on for that specific application (**Config → App settings → Allow
self-registration**, off by default; see
[App settings → Access](/guide/setup/main-app-config#access)).

![Create account form with name, email, password and confirm password fields](/images/v5/usage/register-form.png)

Filling in the form creates an account immediately, but with the **Pending**
privilege level (see [Users & privileges](/guide/setup/users#privilege-levels))
— it has no access to anything until an administrator reviews it and raises
the privilege. Both you and every admin get a confirmation email.

## Session cookie (files in the browser) <Badge type="tip" text="v5.30.0" />

A browser cannot attach an `Authorization` header to an `<img>`, a link or a PDF viewer, so signing in
also sets a **session cookie** (`bdus_s_{app}`: `HttpOnly`, `Secure` on HTTPS, `SameSite=Lax` unless the application lists other origins). The server
accepts it **only for reading a file** (`GET /{app}/api/file/{uuid}`) and for nothing else: every other
request, and every request that changes anything, still needs the `Authorization` header, which another
website cannot make your browser send. The cookie carries the same signed token, so it ends when the token
expires, when you sign out, when your password changes and when an administrator revokes your sessions.

API keys and the MCP endpoint keep using the header; the cookie is for people in a browser.

If the front-end is served from **another site** than the API (a separate domain), set
add that site to the application's [CORS origins](../deploy/#cross-origin-access-cors) (never `*`): over
**HTTPS** the cookie is then sent cross-site as `SameSite=None` (on plain HTTP it stays `Lax`).
See the [deploy guide](../deploy/#cross-origin-access-cors).

After a Google or ORCID sign-in the browser is sent back only to the host that serves the API or to one of
the application's [CORS origins](../deploy/#cross-origin-access-cors): a front-end on another address must be
listed there.

## Too many failed attempts <Badge type="tip" text="v5.5.0" />

After 5 consecutive failed login attempts, an account is locked for 15
minutes — the login form shows a message instead of attempting the password
check. This is per-account, not per-IP, and resets on the next successful
login (or password reset). It's a second line of defense in addition to any
rate-limiting configured on your reverse proxy.

Failed logins are also counted **per client address**: after 30 failures in 15
minutes from the same address, further login attempts get HTTP `429`
(`too_many_requests`, with a `Retry-After` header) until the window ends. Behind a
reverse proxy outside the Compose files' private ranges, set
`BRADYPUS_TRUSTED_PROXIES` (see the [deploy guide](../deploy/#environment-variables));
otherwise every visitor shares the proxy's address and counts towards the same limit.
