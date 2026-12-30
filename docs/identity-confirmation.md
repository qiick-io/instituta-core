# Confirm your identity

Instituta asks you to confirm your identity when you open **Settings → Security** or **Settings → Sessions**, when you download your personal data, and for sensitive actions. These include changing your email address or password, managing passkeys and your authenticator app, deleting your account, creating or revoking an API key, changing users, groups, roles and permissions, approving or revoking a connected app, changing the instance security settings, adding, editing or removing a Git connection, changing the connection a source reads with, removing the second reviewer from a publishing rule, and raising the trust of a source, moving it or letting it read personal data.

Creating a client export, erasing a client, deleting a source and updating instance mail settings require confirmation for that action. Erasing a client also asks you to type its name. Downloading a client export requires a confirmation from the last five minutes.

Confirming the decisions or changes your agent prepared asks once for the whole list. A password alone is not enough, also for invitations and roles, which accept it on their own pages.

You can confirm a pending action from another browser signed in to the same account, and each browser verifies your identity on its own.

Adding a private repository asks once: confirming the first check of its token also covers the rest of that flow.

Confirming **Enable** or **Replace authenticator app** covers the QR code, setup key and submitting the new app's code in the same browser session for five minutes. If a replacement expires, start it again. The current authenticator keeps working until you verify its replacement. Once verified, the old authenticator and recovery codes stop working. Instituta signs out your other browsers, disconnects connected apps, ends existing phone push subscriptions, and sends a security notice. The browser where you verified the replacement stays signed in. Save the new recovery codes from **Settings → Security**. Showing or regenerating recovery codes asks for confirmation.

A confirmation for the Security and Sessions pages can be reused for five minutes. For other sensitive actions, you confirm when you submit, and the confirmation applies to what you submitted. Your form stays open while you confirm.

Bulk group actions validate the selection format before requesting confirmation. The selection sends each group's public UUID. The instance super-admin group cannot be selected.

## Which method you can use

When more than one method is eligible, the same dialog lists them as radio cards and preselects the first method the server returned. Choosing password or password with authenticator reveals those fields inline without moving focus off the radio group. A sole method is named in the dialog. **Continue** runs the selected method. Cancel stays available while a confirmation is pending.

Some actions accept fewer methods:

| Action | Account with only a password | Account with a passkey or an authenticator app |
| --- | --- | --- |
| Change your email or password, delete your account | Password | Passkey, or password and authenticator code together |
| Raise a source to **Background**, move it, allow personal data, apply such a request from an agent | Password | Passkey, or password and authenticator code together |
| Raise a source to **Rules to follow**, or apply an agent's request for it | Not available: set up a passkey or an authenticator app first | Passkey, or password and authenticator code together |
| Remove a passkey, turn off the authenticator app, show or replace recovery codes | Not applicable | Passkey, or password and authenticator code together |
| Approve an app, revoke another person's app or browser sessions, confirm decisions or changes prepared by your agent | Not available: set up a passkey or an authenticator app first. The confirmation dialog says so and links to **Settings → Security**. | Passkey, or password and authenticator code together |
| Everything else in the list above | Password | Passkey, authenticator code or password |

You cannot remove your only passkey while the account has no password. Add another passkey or set a password first.

Deleting your account also asks you to type your account name. Raising a source to **Rules to follow** still asks you to type the source name.

An API key or a connected app can never confirm. Sensitive changes need a person signed in with a browser.

## Replace a lost passkey

Open **Settings → Security** and choose **Replace a lost passkey**, or open **Account recovery** from the confirmation dialog. A saved recovery code confirms the registration of one replacement passkey. Each code works once and Instituta adds a new code to your list afterwards.

Accounts that only use passkeys also have recovery codes. Open **Settings → Security** to view and save them.

## After signing in with a recovery code

If you sign in with a recovery code, Instituta opens **Account recovery**. Set up an authenticator app again or add a passkey there. Until you do, sensitive pages and actions stay unavailable. When you finish, Instituta shows a new set of recovery codes, the old codes stop working, and your connected apps are disconnected. Save the new codes.

## Notices and sign-out

Instituta emails you when your email address or a confirmation method changes. The notice for a new email address goes to the previous address. A changed email is unverified, whether you or an administrator changed it: Instituta sends a verification link to the new address. After five failed confirmations in a row, Instituta signs that browser out and emails you.
