<!-- docs/features/authentication.md -->


## Generalities

Teampass manages users to get them allowed to access items. Each user has an account composed of credentials (login/password).

The authentication step is manage localy in Teampass (by default) or through an AD (through a connection to a remote LDAP server).
In both cases, when a user wants to log into Teampass, the credentials provided are checked compared to the ones in the system.

Keep in mind that the user's password is used also as a key to decrypt his private key. This one is used to uncrypt all data in Teampass related to items.

## LDAP authentication


### Way it works

When LDAP server is set up in Teampass, the authentication of a user credentials is performed on the remote AD server. if the answer is positive then the user is logged in the tool and if not, a warning message is provided.

It has been decided to have a semi-automatic synchronization between the users annuary in Teampass and in the AD remote server. Indeed an administrator must validated what users from the AD remote server will be created inside Teampass. No automatic synchronization is available.
That said, Teampass will offer the possibility to select what users from the AD remote server will be added in Teampass. Once done, the user will be identified as an AD user and his authentication will always be performed versus the AD remote server.

This strategy permits to keep control on users that can access your sensitive items stored in Teampass. It laso permit to have local users in parallel. That means that those users are not synchronized with the AD remote server.

### Setting up

Teampass manages connections to `Active Directory` and `OpenLDAP` servers.

