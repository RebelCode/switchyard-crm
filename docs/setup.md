# Setup

## Connecting

Switchyard CRM → Connection. Pick your CRM, save, then fill in the credential
fields that appear. Each provider asks for what it actually needs.

Stored API keys are never rendered back into the page. Leaving a password field
blank keeps the saved value, so you can change an unrelated setting without
re-entering a key.

| CRM | Needs |
|---|---|
| ActiveCampaign | API URL, API key. Tracking ID and event key are optional. |
| HubSpot | Private app token with CRM contacts and lists scopes. Portal ID for tracking. |
| Mailchimp | API key and audience ID. The data centre is read from the key suffix. |
| Klaviyo | Private API key with profile and list scopes. Public key for tracking. |
| Kit | v4 API key. |
| Brevo | v3 API key. |
| FluentCRM | Nothing. It runs on the same site. |
| MailerLite | API token. |
| Zoho CRM | Client ID, secret, refresh token, and the data centre your account uses. |
| Salesforce | Consumer key, secret, refresh token, instance URL. |

## Field mapping

Switchyard CRM → Sync. The left column is every WordPress field available,
including fields contributed by active integrations such as WooCommerce billing
details. Pick the CRM field to send it to and tick Sync.

Types are coerced on the way out: dates become ISO-8601, checkboxes become
booleans, multi-selects stay arrays where the CRM supports them. A CRM that
rejects a malformed date will otherwise fail the whole write.

## Linking users to existing contacts

A user is linked to a contact that was already in the CRM once their email
address is confirmed. Following a set-password or reset-password link does that,
and so does a network activation link or WooCommerce's own link to confirm an
email address. Until then the user keeps the tags they earn on the site, such as
purchase and registration tags.

A contact the sync creates for a new user works the same way: the tags they earn
are written to it straight away, and tags and fields set in the CRM reach the
user once their address is confirmed. Users who were linked by an earlier
version stay linked.

When a linked user changes their email address, the new one is sent to their
contact once it is confirmed in one of these ways. Until then the contact keeps
its address and the other mapped fields still sync. The same goes for an address
changed by an administrator, or through the link WordPress sends to a new
address: use Confirm email on the user's profile afterwards.

To confirm an address yourself, use Confirm email on the user's profile. Tools
has the same action for every current user, which suits a site whose users
registered before the CRM was connected. On a network, this confirms the address
for the current site only, while a link the user followed counts on every site. A
site with its own email verification can use the `switchyard_user_email_confirmed`
filter.

## Purchase tags

Purchase tags wait for payment. Placing a WooCommerce order syncs the contact,
and the tags follow when WooCommerce counts the order as paid. Easy Digital
Downloads orders get theirs when the payment completes. Each order gives its tags
once.

An Easy Digital Downloads order gives the customer's account its tags, and the
access that comes with them, straight away when they bought while logged in or
created the account at checkout. These orders wait until the account's email
address is confirmed, as described above, and is the one on the order:

- orders placed while logged out
- orders an administrator added
- imported orders
- renewals of any of these

So do the orders of an account that Easy Digital Downloads is still waiting to
verify. The contact in the CRM is tagged in the meantime.

With the refund setting on, the tags are removed when a paid order is refunded,
cancelled or fails, and when an Easy Digital Downloads payment is revoked or
abandoned. The customer loses the access those tags gave on the site as well. A
tag stays if the contact had it before the order, or if another paid order gives
it. A partial refund removes only the tags of products refunded in full. Refunds
go by the tags the order gave at the time, so later changes to a product's tags
don't affect them, and they reach the contact the order tagged even if the
customer has changed email since. If that contact was merged into one with
another email address, the log lists the tags to remove by hand.

Brevo, Klaviyo and MailerLite use lists or groups, and the plugin goes by its own
records of who is in them. The tag is removed from the user on this site as
described above. In the CRM, a refund removes the contact from the list when the
order created the contact and the list was not already recorded for them. In
every other case the contact stays on the list in the CRM, where you can remove
them. For a guest, that includes any list you also use as an order status tag.

## Staging sites

Turn on staging mode under Sync when you clone a production site. Every outbound
write is blocked and logged instead, so a staging copy cannot mutate live CRM
records. There is also a `switchyard_staging_mode` filter if you would rather set it
from `wp-config.php`.

## Webhooks

The Connection screen shows the webhook endpoint and its shared secret. Point
your CRM's automation at it to push tag changes back into WordPress.

Send the secret as an `X-Switchyard-Secret` header where your CRM supports it. The
URL form works too, and some CRMs cannot send a custom header on a webhook, but
a secret in a query string is written to the web server's access log and can
leak through a Referer header. The header form avoids both.

The listener does not trust tags in the request body. It re-reads them from the
API, so a replayed or forged request cannot grant access.

Rotate the secret from the same screen if it leaks; remember to update the CRM.

## Batch operations

Switchyard CRM → Tools.

- Refresh tags and fields from the CRM — clears the cached catalogues.
- Resync all users — queues one job per user.
- Pull tags for all users — refreshes every cached tag set.

Large sites should use WP-CLI instead, which runs inline and reports progress.