LDAP in Teampass is handled through [LDAPRecord](https://ldaprecord.com/) library.
It could be usefull to open its [documentation](https://ldaprecord.com/docs/core/v2/configuration) page while performing the setup in Teampass.

#### Configure your LDAP connection

Expected connection configuration keys are :

* __[Hosts](https://ldaprecord.com/docs/core/v2/configuration#hosts)__ - The hosts option is an array of IP addresses or host names located on your network that serve an LDAP directory (seprated by a comma). You insert as many servers or as little as you would like depending on your forest (with the minimum of one of course). 
* __[Base Distinguished Name](https://ldaprecord.com/docs/core/v2/configuration#base-distinguished-name)__ - The root distinguished name (DN) to use when running queries against the directory server. *Examples: o=example,c=com ; cn=users,dc=ad,dc=example,dc=com*
* __[username & password](https://ldaprecord.com/docs/core/v2/configuration#username--password)__ - The distinguished name of the user that the application will use when connecting to the directory server, and his password. *Examples: cn=administrator,cn=users,dc=ad,dc=example,dc=com ; cn=user,dc=domain,dc=name*. The bind password is stored encrypted with the instance key and is never sent back to the page: once saved, its field stays empty and shows *Leave empty to keep the existing value*. Leave it empty to keep the stored password, or type a new one to replace it; a blank field never erases it. The password is saved exactly as typed, including `&`, `'`, `"`, `<` and `>`.
* __[Port](https://ldaprecord.com/docs/core/v2/configuration#port)__ - The port option is used for authenticating and binding to your LDAP server. The default ports are already used for non SSL and SSL connections (389 and 636). Only insert a port if your LDAP server uses a unique port. 

Those keys are mandatory as expected in order to open the connection to the AD remote servers.

#### Configure the users attributes

Depending of the AD type and your users annuary configuration, the next keys need to be set up to fit your specific needs.

* __User Distinguished Name__ - The attribute label for the user Distinguished Name (DN) in the AD.
* __User name attribute__ - The attribute field to use when loading the username. The default value in case of an `Active Directory` should be defined as `samaccountname`. In case of `OpenLDAP`, it should be `uid`.
* __Additional User DN__ - This value is used in addition to the base DN when searching and loading users. If no value is supplied, the subtree search will start from the base DN. **Enter only the part below the base DN**: Teampass appends the base DN itself. With a base DN of `DC=example,DC=com`, the value is `OU=Users`, never `OU=Users,DC=example,DC=com` — the latter makes the search target `OU=Users,DC=example,DC=com,DC=example,DC=com`, which does not exist, and the LDAP user list comes back empty.
* __User Object Filter__ - The filter to use when searching user objects. It expects an **LDAP filter between parentheses**, not an attribute name. Several filters can be given, separated by a comma, and are combined with a logical AND. *Examples: `(&(objectCategory=person)(objectClass=user))` for Active Directory, `(objectClass=inetOrgPerson)` for OpenLDAP, `(objectCategory=Person),(sAMAccountName=*)` for two filters.*
* __LDAP group object filter__ - The filter to use when searching group objects.
* __LDAP GUID attribute__ - Provides the GUID attribute used in your directory. Only used when option (1) is enabled.
* __Restrict login to LDAP group (DN)__ - Full distinguished name of the LDAP group whose members are allowed to log in. Leave empty for no restriction. See [Login restriction by group membership](#login-restriction-by-group-membership) for details.

#### Configure special Teampass characteritics

* __Local and LDAP users__ - If LDAP authentication is enabled, only users synchronized with AD remote server will be allowed to log in Teampass. Locally managed users will by default be rejected. With this option enabled, both kind of users can be allowed to log in Teampass.
* __AD user roles mapped with their AD groups (1)__ - When enabled, Administrator will be able to map existing AD Groups with local Teampass roles. By doing so, any AD user belonging with one of this AD group will automatically be promoted to the mapped Teampass role.
* __Hide forgot password link on Home page__ - If LDAP authentication is enabled, you should disable forgot password feature but it can be enabled for locally managed users.
* __AD user to get created automatically__ - Valid AD user will have an account automatically created in Teampass and his AD groups mapped with corresponding Teampass roles.


### Check the configuration and test a real login

The LDAP page carries two tools. Both are read-only: no account is created, no role is granted.

#### Configuration check

The **Configuration check** panel audits the saved settings and lists what it finds, with a
one-click **Apply this value** button whenever the correct value can be derived. It is refreshed
when the page opens and after every field is saved.

It reports three kinds of finding:

| Kind | Meaning |
|---|---|
| Error | The value is invalid. Something is broken right now — an attribute name in the user object filter, a base DN repeated in the additional user DN, SSL and TLS both enabled, an unsupported LDAP type. |
| Warning | The value is accepted but almost certainly not what was meant — an unconfigured user name attribute, a port that does not match the transport, LDAP mode left off. |
| Information | The value is correct and explains a behaviour often reported as a bug — automatic user creation disabled, logins restricted to a group. |

> **Note** — *User Object Filter* and *Additional User DN* are **not** read by the login. They scope
> the administration **Users › LDAP** list and the AD status column. A wrong value there leaves
> authentication working while the user list comes back empty, so the check is the only place that
> tells you about it.

#### Test current configuration

The **Test current configuration** action replays the real login, step by step, with the code the
login page itself runs. It reports every step, on success as well as on failure:

| Step | What it proves |
|---|---|
| Configuration | No blocking finding in the configuration check |
| Connection and service account bind | The host, the port, the transport and the service account credentials |
| User search in the directory | The user name attribute finds the entry; the resolved entry DN is shown |
| Directory account enabled | Active Directory only |
| Password verification | The bind as the user, with the identity it was performed with |
| Account expiration | `shadowExpire` / `accountExpires` |
| Login group restriction | *Restrict login to LDAP group (DN)*, when configured |
| TeamPass account | The account exists and is enabled, or will be created at the first login |
| Directory groups and role mapping | How many directory groups the user has, and how many map to a Teampass role |

The last two steps are the ones a directory test alone cannot answer, and they are the usual cause
of *"the directory accepts my password but Teampass refuses my login"*: no Teampass account with
automatic creation disabled, a disabled account, a deleted homonym, or a login that succeeds and
grants no folder because no directory group is mapped to a role.


### Login restriction by group membership

By default, any valid LDAP user can log into Teampass (subject to the *Local and LDAP users* setting). The **Restrict login to LDAP group (DN)** option lets you further narrow access to members of a single specific group.

#### How it works

When a DN is configured, Teampass performs an additional check **after** credential validation: it fetches the group entry directly by its full DN and verifies that the authenticating user is listed as a member. Users who are not members are denied login — and no local account is created for them.

The group entry is retrieved with an LDAP `scope=base` read, which means **the group can be located anywhere in the directory tree**, including outside the users base DN. This is particularly useful in environments where groups and users are stored under different subtrees.

All standard membership attribute types are supported:

| Attribute | Object class |
|-----------|-------------|
| `uniqueMember` | `groupOfUniqueNames` |
| `member` | `groupOfNames` |
| `memberUid` | `posixGroup` |

#### Configuration

In the admin panel, navigate to **Settings › LDAP** and fill in the **Restrict login to LDAP group (DN)** field with the full DN of the group:

```
cn=xa_passman,ou=group,ou=rgy_res,o=desy,c=de
```

Leave the field empty to disable the restriction.

> **Note** — This setting applies to both `OpenLDAP` and `Active Directory` connection types.

#### Error handling

| Situation | Behaviour |
|-----------|-----------|
| User not in the group | Login denied with message *"Access denied: your account is not in the required LDAP group."* |
| Group DN not found (typo) | Login denied; a warning is written to the server error log |
| Field left empty | No restriction applied — existing behaviour unchanged |

---

## Multi Factor Authentication (MFA)

> User authentication can be completed with an MFA protocol. Currently, `Google Authentication` and `DUO Security` can be enabled for users.

### Setting up

As an Administrator, select the `Settings \ MFA` option in the left menu.

![Settings tasks options](../_media/tp3_auth_mfa_1.png)

### Generalities

Once a method is enabled, three settings determine who must use a second factor.

👉 **Require MFA for administrators** applies to all administrators, independently of the role filter and the individual MFA switch.

When you change the MFA settings, TeamPass checks whether **your own administrator account** would need to set up an authenticator at the next sign-in. This check also applies to the control centre and to undoing a change. An active authenticator or a sign-in passkey for this site lets you continue if that method is enabled.

If you depend on Duo, TeamPass checks that the host and both keys are configured. Only Duo can verify your enrollment. Before saving, confirm that you can use Duo with these settings. This also applies when you replace the Duo host or either key.

If you depend on first-time authenticator setup, save a valid email address on your account and configure outgoing mail first. In **Emails**, send a test message and verify receipt before confirming the change. TeamPass checks the configuration, but cannot guarantee delivery. Check the other administrators’ access separately.

![Settings tasks options](../_media/tp3_auth_mfa_2.png)

👉 For other users, you can turn off the requirement on the **Users** page with the **MFA enabled** switch.

![Settings tasks options](../_media/tp3_auth_mfa_4.png)

If disabled for a user, a red fingerprint symbol is shown in the users list.

![Settings tasks options](../_media/tp3_auth_mfa_3.png)

👉 The option `MFA is requested for users in Roles` limits MFA to the users holding at least one of the selected roles. Leave it empty to require MFA from every user. Both kinds of roles count: the roles assigned in the user form and the roles inherited from AD groups through the [LDAP group mapping](roles.md#ldap-group-mapping), which are refreshed at each login.

### Passkeys

A passkey — fingerprint, face, PIN or security key — can also confirm a sign-in, and even replace the password. It works differently from the methods above:

- **It is never imposed.** Enabling it asks nothing of the accounts that have no passkey; an account is asked for one only after its owner registered it from their profile.
- **There is no enrolment during sign-in**, and therefore no temporary code by e-mail.
- **Passwordless sign-in** (*Settings → MFA → Passkeys*) is reserved for local accounts: signing in without the directory password would bypass a directory that may have disabled the account.

See [Passkeys](passkeys.md#signing-in-to-teampass-with-a-passkey) for the settings, what a passwordless passkey holds and how to revoke one.

### Google Authenticator enrollment

When you first choose **Google Authenticator**, follow these steps to link a compatible app such as Google Authenticator, FreeOTP or Authy.

1. Sign in with your usual credentials. If the authenticator app is the only method, TeamPass queues a **temporary code** by email. If several methods are available, choose the app and select **Email me the setup code**. Choosing another method sends nothing.
2. Enter the **temporary code** from the email. If you already requested a code, you can resume with that code or request a new one.
3. Scan the **QR code** displayed by TeamPass with your authenticator app.
4. Enter the **6-digit code** from the app to complete enrollment and sign in.

> **Anti-lockout** — the account is marked as fully enrolled **only after the first valid 6-digit code has been verified**, not as soon as the QR code is shown. As long as enrollment is not finished, a new QR code can still be issued (login-page link or administrator). A failed or missed scan can therefore never leave a user enrolled without a working authenticator.

### QR code generation (offline)

The QR code is built from the standard `otpauth://` provisioning URI and **rendered entirely in the user's browser**. Teampass does **not** contact any external service (such as `api.qrserver.com` or the discontinued `chart.googleapis.com`) to draw it.

👉 This means the QR code works on **on-premise and air-gapped servers with no outbound internet access**. Nothing has to be configured for this — it is the default behaviour.

If the user prefers manual entry, the same secret can be typed into the authenticator app instead of scanning.

### Resetting a user's Google Authenticator code

If a user changes phone or loses their authenticator, a new code can be issued. Who is allowed to do this is controlled by the **User can reset his 2FA code** option (`Settings → MFA`):

| `User can reset his 2FA code` | Behaviour |
|---|---|
| **Enabled** | The user can request a new code themselves, using the dedicated link on the login page. |
| **Disabled** (default) | The user **cannot** reset their own code. They see the message *"Your administrator has disabled self-reset of the 2FA code. Please ask them to send you a new code."* and must contact an administrator. |

**Administrator reset** — On the **Users** page, select the user and request a new Google Authenticator code by email. This action is available even when self-reset is disabled. If TeamPass cannot queue the email, the existing authenticator stays unchanged. Once the new code is queued, the user needs it to link the new app, starting at step 2 above.

### Troubleshooting

| Symptom | Cause / resolution |
|---|---|
| The email is queued but has not arrived | Check the recipient address, spam folder, background tasks and mail settings. Send a test message before requesting a replacement code. |
| The QR code does not appear | Check that the temporary code was accepted and the page finished loading. The QR code is generated locally. If you missed the scan, request a new temporary code to display a new QR code. |
| *"Your administrator has disabled self-reset of the 2FA code…"* | The **User can reset his 2FA code** option is disabled. Ask an administrator to send a new code, or enable the option in `Settings → MFA`. |
| A user is enrolled but has no working code | An administrator must reset the user's code from the `Users` page (see above). |


## Oauth2

Users can authenticate through Microsoft Entra ID or through any OpenID Connect provider (authentik, Keycloak…). When self-registration is enabled, the account of a user who signs in for the first time is created in TeamPass.

The `Client Secret` of the `OAuth` page is stored encrypted with the instance key and is never sent back to the page: once saved, its field stays empty and shows *Leave empty to keep the existing value*. Leave it empty to keep the stored secret, or type a new one to replace it. A secret saved before 3.2.5 is encrypted by the upgrade.

👉 Notice that if the user belongs to groups in the identity provider and that roles with the same names exist in TeamPass, then the account is automatically associated to the matching roles when it is created (based upon their names). With Entra, nested groups count; directory roles (*Global Administrator*…) do not. The groups listed in `Allowed groups for self-registration` are left out of this matching.

### Synchronize the roles at each sign-in

By default, the groups are only read when the account is created: a user who later joins or leaves
a group keeps the same roles. Enable **`Synchronize the roles with the groups at each SSO
sign-in`** on the `OAuth` page to apply the group changes at every OAuth2 sign-in, with Entra and
with any OpenID Connect provider:

* a role named after one of the user's groups is added;
* a synchronized role whose group the user left is removed;
* roles assigned manually, and roles coming from LDAP groups, are never changed.

Changes are written to the `Logs` page. They apply at the **next sign-in**: a session already open,
and an API or browser extension token, keep working until the user signs in through the provider
again. To cut an access at once, disable the account in TeamPass.

> ⚠️ **Before enabling it:**
>
> * **Review the existing accounts.** The roles given when an account was created before this option
>   was enabled are stored as manual roles, so they are never removed. In the list of the `Users`
>   page, a synchronized role is in italics with a directory icon; a role without it is manual.
>   Remove the manual roles that must follow the groups. The roles selected when importing a user
>   from *OAuth2 synchronization* are manual too.
> * **Check that the provider sends the groups.** Keycloak leaves the `groups` claim out when the
>   user has no group, so TeamPass reads a missing claim as *no group*. If the mapper is removed or
>   misconfigured, users lose all their synchronized roles at their next sign-in. With Entra, when
>   the group names cannot be read (`Group.Read.All` missing), no role is removed.
> * **Make sure users cannot create or rename groups at the provider.** Roles are matched by name:
>   whoever can create a group named after a TeamPass role obtains that role. Entra lets users
>   create Microsoft 365 groups by default.

`Self-registered user belongs to role` only applies when the account is created. The groups listed
in `Allowed groups for self-registration` never grant a role, and leaving one of them does not
block an existing account: restrict the application at the provider for that.

Disabling the option removes the synchronized roles at each user's next OAuth2 sign-in. Changing the
authentication type of an account to local or LDAP removes them at once.

### Accounts are bound to their identity at the provider

TeamPass finds the account of an SSO user through its login (the part before `@` of the Entra
UPN, or of the [username claim](#username-claim-and-allowed-e-mail-domains) of an OpenID Connect
provider: `preferred_username` or `email`). It then checks that the account belongs to the identity the
provider asserted: the Entra **object id**, or the `iss` + `sub` pair of an OpenID Connect
provider. Somebody who holds the same username at the provider is refused.

* **New account**: an account created at its first SSO sign-in is bound when it is created.
* **Existing OAuth2 account** (created before this check existed, or imported from
  *Users* → *OAuth2 synchronization*): bound at its next successful sign-in, MFA included.
* **Existing local or LDAP account with the same login**: converted to OAuth2 and bound only when
  `Link existing accounts at their first SSO sign-in` is enabled on the `OAuth` page. The upgrade
  enables it on installations configured for Microsoft Entra ID, which converted those accounts
  until now, and disables it everywhere else. Leave it disabled when users can choose their
  username at the provider. With Entra, one account can also be converted from
  *Users* → *OAuth2 synchronization*. While LDAP authentication is enabled, an LDAP account is
  checked against the directory first and cannot be converted.

SSO never signs in to the built-in `admin` account or to the internal accounts (`TP`, `OTV`, `SSH`,
`API`). Logins are compared without regard to case or accents, so a provider user named
`Admin@contoso.com` or `api@contoso.com` locates one of them: the sign-in is refused with *User is
not allowed to authenticate with Teampass application* and logged in the failed authentications.

A refused sign-in shows one of these messages, also written to the failed authentications of the
`Logs` page:

| Message | Cause | What to do |
|---|---|---|
| *This TeamPass account is linked to another identity…* | The user was deleted and re-created at the provider, the provider or tenant changed, or another person holds the login | If it is the same person, release the link (below) |
| *Your identity at the identity provider is already linked to another TeamPass account…* | The username changed at the provider (UPN renamed). The log entry names the account holding the identity | Rename that account's login on the `Users` page |
| *A TeamPass account with this login already exists and does not use single sign-on…* | Linking existing accounts is disabled | Enable the setting, or convert the account |
| *The identity provider returned no usable identifier…* | No object id / `sub` in the provider answer | Check the provider configuration |
| *…The domain of the e-mail address is not allowed.* | Generic provider: the address is outside `Allowed e-mail domains` (a personal Gmail account, for instance) | Expected for accounts outside the organization; otherwise add the domain |
| *…The hosted domain ("hd") of the account is not allowed.* | Google: the account belongs to another Google Workspace organization | Same as above |
| *…did not assert a verified e-mail address ("email_verified").* | Generic provider: the address is not verified at the provider | Verify the address at the provider |
| *…The e-mail address is used as login, but no allowed e-mail domain is set.* | `Username claim` is `email` and `Allowed e-mail domains` is empty | Fill in the allowed domains |

The last four are shown above the login form, right after the return from the provider, and are
written to the failed authentications with the e-mail address the provider sent.

**Release a link**: on the `Users` page, the action menu of an OAuth2 account offers
*Release the SSO identity link*. Changing the authentication type of the account (OAuth2
synchronization toggle) does the same. The next SSO sign-in binds the account to the identity that
signs in. Binding and release are both written to the `Logs` page.

### Microsoft Entra (Azure)
#### Setting up at Entra side

You need to create a new `App registration` for example called `Teampass`.

This App will have an `Application (client) ID` and a `Directory (tenant) ID`. A `Client secret` is also expected, not the `Secret ID` but the `Value` (the one that is only seen once).

You will have to define a new `Redirect URIs` with the value provided from Teampass OAuth configuration page.
And it is requested to use option `Accounts in this organizational directory only (Default Directory only - Single tenant)` as `Supported account types`.

Now define the `API permissions`.

**Required to sign in.** These are the permissions TeamPass uses on behalf of the user who is
logging in. They must match the `Scopes` field of the TeamPass OAuth configuration page, since
those scopes are requested at every authentication:

* `Microsoft Graph`:
  * `email` with Type `Delegated`
  * `Group.Read.All` with Type `Delegated`
  * `offline_access` with Type `Delegated`
  * `openid` with Type `Delegated`
  * `profile` with Type `Delegated`
  * `User.Read` with Type `Delegated`
* `Teampass`:
  * `Read.All` with Type `Delegated`

**Additionally required for the `OAuth2 synchronization` screen** of the `Users` page. That screen
lists the accounts of your directory and reads the groups each one belongs to. It queries Microsoft
Graph **as the application itself** (client credentials grant), so it only ever sees permissions of
type `Application`:

* `Microsoft Graph`:
  * `User.Read.All` with Type `Application`
  * `Group.Read.All` with Type `Application`

Don't forget to `Grant admin consent for Default Directory`.

> ⚠️ **`Delegated` and `Application` are two different permissions, not two labels for the same
> one.** A permission granted only as `Delegated` is invisible to the synchronization screen, and
> one granted only as `Application` is invisible at login. `User.Read.All` is the usual victim: an
> app registration that has it as `Delegated` only looks perfectly configured in the Azure portal,
> but the synchronization fails with *"Insufficient privileges to complete the operation"*. See
> [Troubleshooting](../misc/troubleshooting.md).

Finaly define the users allowaed to access this new Application

#### Setting up in Teampass

Navigate to `OAuth` page from the administration, and provide the expected information.

It is suggested to perform a test with a fake user.

![OAuth2 settings example](../_media/tp3_auth_oauth2_1.png)

**Pay attention to the `Allowed groups for self-registration` field.** It decides who gets a
TeamPass account at their first sign-in:

| Value | Who can self-register |
|---|---|
| Empty | Nobody: self-registration is disabled |
| `TeamPass-Users, Helpdesk` | The members of at least one of the listed groups |
| `*` | Every user the identity provider authenticates |

* A group is matched by its **name**, ignoring case, or by its **object id** (the GUID shown in
  the Entra portal). Prefer the object id: Entra group names are not unique, and in many tenants
  users may create groups themselves, so a name can be imitated.
* With Entra, **nested groups count**: a member of a group placed inside an allowed group is
  allowed. TeamPass reads the memberships with `GET /me/transitiveMemberOf`.
* The listed groups only open the self-registration: they are **not** matched against the role
  titles. Name the roles after the other groups of the users, or set
  `Self-registered user belongs to role`.
* Graph only returns the group names when the sign-in token may read groups: the delegated
  `Group.Read.All` listed above (or `GroupMember.Read.All`, `Directory.Read.All`). With `User.Read`
  alone, the groups come back with their object id but no name: list the object ids then, or
  self-registration refuses everybody. The log entry counts these groups as *without name*.
* The field only concerns accounts that do not exist yet. Existing accounts sign in as before.

In **Users → OAuth2 synchronization**, the directory loads when the view opens. Use **Refresh**
to reload it. **Hide disabled accounts** and **Hide guest accounts** are enabled by default.
Turn off either switch to include those accounts in the results. Both filters use the account
properties in Entra. Accounts whose user type is unset remain eligible and follow the other filters.

The **Roles** column shows direct Entra groups that match existing TeamPass roles. Use
**Add New Role** to create a TeamPass role from a group. Names are matched as at sign-in, and the
groups that only allow self-registration are left out.

Use **Show only users in groups allowed to self-register** to limit the list to members of the
saved groups, including nested members and existing TeamPass users. With an empty group setting,
the group-filtered list is empty. With `*`, the other filters determine which accounts appear.
Group-based listing uses the same application permissions as synchronization. Groups with
hidden membership also require the `Member.Read.Hidden` application permission.

A user who may not self-register is refused with *"You have no TeamPass account yet, and your
groups at the identity provider do not allow it to be created automatically"*. The failed
authentications of the `Logs` page show the login and the groups TeamPass received. The
[Test a user](#test-a-user-before-they-sign-in) block shows them before the user even tries.

On a fresh installation no Entra account exists yet in TeamPass, so **every** first login fails
until either the field is filled in or the accounts are created beforehand.

> ⚠️ **Change of behaviour.** Older versions let **every** user self-register as soon as the field
> held any value: the list was never checked. Now only the members of the listed groups are
> accepted, and the upgrade leaves the field as it is. If you relied on the old behaviour, enter
> `*`.

#### Test a user before they sign in

The `OAuth` page ends with a **Test a user** block. It changes nothing.

* **Test a user**: enter a TeamPass login (`jdoe`) or a UPN (`jdoe@contoso.com`). TeamPass lists
  every directory user whose UPN starts with `jdoe@`, since all of them sign in with the TeamPass
  login `jdoe`, and tells for each one what the next SSO sign-in would do:
  * accepted: account already linked, account linked at this sign-in, local or LDAP account
    converted, or account created;
  * refused, with the reason and what to do (account linked to another identity, UPN renamed,
    user outside the allowed groups, user disabled in Entra, LDAP account while LDAP is enabled,
    the administrator or an internal account…).

  It also lists the groups the sign-in reads (nested groups included, the ones that allow the
  self-registration in bold) and, for an account the sign-in would create, the roles it would get.
* **Check the allowed groups**: looks up each entry of `Allowed groups for self-registration` in
  the directory. *No group answers* means a typo. *Several groups share this name* means the
  members of each of them may self-register: enter the object id of the right group instead.

Both buttons use the value displayed in the field, even before it is saved.

The test reads the directory **as the application**, like the OAuth2 synchronization: it needs
`User.Read.All` and `Group.Read.All` of type `Application` (see above). The sign-in reads the
groups with the user's own token instead (`Delegated` permissions). If the sign-in token cannot
read group names, the test shows names the sign-in will not receive; listing the object ids
avoids the difference.

### Generic OpenID Connect provider (authentik, Keycloak…)

TeamPass uses its generic OpenID Connect client whenever the `Authorization Endpoint` of the
`OAuth` page is not a `login.microsoftonline.com` address. After the sign-in, it reads the claims
returned by the provider's UserInfo endpoint (`URL to get user details`):

| Claim | Scope | Used for |
|---|---|---|
| `sub` | `openid` | **Required.** Identifies the user. TeamPass derives the password protecting the account's encryption keys from it. |
| `preferred_username` | `profile` | **Required** with the default `Username claim`. TeamPass login: the part before `@` when the value holds one, the whole value otherwise. |
| `given_name` (or `name`), `family_name` | `profile` | First and last name of an account created at its first sign-in. |
| `email` | `email` | E-mail address of an account created at its first sign-in. **Required**, and TeamPass login (part before `@`), when `Username claim` is `email`. Checked against `Allowed e-mail domains`. |
| `email_verified` | `email` | Must be `true` when `Allowed e-mail domains` is set. |
| `hd` | `email` | Google Workspace domain of the account. When the provider sends it, it must be in `Allowed e-mail domains`. |
| `groups`, `realm_access.roles` | provider-specific | Group names, matched against the TeamPass role titles when the account is created, and at each sign-in when [the synchronization](#synchronize-the-roles-at-each-sign-in) is enabled. |

A provider that returns no `sub`, or no value for the username claim, is refused with an explicit
message naming the missing claim.

#### Username claim and allowed e-mail domains

Two fields of the `OAuth` page apply to generic providers only (Microsoft Entra ID ignores them):

* **Username claim**: the claim the TeamPass login is taken from. `preferred_username` (default)
  suits authentik and Keycloak. Choose `email` for a provider that sends no
  `preferred_username`, such as Google: `jdoe@example.com` signs in as `jdoe`.
* **Allowed e-mail domains**: comma-separated list, such as `example.com, example.org`. When it is
  set, a sign-in is refused unless the provider asserts a verified address (`email_verified`)
  whose domain is in the list, and, when it sends the `hd` claim, a Google Workspace domain of the
  list. Sub-domains are not included: list `mail.example.com` separately if needed.

With several domains, the same part before `@` in two of them is a single TeamPass login:
`jdoe@example.com` and `jdoe@example.org` both sign in as `jdoe`. An account already bound to its
identity refuses the other person, but with `Link existing accounts at their first SSO sign-in`
enabled, an existing account that is not bound yet goes to whichever of the two signs in first.
Only list domains whose mailboxes are managed by the same organization, or keep that setting
disabled.

With `email` as username claim the list is mandatory and the page refuses to save an empty one.
The login only keeps the part before `@`: without the list, the owner of `jdoe@gmail.com` would
reach the TeamPass account of `jdoe@example.com`. The list also works with `preferred_username`,
as an extra check on the address the provider sends.

> ⚠️ Once the list is set, every sign-in needs `email_verified: true`, whatever the username
> claim. Before adding the list to a working authentik or Keycloak setup, check that the provider
> sends it (Keycloak: the *email verified* mapper of the `email` scope, and the user's e-mail
> marked as verified), or nobody will be able to sign in.

Refused sign-ins are listed [above](#accounts-are-bound-to-their-identity-at-the-provider).

> ⚠️ **Three rules on the provider side, before opening the access:**
>
> * **Prefer usernames controlled by the provider's administrators.** TeamPass binds every account
>   to the user's `sub` and refuses anyone else ([see above](#accounts-are-bound-to-their-identity-at-the-provider)),
>   but a user who renames themselves can no longer reach their account. Keep
>   `Link existing accounts at their first SSO sign-in` disabled if users can choose or change
>   their own username (open enrollment, self-service profile page).
> * **`sub` must never change for a given user.** Do not change the way the provider builds the
>   subject once users have signed in: their accounts would be refused until an administrator
>   releases the link.
> * **Restrict the application to the users allowed to use TeamPass.** The provider decides who
>   may sign in. Bind the application to the relevant groups.

#### Setting up in authentik

1. In the authentik Admin interface, open **Applications** > **Applications** and create a new
   application with an **OAuth2/OpenID Connect** provider.
2. In the provider:
   - **Client type**: `Confidential`. Note the **Client ID** and the **Client Secret**.
   - **Redirect URIs**: add a `Strict` redirect URI with the `Callback URL` displayed on the
     TeamPass `OAuth` page (`https://teampass.company/index.php?post_type=oauth2`).
   - **Scopes**: keep the default `openid`, `email` and `profile` mappings. authentik's default
     `profile` mapping already returns the user's group names in the `groups` claim, so no custom
     mapping is needed.
3. Bind the application to the group(s) of users allowed to use TeamPass. See
   [Bindings in authentik](https://docs.goauthentik.io/add-secure-apps/bindings-overview/).

#### Setting up in TeamPass for a generic provider

On the `OAuth` page of the administration, set the fields as follows (shown for authentik,
replace `authentik.company` with your authentik host):

| Field | Value |
|---|---|
| `Authorization Endpoint` | `https://authentik.company/application/o/authorize/` |
| `Token Endpoint` | `https://authentik.company/application/o/token/` |
| `URL to get user details` | `https://authentik.company/application/o/userinfo/` |
| `Client ID` / `Client Secret` | The values of the provider |
| `Tenant ID` | Leave empty |
| `Scopes` | `openid,profile,email`. Replace the default value, which holds Microsoft-specific scopes. |

The three authentik endpoints are the same for every application: they do not contain the
application slug.

With **Keycloak**, use `https://<host>/realms/<realm>/protocol/openid-connect/auth`, `…/token` and
`…/userinfo`. To get the roles in `realm_access.roles` or the groups in `groups`, enable
*Add to userinfo* on the mapper that emits them.

#### Setting up Google (Google Workspace)

At Google, in the [Google Cloud console](https://console.cloud.google.com/) of a project of your
organization:

1. **Google Auth Platform** > **Branding** / **Audience**: set the **User type** to `Internal`.
   Only the accounts of your Google Workspace organization can then sign in, which is the
   provider-side restriction recommended above.
2. **Clients** > **Create client**: type `Web application`, with the `Callback URL` of the
   TeamPass `OAuth` page as **Authorized redirect URI**. Note the **Client ID** and the
   **Client Secret**.

In TeamPass, on the `OAuth` page:

| Field | Value |
|---|---|
| `Authorization Endpoint` | `https://accounts.google.com/o/oauth2/v2/auth` |
| `Token Endpoint` | `https://oauth2.googleapis.com/token` |
| `URL to get user details` | `https://openidconnect.googleapis.com/v1/userinfo` |
| `Client ID` / `Client Secret` | The values of the Google client |
| `Tenant ID` | Leave empty |
| `Scopes` | `openid,email,profile` |
| `Username claim` | `email` |
| `Allowed e-mail domains` | The domain(s) of your Google Workspace organization |

Google sends no groups: leave `Allowed groups for self-registration` empty and create the
accounts in TeamPass (or let existing accounts be linked, see
[above](#accounts-are-bound-to-their-identity-at-the-provider)), or set it to `*` to create an
account for every user of the organization at their first sign-in. Roles cannot be synchronized
from Google.

The `Allowed groups for self-registration` field behaves as described for Entra
[above](#setting-up-in-teampass): left empty, a user with no TeamPass account is refused; `*`
lets everybody in; otherwise the user needs one of the listed groups in the `groups` or
`realm_access.roles` claim. The value is compared with what the provider sends: a Keycloak mapper
with *Full group path* enabled sends `/parent/child`, not `child`.

The *Test a user* block of the `OAuth` page needs Microsoft Entra ID: OpenID Connect has no
standard way to read the groups of another user. The failed authentications of the `Logs` page
show the groups received at each refused self-registration.

### Allowing OAuth2 users to access the API

By default OAuth2 (SSO) users **cannot** use the REST API or the browser extension. The API authenticates a user with their login, password and API key, but an OAuth2 user never sets a TeamPass password — so the password-based path cannot work for them.

To enable API access for OAuth2 users, turn on **`Allow OAuth2 users to access the API`** on the `OAuth` administration page. This toggle is **disabled by default** and is independent from the global API switch on the `API` page: both must be enabled.

Local and LDAP users are not affected — they keep authenticating the API with their password and API key.

#### How an OAuth2 user connects the API / browser extension

1. The OAuth2 user logs into the TeamPass web interface as usual (through Entra).
2. In **Profile → Browser extension → Access given to the extension**, they click *Generate a new token*. A 256-bit **Personal Access Token** is shown **once** — they copy it immediately (it is never displayed again).
3. In the API client / browser extension they authenticate with their **login** and this **token** (no password, no API key). The server returns the same kind of session as the password path.
4. Tokens can be **revoked** at any time from the same profile screen; a revoked token stops working immediately.

Security: the server never stores the token itself — only a hash of it, plus a copy of the user's private key re-wrapped with a key derived from the token. A database dump alone therefore cannot decrypt anything, and the token can only be created while the user is fully authenticated in the web interface.