# FusionPBX REST API — Specification (v1)

A JSON API for creating tenants (domains) on FusionPBX, setting up a phone
system in each one, and working with its calls.

- [Conventions](#conventions)
- [Errors](#errors)
- [API root](#api-root)

Tenants and people

- [Domains](#domains)
- [Users](#users)

Phones

- [Extensions](#extensions)
- [Voicemails](#voicemails)
- [Devices](#devices)
- [Device profiles](#device-profiles)

Calls in and out

- [Gateways](#gateways) (trunks)
- [Outbound routes](#outbound-routes)
- [Destinations](#destinations) (inbound numbers)

Call handling

- [Ring groups](#ring-groups)
- [IVR menus](#ivr-menus)
- [Time conditions](#time-conditions)
- [Call flows](#call-flows)
- [Fax servers](#fax-servers)
- [Conferences](#conferences)
- [Conference centers](#conference-centers)
- [Conference rooms](#conference-rooms)
- [Call center queues](#call-center-queues)
- [Call center agents](#call-center-agents)

Live calls and history

- [Call records](#call-records)
- [Active calls](#active-calls)
- [Calls](#calls) (click to call)

Other

- [Worked example: a complete tenant](#worked-example-a-complete-tenant)
- [Not covered by v1](#not-covered-by-v1)

---

## Conventions

### Base URL

```
https://<pbx host>/app/api/v1
```

Any host name that reaches the server works. The host name does not select
the tenant; see [Choosing the domain](#choosing-the-domain).

### Authentication

Send the API key of a FusionPBX user in a header:

```
Authorization: Bearer <api key>
```

`X-API-Key: <api key>` is also accepted. The key is never read from the query
string.

- The key is set on the user's edit page in the FusionPBX GUI and must be
  longer than 30 characters.
- The user must be enabled, and one of their groups must have the
  `api_access` permission (superadmin has it by default).
- A request runs as that user, with the permissions the user has in the GUI.
- If the user has an address restriction (`domain > cidr` setting), the
  request must come from an allowed address.
- Every request is independent. No cookie or session is used.

### Choosing the domain

A request works in the domain the key's user belongs to. A user with the
`domain_select` permission (superadmin) can work in any enabled domain by
adding its UUID to the query string:

```
GET /v1/extensions?domain_uuid=91063849-fef9-44f8-9756-a416885284d7
```

`domain_uuid` applies to every resource except `domains` itself. Records
from other domains are never returned or changed; a UUID that belongs to
another domain gives `404`.

### Requests

| Method | Path | Action |
| --- | --- | --- |
| `GET` | `/v1/<resource>` | List |
| `POST` | `/v1/<resource>` | Create |
| `GET` | `/v1/<resource>/{uuid}` | Fetch one |
| `PUT` or `PATCH` | `/v1/<resource>/{uuid}` | Update |
| `DELETE` | `/v1/<resource>/{uuid}` | Delete |

- Request bodies are JSON objects. A `Content-Type` header is not required.
- `PUT` and `PATCH` behave the same: only the fields that are sent change.
- Sending `null` or `""` for a text field clears it.
- Nested lists (`lines`, `keys`, `settings`, `destinations`, `options`,
  `tiers`, `rules`, `destination_actions`, `user_uuids`, `groups` and so on)
  are replaced as a whole when sent, and left alone when omitted.
- Read-only fields are ignored if sent, so a fetched record can be edited
  and sent back.
- An unknown field name is an error (`422`).

### Field types

| Type | JSON | Notes |
| --- | --- | --- |
| string | `"text"` | At most 255 characters, no control characters. A JSON number is also accepted. |
| boolean | `true` / `false` | Strings such as `"true"` are rejected. |
| integer | `30` or `"30"` | Whole number, up to 9 digits. |

In responses, booleans are JSON booleans or `null` (never set). Numbers
stored by FusionPBX come back as strings, for example `"call_timeout": "30"`.
Timestamps look like `"2026-11-26 09:54:42.691979+00"`.

### List parameters

| Parameter | Default | Notes |
| --- | --- | --- |
| `limit` | `50` | 1 to 500 |
| `offset` | `0` | |
| `search` | | Case-insensitive match on the resource's main text fields. Not on `outbound_routes`, `call_records` or `active_calls`. |

### Responses

One record:

```json
{"data": {"extension_uuid": "1f18691b-9103-4762-8341-1f498bc19a0e", "extension": "101"}}
```

A list:

```json
{"data": [{"extension": "101"}, {"extension": "102"}], "meta": {"total": 2, "limit": 50, "offset": 0}}
```

| Status | When |
| --- | --- |
| `200` | Fetch, list or update succeeded |
| `201` | Created; the body is the new record |
| `204` | Deleted; no body |

Responses carry `Cache-Control: no-store`.

### Permissions

Each action needs the matching FusionPBX permission: `<prefix>view` to list
and fetch, `<prefix>add`, `<prefix>edit` and `<prefix>delete`. Some fields
need a permission of their own; these are shown in each field table. Setting
a field without its permission gives `403`.

Changes are saved through FusionPBX's own save routine, so they appear in
Advanced > Database Transactions under the key's user.

---

## Errors

```json
{
  "error": {
    "code": "validation_failed",
    "message": "One or more fields are invalid.",
    "details": {
      "ring_group_extension": "May only contain digits, * and #.",
      "destinations[0].destination_number": "Required. May only contain digits, +, * and #."
    }
  }
}
```

`details` is present only when individual fields are at fault.

| Status | `code` | Meaning |
| --- | --- | --- |
| `400` | `invalid_json` | The body is not a JSON object |
| `400` | `invalid_parameter` | A query parameter is malformed |
| `401` | `unauthorized` | Missing, wrong or disabled API key, or address not allowed |
| `403` | `forbidden` | The user lacks a permission; the message names it |
| `404` | `not_found` | Unknown path, version or record, or a record in another domain |
| `405` | `method_not_allowed` | The resource does not support the method |
| `409` | `conflict` | The number, name or address is already in use, or the record is still referenced |
| `409` | `limit_reached` | The domain's limit for this resource (a FusionPBX `limit` setting) is reached |
| `409` | `unsupported` | The server's configuration is not supported for this action |
| `422` | `validation_failed` | A field is missing or invalid |
| `502` | `switch_error` | FreeSWITCH refused the command |
| `503` | `switch_unavailable` | FreeSWITCH could not be reached on the event socket |
| `500` | `save_failed`, `delete_failed`, `internal_error` | The change was not made; details are in the server's PHP error log |

Failed authentication is written to syslog in the same form as a failed GUI
login, so repeated failures are banned by the stock fail2ban `fusionpbx` jail.

---

## API root

### `GET /v1`

Returns who the key is and which domain the request is working in. Useful
for checking a key.

```sh
curl https://pbx.example.com/app/api/v1 -H "Authorization: Bearer $KEY"
```

```json
{
  "data": {
    "version": "v1",
    "domain_uuid": "01e32d50-7921-40c2-a902-7914449da48b",
    "domain_name": "pbx.example.com",
    "username": "admin",
    "resources": ["domains", "users", "extensions", "voicemails", "devices", "..."]
  }
}
```

---

## Domains

A domain is a tenant. Permission prefix: `domain_`. A user without
`domain_all` only sees their own domain.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/domains` | `domain_view` |
| `GET` | `/v1/domains/{uuid}` | `domain_view` |
| `POST` | `/v1/domains` | `domain_add` |
| `PUT`/`PATCH` | `/v1/domains/{uuid}` | `domain_edit` |
| `DELETE` | `/v1/domains/{uuid}?confirm=<domain name>` | `domain_delete` |

### Fields

| Field | Type | Create | Update | Notes |
| --- | --- | --- | --- | --- |
| `domain_name` | string | required | renames the domain | A host name, stored in lower case. Must be unique. |
| `domain_description` | string | optional | yes | |
| `domain_enabled` | boolean | default `true` | yes | |
| `domain_uuid`, `insert_date`, `update_date` | | | | Read-only |

### Create

Creating a domain also imports FusionPBX's default dialplans into it and
creates its recordings and voicemail directories.

```sh
curl -X POST https://pbx.example.com/app/api/v1/domains \
  -H "Authorization: Bearer $KEY" \
  -d '{"domain_name": "store.pbx.example.com", "domain_description": "Example Store"}'
```

`201`

```json
{
  "data": {
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "domain_name": "store.pbx.example.com",
    "domain_enabled": true,
    "domain_description": "Example Store",
    "insert_date": "2026-11-27 20:01:11.120000+00",
    "update_date": null
  }
}
```

The domain name must resolve to the server and be covered by its TLS
certificate before phones can register or provision; the API does not set up
DNS or certificates.

### Update

```sh
curl -X PATCH https://pbx.example.com/app/api/v1/domains/7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10 \
  -H "Authorization: Bearer $KEY" \
  -d '{"domain_enabled": false}'
```

### Rename

Sending a different `domain_name` renames the domain:

```sh
curl -X PATCH https://pbx.example.com/app/api/v1/domains/7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10 \
  -H "Authorization: Bearer $KEY" \
  -d '{"domain_name": "shop.pbx.example.com"}'
```

As in the GUI, the old name is replaced with the new one wherever the
domain's records hold it (dialplans, destinations, extensions, device lines,
ring groups, IVR menus, call flows, call center and conference records, call
records), and the domain's voicemail, fax, recordings and dialplan
directories are renamed. Phones stay configured for the old name until they
are provisioned again, and DNS and the TLS certificate must cover the new
name.

A rename is refused with `409 conflict` when the old name is part of another
domain's name (for example `pbx.example.com` while `store.pbx.example.com`
exists), because the replacement would also change references to the other
domain.

### Delete

```sh
curl -X DELETE "https://pbx.example.com/app/api/v1/domains/7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10?confirm=store.pbx.example.com" \
  -H "Authorization: Bearer $KEY"
```

`204`. Deletes the domain and everything in it: extensions, devices,
voicemail, users, call records, dialplans, gateways (stopped first), and its
voicemail, fax, recordings and dialplan directories. It cannot be undone.

- `confirm` must be the domain's exact name; otherwise `422`.
- The domain the request is working in, the API user's own domain, and the
  only domain on the server cannot be deleted (`409 conflict`).

---

## Users

A login for the FusionPBX web interface. A user belongs to one domain and has
the permissions of the groups it is a member of. Permission prefix: `user_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/users` | `user_view` |
| `GET` | `/v1/users/{uuid}` | `user_view` |
| `POST` | `/v1/users` | `user_add` (and `user_password` to set the password) |
| `PUT`/`PATCH` | `/v1/users/{uuid}` | `user_edit` (and `user_group_delete` when `groups` removes a group) |
| `DELETE` | `/v1/users/{uuid}` | `user_delete` |

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `username` | string | | Required on create. Unique in the domain, or on the whole server when the `users > unique` setting is `global`. Must follow the `users > username_format` setting (`any`, `email`, `no_email`). |
| `password` | string | `user_password` | Write-only, never returned. Required on create. 1 to 255 characters, not trimmed. Must meet the `users > password_length`, `password_number`, `password_lowercase`, `password_uppercase` and `password_special` settings. |
| `user_email` | string | | Required on create. A valid email address. |
| `user_enabled` | boolean | | Default `true` |
| `user_type` | string | `user_type` | `default` or `virtual`. Default `default`. Only a `default` user can use an API key. |
| `groups` | list of strings | | Group names, for example `["admin"]`. Required on create, at least one. See below. |
| `generate_api_key` | boolean | `api_key` | Write-only. `true` creates a new API key for the user; see below. |

Read-only: `user_uuid`, `domain_uuid`, `contact_uuid`, `api_key_set`
(whether the user has an API key), `add_user`, `add_date`, `insert_date`,
`update_date`.

`api_key` is never returned by `GET` and cannot be set to a chosen value;
sending it is an error (`422`).

### Groups and levels

Every group has a level (by default `superadmin` 80, `admin` 50, `user` 30,
`agent` and `fax` 20, `public` 10). A name in `groups` is looked up among
the groups of the domain and the global groups; a group of the domain is
chosen before a global group with the same name. An unknown name gives `422`.

The key's user can only give out, or take away, a group when

- the group's level is below the highest level of the user's own groups, or
- the user is a member of that group.

Anything else gives `403`. An `admin` can therefore assign `admin`, `user`,
`agent`, `fax` and `public`, but not `superadmin`.

A user who is in a group above the level of the key's user is left out of
lists, and fetching, changing or deleting it gives `403`. Only a superadmin
can fetch, change or delete a member of `superadmin`.

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/users?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "username": "maria",
    "password": "Correct-Horse-42",
    "user_email": "maria@example.com",
    "groups": ["admin"]
  }'
```

`201`

```json
{
  "data": {
    "user_uuid": "5c0d9a3e-7b1f-4e62-8a4d-2f6b1c9e0d37",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "contact_uuid": null,
    "api_key_set": false,
    "add_user": "admin",
    "add_date": "2026-11-27 20:31:02.000000+0000",
    "insert_date": "2026-11-27 20:31:02.431000+00",
    "update_date": null,
    "username": "maria",
    "user_email": "maria@example.com",
    "user_type": "default",
    "user_enabled": true,
    "groups": ["admin"]
  }
}
```

- `409` `limit_reached` when the domain already has as many users as its
  `limit > users` setting allows; `409` `conflict` when the username is taken.
- No contact is created for the user (the GUI creates one when the person
  adding the user has `contact_add`); `contact_uuid` stays `null`.
- If a `password_changed` email template is enabled, FusionPBX sends the
  "password changed" email to `user_email`, as it does when a user is added
  in the GUI.

### API keys

`"generate_api_key": true` on create or update makes a new 32 character key,
the same way the Generate button on the user page does, and replaces any key
the user had. The key is returned once, as `api_key` in the response to that
request, and cannot be read again:

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/users/5c0d9a3e-7b1f-4e62-8a4d-2f6b1c9e0d37?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"generate_api_key": true}'
```

```json
{
  "data": {
    "user_uuid": "5c0d9a3e-7b1f-4e62-8a4d-2f6b1c9e0d37",
    "username": "maria",
    "api_key_set": true,
    "groups": ["admin"],
    "api_key": "<the new key, 32 characters>"
  }
}
```

(Other fields left out here.) To use the key, one of the user's groups also
needs the `api_access` permission. A key cannot be removed through the API.

### Update

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/users/5c0d9a3e-7b1f-4e62-8a4d-2f6b1c9e0d37?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"groups": ["user"], "user_enabled": false}'
```

- `groups` replaces all of the user's groups: missing ones are added, the
  others are removed. `[]` removes every group. The rule under
  [Groups and levels](#groups-and-levels) applies to each group that is added
  or removed; groups that stay are not checked.
- A new `password` ends the user's open GUI sessions and "remember me"
  logins, and sends the "password changed" email when the template is
  enabled.
- `username`, `user_email`, `user_type` and `user_enabled` cannot be cleared.

### Delete

`204`. Removes the user with its group memberships and user settings, as the
GUI does. A user cannot delete itself (`403`). Assignments that point at the
user (extension users, ring group users, a device's user, the user's contact)
are not changed.

---

## Extensions

A SIP account that a phone registers as. Permission prefix: `extension_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/extensions` | `extension_view` |
| `GET` | `/v1/extensions/{uuid}` | `extension_view` |
| `POST` | `/v1/extensions` | `extension_add` (and `voicemail_add` for the voicemail box) |
| `PUT`/`PATCH` | `/v1/extensions/{uuid}` | `extension_edit` |
| `DELETE` | `/v1/extensions/{uuid}` | `extension_delete` |

Extra list parameter: `enabled=true` or `enabled=false`.

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `extension` | string | changing it needs `extension_extension` | Required on create. Letters, digits and `_ . + * # -`. Unique in the domain, including against aliases. |
| `number_alias` | string | `number_alias` | Same rules as `extension` |
| `password` | string | `extension_password` | SIP password. Generated on create if not sent. Returned only to users with `extension_password`. |
| `accountcode` | string | `extension_accountcode` | Default: the domain's account code |
| `effective_caller_id_name`, `effective_caller_id_number` | string | same as field name | Caller ID on internal calls |
| `outbound_caller_id_name`, `outbound_caller_id_number` | string | same as field name | Caller ID on outbound calls |
| `emergency_caller_id_name`, `emergency_caller_id_number` | string | same as field name | Caller ID on emergency routes |
| `directory_first_name`, `directory_last_name` | string | `extension_directory` | |
| `directory_visible`, `directory_exten_visible` | boolean | `extension_directory` | Default `true` |
| `max_registrations` | integer | `extension_max_registrations` | |
| `limit_max` | integer | `extension_limit` | Default `5` |
| `limit_destination` | string | `extension_limit` | Default `!USER_BUSY` |
| `user_context` | string | `extension_user_context` | Default: the domain name |
| `missed_call_app`, `missed_call_data` | string | `extension_missed_call` | |
| `toll_allow` | string | `extension_toll` | |
| `call_timeout` | integer | | Default `30` |
| `call_group` | string | `extension_call_group` | |
| `call_screen_enabled` | boolean | | Default `false` |
| `user_record` | string | `extension_user_record` | |
| `hold_music` | string | `extension_hold_music` | |
| `auth_acl`, `sip_force_contact`, `mwi_account`, `sip_bypass_media` | string | `extension_advanced` | |
| `sip_force_expires` | integer | `extension_advanced` | |
| `cidr` | string | `extension_cidr` | |
| `absolute_codec_string` | string | `extension_absolute_codec_string` | |
| `force_ping` | boolean | `extension_force_ping` | |
| `dial_string` | string | `extension_dial_string` | |
| `extension_language`, `extension_dialect`, `extension_voice` | string | `extension_language` | |
| `extension_type` | string | `extension_type` | Default `default` |
| `enabled` | boolean | `extension_enabled` | Default `true` |
| `description` | string | | |
| `user_uuids` | list | `extension_user_edit` | UUIDs of [users](#users) in the domain who own the extension in the GUI. Replaced as a whole when sent. |

Read-only: `extension_uuid`, `domain_uuid`, `do_not_disturb`,
`forward_all_enabled`, `forward_all_destination`, `forward_busy_enabled`,
`forward_busy_destination`, `forward_no_answer_enabled`,
`forward_no_answer_destination`, `forward_user_not_registered_enabled`,
`forward_user_not_registered_destination`, `follow_me_enabled`,
`follow_me_uuid`, `insert_date`, `update_date`.

### Create

On create only, the body may also carry `voicemail`:

| `voicemail` | Result |
| --- | --- |
| omitted or `true` | A voicemail box is created with default settings |
| an object | A voicemail box is created with these [voicemail fields](#voicemails) |
| `false` | No voicemail box |

The box number is the `number_alias` if there is one, otherwise the
`extension`; no box is created if that is not numeric.

```sh
curl -X POST "https://pbx.example.com/app/api/v1/extensions?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "extension": "101",
    "effective_caller_id_name": "Front Desk",
    "effective_caller_id_number": "101",
    "outbound_caller_id_name": "Example Store",
    "outbound_caller_id_number": "+15105550100",
    "voicemail": {"voicemail_mail_to": "frontdesk@example.com"}
  }'
```

`201` — the response always includes the generated SIP password, and the
voicemail box with its PIN:

```json
{
  "data": {
    "extension_uuid": "c0a8f5d2-3b1e-4c57-8a0f-5d7e2b9a6c11",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "extension": "101",
    "number_alias": null,
    "password": "h7Kq!2mZ9pX@4vLs8TbW",
    "accountcode": "store.pbx.example.com",
    "effective_caller_id_name": "Front Desk",
    "effective_caller_id_number": "101",
    "outbound_caller_id_name": "Example Store",
    "outbound_caller_id_number": "+15105550100",
    "user_context": "store.pbx.example.com",
    "call_timeout": "30",
    "limit_max": "5",
    "limit_destination": "!USER_BUSY",
    "extension_type": "default",
    "enabled": true,
    "description": null,
    "voicemail": {
      "voicemail_uuid": "5e0d7c1a-92b4-4f6e-b3a8-1d2c3e4f5a6b",
      "voicemail_id": "101",
      "voicemail_password": "482913"
    }
  }
}
```

(The response contains every field in the table; some are left out above.)

### List

```sh
curl "https://pbx.example.com/app/api/v1/extensions?domain_uuid=$DOMAIN&search=front&limit=10" \
  -H "Authorization: Bearer $KEY"
```

`search` matches `extension`, `number_alias`, `effective_caller_id_name` and
`description`.

### Update

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/extensions/c0a8f5d2-3b1e-4c57-8a0f-5d7e2b9a6c11?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"effective_caller_id_name": "Reception", "call_timeout": 20}'
```

Changing `password` also updates the password on the device lines that use
the extension. The voicemail box is not changed through this endpoint; use
[Voicemails](#voicemails).

### Delete

```sh
curl -X DELETE "https://pbx.example.com/app/api/v1/extensions/c0a8f5d2-3b1e-4c57-8a0f-5d7e2b9a6c11?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY"
```

`204`. Also removes the extension's user assignments, follow-me settings,
extension settings, ring group memberships, and (if the user has
`voicemail_delete`) its voicemail box with its messages and greetings. Add
`keep_voicemail=true` to the query string to keep the box. Device lines that
point at the extension are not removed.

---

## Voicemails

Voicemail boxes are created and removed with their extension, so this
resource only lists and updates them. Permission prefix: `voicemail_`; every
action also needs `voicemail_domain`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/voicemails` | `voicemail_view` |
| `GET` | `/v1/voicemails/{uuid}` | `voicemail_view` |
| `PUT`/`PATCH` | `/v1/voicemails/{uuid}` | `voicemail_edit` |

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `voicemail_password` | string | | The PIN; digits only. Returned only to users with `voicemail_edit`. Generated on create. |
| `voicemail_mail_to` | string | | Email address for new messages |
| `voicemail_file` | string | `voicemail_file` | `attach` (audio attached to the email), `link`, or empty (listen by phone only). Default from settings, normally `attach`. |
| `voicemail_local_after_email` | boolean | `voicemail_local_after_email` | Keep the message on the server after emailing it |
| `voicemail_transcription_enabled` | boolean | `voicemail_transcription_enabled` | |
| `voicemail_tutorial` | boolean | | Play the setup tutorial on next login. `true` for a new box. |
| `voicemail_enabled` | boolean | | |
| `voicemail_description` | string | | |

Read-only: `voicemail_uuid`, `domain_uuid`, `voicemail_id` (the box number),
`insert_date`, `update_date`.

### Update

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/voicemails/5e0d7c1a-92b4-4f6e-b3a8-1d2c3e4f5a6b?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"voicemail_password": "739104", "voicemail_mail_to": "owner@example.com"}'
```

```json
{
  "data": {
    "voicemail_uuid": "5e0d7c1a-92b4-4f6e-b3a8-1d2c3e4f5a6b",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "voicemail_id": "101",
    "insert_date": "2026-11-27 20:03:40.551000+00",
    "update_date": "2026-11-27 20:09:02.004000+00",
    "voicemail_password": "739104",
    "voicemail_mail_to": "owner@example.com",
    "voicemail_file": "attach",
    "voicemail_local_after_email": true,
    "voicemail_transcription_enabled": false,
    "voicemail_tutorial": true,
    "voicemail_enabled": true,
    "voicemail_description": null
  }
}
```

`search` on the list matches `voicemail_id`, `voicemail_mail_to` and
`voicemail_description`.

---

## Devices

A device is a phone, identified by its MAC address. Its `lines` connect it
to extensions, its `keys` are the programmable keys (line, BLF, speed
dial...) and its `settings` override provisioning settings for this one
phone. Permission prefix: `device_`; every action also needs
`device_domain_all` (or `device_all`).

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/devices` | `device_view` |
| `GET` | `/v1/devices/{uuid}` | `device_view` |
| `POST` | `/v1/devices` | `device_add` (and the list permissions below) |
| `PUT`/`PATCH` | `/v1/devices/{uuid}` | `device_edit` (and the list permissions below) |
| `DELETE` | `/v1/devices/{uuid}` | `device_delete` |

Permissions for the nested lists:

| List | To create a device with it | To replace it on update | To see it in responses |
| --- | --- | --- | --- |
| `lines` | `device_line_add` | `device_line_add`, `device_line_delete` | |
| `keys` | `device_key_edit`, `device_key_add` | `device_key_edit`, `device_key_add`, `device_key_delete` | `device_key_edit` |
| `settings` | `device_setting_edit`, `device_setting_add` | `device_setting_edit`, `device_setting_add`, `device_setting_delete` | `device_setting_edit` |

`keys` and `settings` are left out of the response for a user without the
permission in the last column (settings can hold passwords).

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `device_address` | string | `device_address` | Required on create. The MAC address; `:` `-` `.` separators are accepted and it is stored as 12 lower-case hex digits. Unique across all domains. |
| `device_template` | string | `device_template` | `<vendor>/<model>`, for example `yealink/t27g`. Must be a provisioning template installed on the server. |
| `device_vendor` | string | `device_vendor` | Default: the vendor part of the template |
| `device_label` | string | `device_label` | Default: the first line's extension |
| `device_model` | string | `device_model` | |
| `device_location` | string | `device_location` | |
| `device_enabled` | boolean | `device_enable` | Default `true` |
| `device_description` | string | `device_description` | |
| `device_profile_uuid` | string | `device_profile_view`, and `device_profile_select` to change it | A [device profile](#device-profiles) of the domain or a global one. `null` removes it. |
| `device_user_uuid` | string | `device_user` | An enabled user of the domain. `null` removes it. |
| `lines` | list | | See below |
| `keys` | list | | See below |
| `settings` | list | | See below |

Read-only: `device_uuid`, `domain_uuid`, `device_provisioned_date`,
`device_provisioned_method`, `device_provisioned_ip`,
`device_provisioned_agent`, `insert_date`, `update_date`.

### Line fields

Each entry of `lines`:

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `extension` | string | | Required. An extension number in the domain. The line takes its SIP user, auth user and password from it. |
| `line_number` | integer | | Default: position in the list, from 1. Must be different for each line. |
| `label` | string | `device_line_label` | Default: the extension number |
| `display_name` | string | `device_line_display_name` | Default: the extension's `effective_caller_id_name` |
| `sip_port` | integer | `device_line_port` | Default from provisioning settings, else `5060` |
| `sip_transport` | string | `device_line_transport` | `udp`, `tcp`, `tls` or `dns srv`. Default from provisioning settings, else `tcp`. |
| `register_expires` | integer | `device_line_register_expires` | Default from provisioning settings, else `120` |
| `enabled` | boolean | | Default `true` |

In responses a line has `device_line_uuid`, `line_number`, `server_address`
(the domain name), `label`, `display_name`, `user_id`, `auth_id`, `sip_port`,
`sip_transport`, `register_expires` and `enabled`. The line's SIP password is
never returned.

### Key fields

Each entry of `keys`:

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `device_key_category` | string | | Required. `line`, `memory`, `programmable`, `expansion` or `expansion-1` to `expansion-6`. Vendor `polycom` only has `line` and `programmable`. |
| `device_key_type` | string | | Required. One of the vendor's key functions (Devices > Vendors in FusionPBX), by its stored value: for example `16` (BLF) or `13` (speed dial) for `yealink`, `blf` for `grandstream`. A wrong value gives `422` with the list of allowed values. |
| `device_key_vendor` | string | | A vendor enabled in FusionPBX, for example `yealink`. Default: the device's vendor. `""` stores no vendor; the key is then used whatever the device's vendor is, and the type may be a function of any vendor. |
| `device_key_id` | integer | `device_key_id` | The key's position on the phone, 1 to 255. Default: the lowest id not yet used in the same vendor and category. Must be different within a vendor and category. |
| `device_key_line` | integer | `device_key_line` | The line the key uses, 0 to 99 |
| `device_key_value` | string | | For example the extension to watch or the number to dial |
| `device_key_extension` | string | `device_key_extension` | |
| `device_key_label` | string | | Text shown next to the key |
| `device_key_subtype` | string | | Used by some vendors (Fanvil) |
| `device_key_icon` | string | `device_key_icon` | |

In responses a key also has `device_key_uuid`. Keys are ordered by vendor,
category and key id. Because the list is replaced as a whole, each key gets
a new `device_key_uuid` on every replace, and a field that needs a
permission may be sent back as `null` by a user who lacks it.

### Setting fields

Each entry of `settings`:

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `device_setting_subcategory` | string | | Required. The name of the provisioning setting to override, for example `yealink_time_zone`. Letters, digits, `_`, `.` and `-`. Must be different for each setting. |
| `device_setting_value` | string | | |
| `device_setting_enabled` | boolean | | Default `true` |
| `device_setting_description` | string | | |

In responses a setting also has `device_setting_uuid`.

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/devices?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "device_address": "80:5E:C0:12:34:56",
    "device_template": "yealink/t27g",
    "lines": [{"extension": "101", "sip_transport": "udp"}],
    "keys": [
      {"device_key_category": "memory", "device_key_type": "16", "device_key_line": 1, "device_key_value": "102", "device_key_label": "Workshop"}
    ],
    "settings": [
      {"device_setting_subcategory": "yealink_time_zone", "device_setting_value": "-5"}
    ]
  }'
```

`201`

```json
{
  "data": {
    "device_uuid": "9d3f6a2b-7c41-4e85-a0d9-2b6f1c8e7a43",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "device_provisioned_date": null,
    "device_provisioned_method": null,
    "device_provisioned_ip": null,
    "device_provisioned_agent": null,
    "insert_date": "2026-11-27 20:05:13.870000+00",
    "update_date": null,
    "device_address": "805ec0123456",
    "device_label": "101",
    "device_vendor": "yealink",
    "device_template": "yealink/t27g",
    "device_model": null,
    "device_location": null,
    "device_enabled": true,
    "device_description": null,
    "device_profile_uuid": null,
    "device_user_uuid": null,
    "lines": [
      {
        "device_line_uuid": "0a4c7e19-5b2d-4f83-9e61-7c3a5d8b2f04",
        "line_number": "1",
        "server_address": "store.pbx.example.com",
        "label": "101",
        "display_name": "Front Desk",
        "user_id": "101",
        "auth_id": "101",
        "sip_port": "5060",
        "sip_transport": "udp",
        "register_expires": "120",
        "enabled": true
      }
    ],
    "keys": [
      {
        "device_key_uuid": "c1e5a7d2-3b94-4f60-8a2e-5d7f9b1c3e68",
        "device_key_category": "memory",
        "device_key_vendor": "yealink",
        "device_key_id": "1",
        "device_key_type": "16",
        "device_key_subtype": null,
        "device_key_line": "1",
        "device_key_value": "102",
        "device_key_extension": null,
        "device_key_label": "Workshop",
        "device_key_icon": null
      }
    ],
    "settings": [
      {
        "device_setting_uuid": "f3b8d6a1-9c27-4e5b-b0d4-6a1e8c2f7d95",
        "device_setting_subcategory": "yealink_time_zone",
        "device_setting_value": "-5",
        "device_setting_enabled": true,
        "device_setting_description": null
      }
    ]
  }
}
```

### Update

Change a field:

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/devices/9d3f6a2b-7c41-4e85-a0d9-2b6f1c8e7a43?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"device_description": "Front counter"}'
```

Replace the lines (here: two lines on one phone):

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/devices/9d3f6a2b-7c41-4e85-a0d9-2b6f1c8e7a43?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"lines": [{"extension": "101"}, {"extension": "102"}]}'
```

Replace the keys (two BLF keys; the key ids default to 1 and 2):

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/devices/9d3f6a2b-7c41-4e85-a0d9-2b6f1c8e7a43?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"keys": [
    {"device_key_category": "memory", "device_key_type": "16", "device_key_line": 1, "device_key_value": "102", "device_key_label": "Workshop"},
    {"device_key_category": "memory", "device_key_type": "16", "device_key_line": 1, "device_key_value": "103", "device_key_label": "Office"}
  ]}'
```

Use a device profile:

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/devices/9d3f6a2b-7c41-4e85-a0d9-2b6f1c8e7a43?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"device_profile_uuid": "4b7d2e90-1a6c-4f38-9e5b-8c0d3a7f6e12"}'
```

`lines`, `keys` and `settings` are each replaced as a whole when sent and
left alone when omitted. `"lines": []`, `"keys": []` or `"settings": []`
removes every line, key or setting. When a key is sent without
`device_key_vendor` it takes the device's vendor (the `device_vendor` sent in
the same request, else the stored one, else the vendor of the template or MAC
address).

If the provisioning `path` setting is in use, the device's provisioning files
are rewritten after a create or update.

### Delete

`204`. Removes the device with its lines, keys and settings.

---

## Device profiles

A set of keys and provisioning settings shared by the devices that use it
(a device's `device_profile_uuid`). A profile belongs to the domain or is
global: a global profile has `domain_uuid` `null` and can be used by the
devices of every domain. Lists and fetches return the domain's profiles and
the global ones. Permission prefix: `device_profile_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/device_profiles` | `device_profile_view` |
| `GET` | `/v1/device_profiles/{uuid}` | `device_profile_view` |
| `POST` | `/v1/device_profiles` | `device_profile_add` (and the list permissions below) |
| `PUT`/`PATCH` | `/v1/device_profiles/{uuid}` | `device_profile_edit` (and the list permissions below) |
| `DELETE` | `/v1/device_profiles/{uuid}` | `device_profile_delete` |

Creating, changing or deleting a **global** profile also needs
`device_profile_domain`; without it the answer is `403`. (This is stricter
than the FusionPBX pages, which only ask for that permission to choose a
profile's domain.)

Permissions for the nested lists:

| List | To create a profile with it | To replace it on update | To see it in responses |
| --- | --- | --- | --- |
| `keys` | `device_profile_key_add` | `device_profile_key_add`, `device_profile_key_delete` | `device_profile_add` or `device_profile_edit` |
| `settings` | `device_profile_setting_edit`, `device_profile_setting_add` | `device_profile_setting_edit`, `device_profile_setting_add`, `device_profile_setting_delete` | as for `keys`, and `device_profile_setting_edit` |

`keys` and `settings` are left out of the response for a user without the
permission in the last column (settings can hold passwords).

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `device_profile_name` | string | | Required on create |
| `device_profile_enabled` | boolean | | Default `true` |
| `device_profile_description` | string | | |
| `global` | boolean | `device_profile_domain` | Default `false`. `true` makes the profile global; `false` puts it in the current domain. The profile's keys and settings follow it. |
| `keys` | list | | See below |
| `settings` | list | | See below |

Read-only: `device_profile_uuid`, `domain_uuid` (`null` for a global
profile), `insert_date`, `update_date`.

### Key fields

Each entry of `keys`:

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `profile_key_vendor` | string | | Required. A vendor enabled in FusionPBX, for example `yealink`. A device only gets the keys of its own vendor. |
| `profile_key_category` | string | | Required. `line`, `memory`, `programmable`, `expansion` or `expansion-1` to `expansion-6`. Vendor `polycom` only has `line` and `programmable`. |
| `profile_key_type` | string | | Required. One of the vendor's key functions (Devices > Vendors in FusionPBX), by its stored value: for example `16` (BLF) or `13` (speed dial) for `yealink`, `blf` for `grandstream`. A wrong value gives `422` with the list of allowed values. |
| `profile_key_id` | integer | | The key's position on the phone, 1 to 255. Default: the lowest id not yet used in the same vendor and category. Must be different within a vendor and category. |
| `profile_key_line` | integer | | The line the key uses, 0 to 99 |
| `profile_key_value` | string | | For example the extension to watch or the number to dial |
| `profile_key_extension` | string | `device_key_extension` | |
| `profile_key_protected` | boolean | `device_key_protected` | Default `false` |
| `profile_key_label` | string | | Text shown next to the key |
| `profile_key_subtype` | string | | Used by some vendors (Fanvil) |
| `profile_key_icon` | string | `device_key_icon` | |

In responses a key also has `device_profile_key_uuid`. Keys are ordered by
vendor, category and key id. Because the list is replaced as a whole, each
key gets a new uuid on every replace, and a field that needs a permission may
be sent back as `null` by a user who lacks it.

### Setting fields

Each entry of `settings`:

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `profile_setting_name` | string | | Required. The name of the provisioning setting to override, for example `yealink_time_zone`. Letters, digits, `_`, `.` and `-`. Must be different for each setting. |
| `profile_setting_value` | string | | |
| `profile_setting_enabled` | boolean | | Default `true` |
| `profile_setting_description` | string | | |

In responses a setting also has `device_profile_setting_uuid`.

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/device_profiles?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "device_profile_name": "Sales floor",
    "keys": [
      {"profile_key_vendor": "yealink", "profile_key_category": "memory", "profile_key_type": "16", "profile_key_line": 1, "profile_key_value": "102", "profile_key_label": "Workshop"}
    ],
    "settings": [
      {"profile_setting_name": "yealink_time_zone", "profile_setting_value": "-5"}
    ]
  }'
```

`201`

```json
{
  "data": {
    "device_profile_uuid": "4b7d2e90-1a6c-4f38-9e5b-8c0d3a7f6e12",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "insert_date": "2026-11-27 20:05:13.870000+00",
    "update_date": null,
    "device_profile_name": "Sales floor",
    "device_profile_enabled": true,
    "device_profile_description": null,
    "global": false,
    "keys": [
      {
        "device_profile_key_uuid": "8e2a6c14-7d39-4b05-a1f8-3c5e9d7b2a60",
        "profile_key_category": "memory",
        "profile_key_vendor": "yealink",
        "profile_key_id": "1",
        "profile_key_type": "16",
        "profile_key_subtype": null,
        "profile_key_line": "1",
        "profile_key_value": "102",
        "profile_key_extension": null,
        "profile_key_protected": false,
        "profile_key_label": "Workshop",
        "profile_key_icon": null
      }
    ],
    "settings": [
      {
        "device_profile_setting_uuid": "d5f1b3a7-2e86-4c90-9b4d-7a0c6e8f1d23",
        "profile_setting_name": "yealink_time_zone",
        "profile_setting_value": "-5",
        "profile_setting_enabled": true,
        "profile_setting_description": null
      }
    ]
  }
}
```

Give the profile to a device with
`PATCH /v1/devices/{uuid}` `{"device_profile_uuid": "4b7d2e90-1a6c-4f38-9e5b-8c0d3a7f6e12"}`.

### List

```sh
curl "https://pbx.example.com/app/api/v1/device_profiles?search=sales&domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY"
```

`search` matches `device_profile_name` and `device_profile_description`.

### Update

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/device_profiles/4b7d2e90-1a6c-4f38-9e5b-8c0d3a7f6e12?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"device_profile_enabled": false}'
```

`keys` and `settings` are each replaced as a whole when sent and left alone
when omitted; `"keys": []` or `"settings": []` removes them all.

As in FusionPBX, changing a profile does not rewrite provisioning files that
were already written to the provisioning `path`; devices get the change the
next time their configuration is generated.

### Delete

`204`. Removes the profile with its keys and settings. A profile that is
still used by a device (of any domain, for a global profile) is not deleted:
the answer is `409` `conflict`. Set `device_profile_uuid` to `null` on those
devices first.

---

## Gateways

A gateway is a SIP trunk to a carrier. A gateway made through the API always
belongs to the current domain. Permission prefix: `gateway_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/gateways` | `gateway_view` |
| `GET` | `/v1/gateways/{uuid}` | `gateway_view` |
| `POST` | `/v1/gateways` | `gateway_add` |
| `PUT`/`PATCH` | `/v1/gateways/{uuid}` | `gateway_edit` |
| `DELETE` | `/v1/gateways/{uuid}` | `gateway_delete` |

Writes are refused with `409 unsupported` on servers that load gateways from
XML files (the `switch > sip_profiles` setting); the stock install loads them
from the database.

### Fields

| Field | Type | Notes |
| --- | --- | --- |
| `gateway` | string | Required. The trunk's name. |
| `proxy` | string | Required. The carrier's host name or address, optionally with a port. |
| `username`, `password` | string | Required when `register` is `true`. `password` is returned only to users with `gateway_edit`. |
| `register` | boolean | Register with the carrier. Default `false`. |
| `auth_username`, `realm`, `from_user`, `from_domain` | string | `realm` and `from_domain` must be a host name or address |
| `register_proxy`, `outbound_proxy` | string | Host name or address |
| `register_transport` | string | `udp`, `tcp`, `tls` or empty |
| `expire_seconds` | integer | 1 to 65535. Default `800`. |
| `retry_seconds` | integer | 1 to 65535. Default `30`. |
| `ping`, `ping_min`, `ping_max` | integer | 1 to 65535 |
| `contact_in_ping`, `caller_id_in_from`, `supress_cng`, `distinct_to` | boolean | Default `false` |
| `contact_params`, `extension`, `codec_prefs` | string | |
| `sip_cid_type` | string | `none`, `pid`, `rpid` or empty |
| `channels` | integer | Needs the `gateway_channels` permission. Default `0`. |
| `profile` | string | An enabled SIP profile. Default `external`. |
| `enabled` | boolean | Default `true` |
| `description` | string | |

Read-only: `gateway_uuid`, `domain_uuid`, `context` (`public`), `hostname`,
`insert_date`, `update_date`.

### Create

A trunk that does not register (for example Twilio Elastic SIP Trunking with
the PBX's address allowed on the Twilio side):

```sh
curl -X POST "https://pbx.example.com/app/api/v1/gateways?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"gateway": "store-twilio", "proxy": "example-store.pstn.twilio.com"}'
```

A trunk that registers:

```sh
curl -X POST "https://pbx.example.com/app/api/v1/gateways?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"gateway": "store-carrier", "proxy": "sip.carrier.example", "register": true,
       "username": "store123", "password": "s3cret", "register_transport": "tls"}'
```

`201`

```json
{
  "data": {
    "gateway_uuid": "a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "context": "public",
    "hostname": null,
    "insert_date": "2026-11-27 20:08:30.240000+00",
    "update_date": null,
    "gateway": "store-twilio",
    "username": null,
    "password": null,
    "proxy": "example-store.pstn.twilio.com",
    "expire_seconds": "800",
    "register": false,
    "retry_seconds": "30",
    "channels": "0",
    "profile": "external",
    "enabled": true,
    "description": null
  }
}
```

(The response contains every field in the table; some are left out above.)

After a create the SIP profile is rescanned, so FreeSWITCH loads the gateway
without a restart.

### Update

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/gateways/a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"proxy": "example-store.pstn.ashburn.twilio.com"}'
```

The running gateway is stopped and loaded again with the new settings.

### Delete

`204`. Refused with `409 conflict` while an outbound route still sends calls
to the gateway; delete those routes first.

---

## Outbound routes

An outbound route sends dialed numbers that match an expression to a gateway
in the same domain. Permission prefix: `outbound_route_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/outbound_routes` | `outbound_route_view` |
| `GET` | `/v1/outbound_routes/{uuid}` | `outbound_route_view` |
| `POST` | `/v1/outbound_routes` | `outbound_route_add` |
| `PUT`/`PATCH` | `/v1/outbound_routes/{uuid}` | `outbound_route_edit` |
| `DELETE` | `/v1/outbound_routes/{uuid}` | `outbound_route_delete` |

The list does not support `search`. Routes made in the GUI are listed too.

### Fields

| Field | Type | Create | Update | Notes |
| --- | --- | --- | --- | --- |
| `route_type` | string | default `gateway` | no | `gateway`, `bridge` or `transfer`; see below |
| `gateway_uuid` | string | required for `gateway` | no | A gateway in the current domain |
| `gateway_uuid_2`, `gateway_uuid_3` | string | optional | no | Gateways in the current domain, tried in turn if the one before fails |
| `bridge_uuid` | string | required for `bridge` | no | An enabled bridge (Bridges app) in the current domain. Needs `bridge_view`. |
| `dialplan_expression` | string | required | no | A regular expression matched against the dialed number. It must contain a `(group)`: the part of the number inside it is what is sent on. |
| `prefix_number` | string | optional | no | Digits, optionally starting with `+`, put in front of the captured part |
| `emergency` | boolean | default `false` | no | Use the extension's emergency caller ID instead of its outbound caller ID |
| `limit` | integer | optional | no | Maximum simultaneous outbound calls for the domain on this route |
| `toll_allow` | string | optional | no | Only extensions whose `toll_allow` matches may use the route |
| `pin_number` | string | optional | no | Digits callers must enter (needs `outbound_route_pin_number`), or `database` to check the PIN Numbers app (needs `outbound_route_pin_database`) |
| `dialplan_order` | integer | default `100` | yes | 100 to 300. Lower runs first; give narrower routes (such as 911) a lower number than broad ones. |
| `dialplan_enabled` | boolean | default `true` | yes | |
| `dialplan_description` | string | optional | yes | |

Route types:

| `route_type` | Sends the call to | Route name |
| --- | --- | --- |
| `gateway` | The gateway(s), as `<prefix_number><captured part>` | `<gateway name>.<expression letters and digits>` |
| `bridge` | The bridge's destination | `bridge.<…>` |
| `transfer` | The captured number, back through the domain's dialplan. `prefix_number` and `emergency` do not apply. | `transfer.<…>` |

An expression that starts with digits before the group, such as
`^9(\d{10})$`, treats those digits as an outside-line prefix, as in the GUI.

Read-only: `dialplan_uuid` (the route's id), `domain_uuid`, `dialplan_name`
(`<gateway name>.<expression letters and digits>`), `dialplan_context`,
`bridges` (where calls are sent, in order), `gateway_uuids`, `insert_date`,
`update_date`.

Only the three fields marked above can be updated. To change anything
else about a route, delete it and create a new one.

Common expressions (in JSON each `\` is written `\\`):

| Calls | `dialplan_expression` | `prefix_number` | Sends |
| --- | --- | --- | --- |
| US/Canada, 10 or 11 digits, with or without `+` | `^\+?1?([2-9]\d{9})$` | `+1` | `+15105550100` |
| Emergency | `^(911\|933)$` | | `911` |
| International, dialed as 011… | `^011(\d{9,17})$` | `+` | `+44…` |

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/outbound_routes?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "gateway_uuid": "a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d",
    "dialplan_expression": "^\\+?1?([2-9]\\d{9})$",
    "prefix_number": "+1"
  }'
```

`201`

```json
{
  "data": {
    "dialplan_uuid": "f0e1d2c3-b4a5-4968-8776-655443322110",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "dialplan_name": "store-twilio.129d9",
    "dialplan_context": "store.pbx.example.com",
    "dialplan_order": "100",
    "dialplan_enabled": true,
    "dialplan_description": null,
    "insert_date": "2026-11-27 20:11:19.450000+00",
    "update_date": "2026-11-27 20:11:19.480000+00",
    "dialplan_expression": "^\\+?1?([2-9]\\d{9})$",
    "bridges": ["sofia/gateway/a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d/+1$1"],
    "gateway_uuids": ["a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d"]
  }
}
```

An emergency route:

```sh
curl -X POST "https://pbx.example.com/app/api/v1/outbound_routes?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "gateway_uuid": "a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d",
    "dialplan_expression": "^(911|933)$",
    "emergency": true,
    "dialplan_order": 100,
    "dialplan_description": "Emergency"
  }'
```

Creating a route that would have the same `dialplan_name` as an existing one
(same gateway and expression) gives `409 conflict`.

As in the GUI, each route is stored as two dialplans: the route itself and a
`call_direction-outbound` dialplan that marks matching calls as outbound.
The API lists and addresses only the route.

### Update

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/outbound_routes/f0e1d2c3-b4a5-4968-8776-655443322110?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"dialplan_enabled": false}'
```

### Delete

`204`. Also removes the route's `call_direction-outbound` dialplan, unless
another route in the domain uses the same expression.

---

## Destinations

A destination is a phone number and where calls to it go. Permission
prefix: `destination_`.

`destination_type` chooses the kind, on create only:

| Type | Meaning |
| --- | --- |
| `inbound` (default) | A number from a carrier (DID). Unique across all domains. |
| `local` | A number matched inside the domain's own dialplan |
| `outbound` | A number the domain may use as outbound caller ID. It has no routing: only `destination_number`, `destination_prefix`, `destination_enabled` and `destination_description` apply. |

The list accepts `destination_type=` as a filter.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/destinations` | `destination_view` |
| `GET` | `/v1/destinations/{uuid}` | `destination_view` |
| `POST` | `/v1/destinations` | `destination_add` |
| `PUT`/`PATCH` | `/v1/destinations/{uuid}` | `destination_edit` |
| `DELETE` | `/v1/destinations/{uuid}` | `destination_delete` |

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `destination_number` | string | `destination_number` | Required on create. Digits, optionally starting with `+`. Use the form your carrier sends, usually `+15105550100`. Unique across all domains. |
| `destination_prefix` | string | `destination_prefix` | Digits. A country code the carrier may or may not send; with prefix `1` and number `5105550100`, both `15105550100` and `5105550100` match. |
| `destination_type` | string | | See above. Cannot be changed. |
| `destination_actions` | list | | Where the call goes; see below |
| `destination_conditions` | list | | Calls from particular caller IDs go elsewhere; see below |
| `destination_caller_id_name`, `destination_caller_id_number` | string | same as field name | Caller ID for calls out from this number |
| `destination_cid_name_prefix` | string | `destination_cid_name_prefix` | Text put before the caller's name on phones |
| `destination_hold_music` | string | `destination_hold_music` | |
| `destination_distinctive_ring` | string | `destination_distinctive_ring` | |
| `destination_ringback` | string | `destination_ringback` | A ringback the GUI offers, such as `${us-ring}` or `local_stream://default` |
| `fax_uuid` | string | `destination_fax` | A [fax server](#fax-servers) in the domain; calls with a fax tone are sent to it |
| `destination_record` | boolean | `destination_record` | Record calls to this number. Default `false`. |
| `destination_accountcode` | string | `destination_accountcode` | |
| `destination_order` | integer | | 0 to 999. Default `100`. |
| `destination_enabled` | boolean | | Default `true` |
| `destination_description` | string | | |

Read-only: `destination_uuid`, `domain_uuid`, `dialplan_uuid`,
`destination_context` (`public` for inbound, otherwise the domain name),
`destination_number_regex`, `insert_date`, `update_date`.

### Actions

Each entry of `destination_actions` is an object:

| Field | Type | Notes |
| --- | --- | --- |
| `destination_app` | string | Usually `transfer` |
| `destination_data` | string | For `transfer`: `<number> XML <domain name>` |

The pair must be a destination FusionPBX offers for the domain, exactly as
the GUI's destination list would produce it, and the target must already
exist. Common forms, for the domain `store.pbx.example.com`:

| Target | `destination_app` | `destination_data` |
| --- | --- | --- |
| Extension 101 | `transfer` | `101 XML store.pbx.example.com` |
| Ring group 6000 | `transfer` | `6000 XML store.pbx.example.com` |
| Voicemail box 101 | `transfer` | `*99101 XML store.pbx.example.com` |

The first action handles the call. A second one runs if the first fails.

### Conditions

Each entry of `destination_conditions` sends calls from matching caller IDs
somewhere else, before the normal actions:

| Field | Type | Notes |
| --- | --- | --- |
| `condition_field` | string | `caller_id_number` (exact, the default) or `caller_id_number_prefix` |
| `condition_expression` | string | Required. Digits, `+` and `*`. |
| `condition_app`, `condition_data` | string | Required. A destination, in the same form as an action. |
| `condition_description` | string | |

```json
"destination_conditions": [
  {"condition_field": "caller_id_number", "condition_expression": "+15105550123",
   "condition_app": "transfer", "condition_data": "101 XML store.pbx.example.com"}
]
```

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/destinations?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "destination_number": "+15105550100",
    "destination_description": "Main line",
    "destination_actions": [
      {"destination_app": "transfer", "destination_data": "6000 XML store.pbx.example.com"}
    ]
  }'
```

`201`

```json
{
  "data": {
    "destination_uuid": "e4d3c2b1-a09f-4e8d-b7c6-a5f4e3d2c1b0",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "dialplan_uuid": "2c3d4e5f-6a7b-4c8d-9e0f-1a2b3c4d5e6f",
    "destination_type": "inbound",
    "destination_context": "public",
    "destination_number_regex": "^\\+(15105550100)$",
    "insert_date": "2026-11-27 20:10:02.660000+00",
    "update_date": null,
    "destination_number": "+15105550100",
    "destination_prefix": null,
    "destination_caller_id_name": null,
    "destination_caller_id_number": null,
    "destination_cid_name_prefix": null,
    "destination_hold_music": null,
    "destination_record": false,
    "destination_accountcode": null,
    "destination_order": "100",
    "destination_enabled": true,
    "destination_description": "Main line",
    "destination_actions": [
      {"destination_app": "transfer", "destination_data": "6000 XML store.pbx.example.com"}
    ]
  }
}
```

### Update

Send the number somewhere else:

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/destinations/e4d3c2b1-a09f-4e8d-b7c6-a5f4e3d2c1b0?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"destination_actions": [{"destination_app": "transfer", "destination_data": "101 XML store.pbx.example.com"}]}'
```

An update rebuilds the number's dialplan from the API's fields. Options set
on the destination in the GUI that the API does not handle (provider,
carrier, the usage flags) are dropped from the dialplan by an API update.

### Delete

`204`. Removes the destination and its dialplan.

---

## Ring groups

An extension number that rings a list of destinations. Permission prefix:
`ring_group_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/ring_groups` | `ring_group_view` |
| `GET` | `/v1/ring_groups/{uuid}` | `ring_group_view` |
| `POST` | `/v1/ring_groups` | `ring_group_add` (and `ring_group_destination_add`) |
| `PUT`/`PATCH` | `/v1/ring_groups/{uuid}` | `ring_group_edit` (and `ring_group_destination_add`, `ring_group_destination_delete` to replace destinations) |
| `DELETE` | `/v1/ring_groups/{uuid}` | `ring_group_delete` |

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `ring_group_name` | string | | Required on create |
| `ring_group_extension` | string | | Required on create. Digits, `*` and `#`. Must not be an extension, alias or other ring group in the domain. |
| `ring_group_strategy` | string | | `simultaneous`, `sequence`, `enterprise`, `rollover` or `random`. Default `enterprise`. |
| `ring_group_call_timeout` | integer | | Seconds. Default `30`. |
| `ring_group_caller_id_name`, `ring_group_caller_id_number` | string | same as field name | |
| `ring_group_cid_name_prefix`, `ring_group_cid_number_prefix` | string | same as field name | |
| `ring_group_ringback` | string | | Default from settings |
| `ring_group_greeting` | string | | A recording, phrase or sound played to the caller first |
| `ring_group_distinctive_ring` | string | | |
| `ring_group_exit_key` | string | `ring_group_exit_key` | One digit, `*` or `#` |
| `ring_group_call_screen_enabled` | boolean | `ring_group_call_screen_enabled` | |
| `ring_group_call_forward_enabled`, `ring_group_follow_me_enabled` | boolean | | Honour the destinations' own call forward and follow me |
| `ring_group_forward_enabled` | boolean | `ring_group_forward` | Forward all calls to the group. Forced to `false` when the destination is empty. |
| `ring_group_forward_destination` | string | `ring_group_forward` | Digits, `+`, `*` and `#` |
| `ring_group_forward_toll_allow` | string | `ring_group_forward_toll_allow` | |
| `ring_group_missed_call_app` | string | `ring_group_missed_call` | `email` or `text`; send together with the data field. Empty clears both. |
| `ring_group_missed_call_data` | string | `ring_group_missed_call` | Email addresses separated by commas, or a phone number |
| `user_uuids` | list | | UUIDs of [users](#users) in the domain who may manage the group in the GUI |
| `ring_group_enabled` | boolean | | Default `true` |
| `ring_group_description` | string | | |
| `timeout_action` | string | | Write-only. Where the call goes when nobody answers, as `app:data`; see below. `null` clears it. |
| `destinations` | list | | See below |

Read-only: `ring_group_uuid`, `domain_uuid`, `dialplan_uuid`,
`ring_group_context`, `ring_group_timeout_app`, `ring_group_timeout_data`
(the stored form of `timeout_action`), `insert_date`, `update_date`.

`timeout_action` must be a destination FusionPBX offers for the domain, in
the same form the GUI uses, for example
`"transfer:101 XML store.pbx.example.com"` for extension 101 or
`"transfer:*99101 XML store.pbx.example.com"` for the voicemail box of 101.
The target must already exist.

### Destination fields

Each entry of `destinations`:

| Field | Type | Notes |
| --- | --- | --- |
| `destination_number` | string | Required. Digits, `+`, `*` and `#`. Usually an extension; an outside number also works. |
| `destination_delay` | integer | Seconds before this destination starts ringing. Default `0`. |
| `destination_timeout` | integer | Seconds it rings. Default `30`. |
| `destination_prompt` | boolean | Ask the person answering to confirm. Default `false`. |
| `destination_enabled` | boolean | Default `true` |
| `destination_description` | string | |

In responses each destination also has `ring_group_destination_uuid`.

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/ring_groups?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "ring_group_name": "Main",
    "ring_group_extension": "6000",
    "ring_group_strategy": "simultaneous",
    "ring_group_call_timeout": 25,
    "timeout_action": "transfer:*99101 XML store.pbx.example.com",
    "destinations": [
      {"destination_number": "101"},
      {"destination_number": "102", "destination_delay": 10}
    ]
  }'
```

`201`

```json
{
  "data": {
    "ring_group_uuid": "3f8e2d1c-6b5a-4978-8f6e-5d4c3b2a1f0e",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "dialplan_uuid": "b7a6c5d4-e3f2-4a1b-9c8d-7e6f5a4b3c2d",
    "ring_group_context": "store.pbx.example.com",
    "ring_group_timeout_app": "transfer",
    "ring_group_timeout_data": "*99101 XML store.pbx.example.com",
    "insert_date": "2026-11-27 20:07:45.310000+00",
    "update_date": null,
    "ring_group_name": "Main",
    "ring_group_extension": "6000",
    "ring_group_strategy": "simultaneous",
    "ring_group_call_timeout": "25",
    "ring_group_caller_id_name": null,
    "ring_group_caller_id_number": null,
    "ring_group_cid_name_prefix": null,
    "ring_group_cid_number_prefix": null,
    "ring_group_ringback": null,
    "ring_group_enabled": true,
    "ring_group_description": null,
    "destinations": [
      {
        "ring_group_destination_uuid": "1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d",
        "destination_number": "101",
        "destination_delay": "0",
        "destination_timeout": "30",
        "destination_prompt": false,
        "destination_enabled": true,
        "destination_description": null
      },
      {
        "ring_group_destination_uuid": "6d5c4b3a-2f1e-4d0c-9b8a-7f6e5d4c3b2a",
        "destination_number": "102",
        "destination_delay": "10",
        "destination_timeout": "30",
        "destination_prompt": false,
        "destination_enabled": true,
        "destination_description": null
      }
    ]
  }
}
```

### Update

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/ring_groups/3f8e2d1c-6b5a-4978-8f6e-5d4c3b2a1f0e?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"destinations": [{"destination_number": "101"}, {"destination_number": "102"}, {"destination_number": "103"}]}'
```

### Delete

`204`. Removes the ring group with its destinations, user assignments and
dialplan. Inbound destinations that still transfer to its number are not
changed.

---

## IVR menus

An auto attendant: an extension number that plays a greeting and sends the
caller on according to the digits they press. Permission prefix: `ivr_menu_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/ivr_menus` | `ivr_menu_view` |
| `GET` | `/v1/ivr_menus/{uuid}` | `ivr_menu_view` |
| `POST` | `/v1/ivr_menus` | `ivr_menu_add` (and `ivr_menu_option_add` when options are sent) |
| `PUT`/`PATCH` | `/v1/ivr_menus/{uuid}` | `ivr_menu_edit` (and `ivr_menu_option_delete`, `ivr_menu_option_add` to replace options) |
| `DELETE` | `/v1/ivr_menus/{uuid}` | `ivr_menu_delete` |

The list accepts `search`, which matches the name, extension and description.

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `ivr_menu_name` | string | | Required on create |
| `ivr_menu_extension` | string | | Required on create. Digits only. Must not be an extension, alias, ring group, call flow or other IVR menu in the domain. |
| `ivr_menu_parent_uuid` | string | | An IVR menu in the domain that this menu is a sub menu of. Not the menu itself or one of its own sub menus. `null` clears it. |
| `language` | string | | `language/dialect/voice` of an installed set of sounds, for example `en/us/callie`. `null` clears it. Default none. |
| `ivr_menu_greet_long` | string | | Played when the caller enters the menu; see Sounds below |
| `ivr_menu_greet_short` | string | | Played when the menu repeats. The long greeting is used when empty. |
| `ivr_menu_invalid_sound` | string | | Played after a wrong digit; see Sounds below |
| `ivr_menu_exit_sound` | string | | Played when the caller leaves the menu; see Sounds below |
| `ivr_menu_timeout` | integer | | Milliseconds to wait for a digit. At least `1`. Default `3000`. |
| `ivr_menu_inter_digit_timeout` | integer | | Milliseconds between digits. At least `1`. Default from the `ivr_menu` > `inter_digit_timeout` setting, else `2000`. |
| `ivr_menu_max_failures` | integer | | Wrong digits allowed. Default from the `ivr_menu` > `max_failures` setting, else `1`. |
| `ivr_menu_max_timeouts` | integer | | Timeouts allowed. Default from the `ivr_menu` > `max_timeouts` setting, else `1`. |
| `ivr_menu_digit_len` | integer | | Most digits the caller can enter. At least `1`. Default `5`. |
| `ivr_menu_direct_dial` | boolean | | Let callers dial an extension number from the menu. Default `false`. |
| `ivr_menu_ringback` | string | | What the caller hears while a transfer rings, for example `${us-ring}` or `local_stream://default`. Must be a ringback FusionPBX offers. Default from the `ivr_menu` > `default_ringback` setting. |
| `ivr_menu_cid_prefix` | string | | Put in front of the caller ID name, followed by `#` |
| `exit_action` | string | | Where the call goes when the caller leaves the menu without choosing, as `app:data`; see below. `null` clears it. |
| `ivr_menu_pin_number` | string | | Digits. Only returned to users with `ivr_menu_edit`. |
| `ivr_menu_confirm_attempts` | integer | | At least `1`. Default from the `ivr_menu` > `confirm_attempts` setting, else `1`. |
| `ivr_menu_confirm_macro` | string | | Letters, digits, `.`, `-` and `_` |
| `ivr_menu_confirm_key` | string | | One digit, `*` or `#` |
| `ivr_menu_tts_engine`, `ivr_menu_tts_voice` | string | | Letters, digits, `.`, `-` and `_`. Default `flite` and `rms`. |
| `ivr_menu_context` | string | `ivr_menu_context` | Default the domain name |
| `ivr_menu_enabled` | boolean | | Default `true` |
| `ivr_menu_description` | string | | |
| `options` | list | | See below |

Read-only: `ivr_menu_uuid`, `domain_uuid`, `dialplan_uuid`,
`ivr_menu_language`, `ivr_menu_dialect`, `ivr_menu_voice` (the stored form of
`language`), `ivr_menu_exit_app`, `ivr_menu_exit_data` (the stored form of
`exit_action`), `insert_date`, `update_date`.

`exit_action` must be a destination FusionPBX offers for the domain, in the
same form the GUI uses, for example
`"transfer:101 XML store.pbx.example.com"`. The target must already exist.

### Sounds

`ivr_menu_greet_long`, `ivr_menu_greet_short`, `ivr_menu_invalid_sound` and
`ivr_menu_exit_sound` name something that already exists; the API does not
upload or create audio:

- a recording of the domain, by its file name (`main_greeting.wav`);
- a phrase of the domain, as `phrase:<phrase uuid>`;
- for the invalid and exit sounds, a sound file of the switch, for example
  `ivr/ivr-that_was_an_invalid_entry.wav`.

Users with the `ivr_menu_audio_edit` permission may set other values, as in
the GUI, for example `say:Welcome` or a sound file as greeting. These are
limited to letters, digits, spaces and `_ - . , : ; / % ( ) = + @ ! ? ' * #`,
without `..`; they are not checked to exist.

### Option fields

Each entry of `options`:

| Field | Type | Notes |
| --- | --- | --- |
| `ivr_menu_option_digits` | string | Required. What the caller presses: digits, `*` and `#`. The same digits may appear more than once; the actions then run in `ivr_menu_option_order`. |
| `action` | string | Required. Where the call goes; see below. |
| `ivr_menu_option_order` | integer | `0` to `999`. Default the position in the list. |
| `ivr_menu_option_description` | string | |
| `ivr_menu_option_enabled` | boolean | Default `true` |

`action` is one of:

| `action` | Meaning |
| --- | --- |
| `"101"` | Transfer to that number in the menu's context |
| `"transfer:101 XML store.pbx.example.com"` | A destination as `app:data`, in the same form as `exit_action` |
| `"menu-sub:<ivr menu uuid>"` | Go to another IVR menu as a sub menu |
| `"menu-top"`, `"menu-back"`, `"menu-exit"` | Go to the first menu, go back one menu, leave the menu |

It must be a destination FusionPBX offers for IVR menus in the domain, and
the target must already exist. In responses each option also has
`ivr_menu_option_uuid` and the stored form `ivr_menu_option_action` and
`ivr_menu_option_param` (for example `menu-exec-app` and
`transfer 101 XML store.pbx.example.com`); these are ignored when sent.

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/ivr_menus?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "ivr_menu_name": "Main Menu",
    "ivr_menu_extension": "500",
    "ivr_menu_greet_long": "main_greeting.wav",
    "language": "en/us/callie",
    "exit_action": "transfer:*99101 XML store.pbx.example.com",
    "options": [
      {"ivr_menu_option_digits": "1", "action": "101", "ivr_menu_option_description": "Sales"},
      {"ivr_menu_option_digits": "2", "action": "transfer:6000 XML store.pbx.example.com"},
      {"ivr_menu_option_digits": "9", "action": "menu-top"}
    ]
  }'
```

`201`

```json
{
  "data": {
    "ivr_menu_uuid": "a98a7f0a-98e4-493f-86da-7f7015c061ab",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "dialplan_uuid": "f19c1055-9f6f-4f76-ad81-42c8e0ed11a5",
    "ivr_menu_language": "en",
    "ivr_menu_dialect": "us",
    "ivr_menu_voice": "callie",
    "ivr_menu_exit_app": "transfer",
    "ivr_menu_exit_data": "*99101 XML store.pbx.example.com",
    "insert_date": "2026-11-27 20:07:45.310000+00",
    "update_date": null,
    "ivr_menu_name": "Main Menu",
    "ivr_menu_extension": "500",
    "ivr_menu_parent_uuid": null,
    "ivr_menu_greet_long": "main_greeting.wav",
    "ivr_menu_greet_short": null,
    "ivr_menu_invalid_sound": null,
    "ivr_menu_exit_sound": null,
    "ivr_menu_pin_number": null,
    "ivr_menu_confirm_macro": null,
    "ivr_menu_confirm_key": null,
    "ivr_menu_tts_engine": "flite",
    "ivr_menu_tts_voice": "rms",
    "ivr_menu_confirm_attempts": "1",
    "ivr_menu_timeout": "3000",
    "ivr_menu_inter_digit_timeout": "2000",
    "ivr_menu_max_failures": "1",
    "ivr_menu_max_timeouts": "1",
    "ivr_menu_digit_len": "5",
    "ivr_menu_direct_dial": false,
    "ivr_menu_ringback": "local_stream://default",
    "ivr_menu_cid_prefix": null,
    "ivr_menu_context": "store.pbx.example.com",
    "ivr_menu_enabled": true,
    "ivr_menu_description": null,
    "language": "en/us/callie",
    "exit_action": "transfer:*99101 XML store.pbx.example.com",
    "options": [
      {
        "ivr_menu_option_uuid": "ced60ea1-9a36-4f3f-8210-900055f49ef8",
        "ivr_menu_option_digits": "1",
        "ivr_menu_option_action": "menu-exec-app",
        "ivr_menu_option_param": "transfer 101 XML store.pbx.example.com",
        "ivr_menu_option_order": "0",
        "ivr_menu_option_description": "Sales",
        "ivr_menu_option_enabled": true,
        "action": "transfer:101 XML store.pbx.example.com"
      },
      {
        "ivr_menu_option_uuid": "5ca43458-0eb0-4155-aab3-33ddc7317242",
        "ivr_menu_option_digits": "2",
        "ivr_menu_option_action": "menu-exec-app",
        "ivr_menu_option_param": "transfer 6000 XML store.pbx.example.com",
        "ivr_menu_option_order": "1",
        "ivr_menu_option_description": null,
        "ivr_menu_option_enabled": true,
        "action": "transfer:6000 XML store.pbx.example.com"
      },
      {
        "ivr_menu_option_uuid": "57e6ce80-c2fb-42a1-9bba-a6d7fb5e2ba2",
        "ivr_menu_option_digits": "9",
        "ivr_menu_option_action": "menu-top",
        "ivr_menu_option_param": null,
        "ivr_menu_option_order": "2",
        "ivr_menu_option_description": null,
        "ivr_menu_option_enabled": true,
        "action": "menu-top"
      }
    ]
  }
}
```

A dialplan entry for the menu's number is created in the menu's context.
`409 limit_reached` when the domain's `limit` > `ivr_menus` setting is
reached, `409 conflict` when the number is in use.

### Update

Only the fields that are sent are changed. If `options` is sent it replaces
all of the menu's options (the options get new uuids); `[]` removes them all.

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/ivr_menus/a98a7f0a-98e4-493f-86da-7f7015c061ab?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"ivr_menu_timeout": 5000, "options": [{"ivr_menu_option_digits": "1", "action": "101"}, {"ivr_menu_option_digits": "0", "action": "transfer:hangup"}]}'
```

The dialplan entry is rebuilt, and the cached dialplan and the cached
configuration of the menu and of its parent menus are cleared, so the change
applies to the next call.

### Delete

`204`. Removes the menu with its options and dialplan. Destinations, other
menus' options and sub menus that still point to it are not changed.

---

## Time conditions

An extension number that sends a call one way during given hours or days and
another way otherwise, with optional holiday presets. Permission prefix:
`time_condition_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/time_conditions` | `time_condition_view` |
| `GET` | `/v1/time_conditions/{uuid}` | `time_condition_view` |
| `POST` | `/v1/time_conditions` | `time_condition_add` |
| `PUT`/`PATCH` | `/v1/time_conditions/{uuid}` | `time_condition_edit` |
| `DELETE` | `/v1/time_conditions/{uuid}` | `time_condition_delete` |

A time condition has no table of its own in FusionPBX: it is a dialplan, and
`{uuid}` is its `dialplan_uuid`. Unlike the other resources the field names
are not column names. `search` matches the name, extension and description.
The list is sorted by extension.

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `name` | string | | Required on create. May not contain `/ < > & "`. |
| `extension` | string | | Required on create. Digits only. Must not be an extension, alias, ring group or the number of another dialplan in the domain (`409`). |
| `order` | integer | | Dialplan order: a multiple of 10 from `300` to `990`. Default `300`. |
| `time_zone` | string | | A time zone name such as `"America/Los_Angeles"` that the call is switched to before the rules are tried. `null` for none (the server's time zone is used). |
| `enabled` | boolean | | Default `true` |
| `description` | string | | |
| `rules` | list | | See below. Replaced as a whole when sent. |
| `presets` | list | | Holiday presets, see below. Replaced as a whole when sent. |
| `default_action` | string | | Where the call goes when no rule or preset matches, as `app:data`. `null` for none. |

At least one of `rules`, `presets` and `default_action` is required.

Read-only: `dialplan_uuid`, `domain_uuid`, `context`, `editable`,
`date_time_zone`, `insert_date`, `update_date`.

Actions (`default_action` and the `action` of a rule or preset) must be a
destination FusionPBX offers for the domain, in the same form the GUI uses,
for example `"transfer:6000 XML store.pbx.example.com"` for ring group 6000
or `"transfer:*99101 XML store.pbx.example.com"` for the voicemail box of
101. The target must already exist.

### Rule fields

Each entry of `rules` is a group of conditions that must all be true, and
where the call then goes. Rules are tried from the lowest group to the
highest and the first that matches wins.

| Field | Type | Notes |
| --- | --- | --- |
| `conditions` | list | Required, at least one. Each variable may be used once in a rule. |
| `action` | string | Required. `app:data`, see above. |
| `group` | integer | Optional. The dialplan detail group, `1` to `998`. When left out the rules get `500`, `505`, `510`... in the order of the list. When set it must be higher than the group of the rule before it, and not a group kept for a holiday preset (`100`, `105`, ... one for each preset of the server). Presets are tried in groups from `100`, so a rule with a group below `100` is tried before the holidays and any other rule after them. |

Each entry of `conditions`:

| Field | Type | Notes |
| --- | --- | --- |
| `variable` | string | One of the variables below |
| `start` | string or integer | Required |
| `stop` | string or integer | End of the range, inclusive. Optional (the condition is then true for the `start` value only), except for `date-time`. |

| `variable` | Values | |
| --- | --- | --- |
| `year` | current year - 5 to current year + 10 | |
| `mon` | `1` to `12` | Month |
| `mday` | `1` to `31` | Day of the month |
| `wday` | `1` to `7` | Day of the week, `1` is Sunday |
| `week` | `1` to `53` | Week of the year |
| `mweek` | `1` to `5` | Week of the month |
| `hour` | `0` to `23` | |
| `time-of-day` | `"00:00"` to `"23:59"` | 24 hour `HH:MM` |
| `date-time` | `"YYYY-MM-DD HH:MM"` | 24 hour, in the time zone given by `date_time_zone` |

These are the variables the GUI offers. As in the GUI, `time-of-day` is
stored as the FreeSWITCH `minute-of-day` attribute (`"09:00"` to `"17:00"`
becomes `541-1020`); `minute-of-day`, `minute` and `yday` cannot be set
directly. A range may wrap around, for example `wday` `7` to `1`.

`date_time_zone` tells in which time zone `date-time` values are sent and
returned: the domain's time zone setting when the server's own time zone is
UTC (they are then stored in UTC, as the GUI does), otherwise the server's
time zone. A time that does not exist in that zone (in the hour skipped when
daylight saving starts) is rejected.

### Presets

Holiday presets come from the server's settings (`time_conditions > region`
and `time_conditions > preset_<region>`); a name that is not in them is
rejected with the list of valid names. Each entry of `presets`:

| Field | Type | Notes |
| --- | --- | --- |
| `name` | string | Required, for example `"christmas_day"`. Once per time condition. |
| `action` | string | Where calls go on that day. When left out, `default_action` is used and stored as the preset's action; one of the two is required. |
| `conditions` | list | Read-only: the preset's conditions from the settings. They cannot be changed; if sent they must be the same. For other dates add a rule. |

Presets are returned in the order of the settings, not the order sent.

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/time_conditions?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "name": "Business Hours",
    "extension": "7000",
    "time_zone": "America/Los_Angeles",
    "rules": [
      {
        "conditions": [
          {"variable": "wday", "start": "2", "stop": "6"},
          {"variable": "time-of-day", "start": "09:00", "stop": "17:00"}
        ],
        "action": "transfer:6000 XML store.pbx.example.com"
      }
    ],
    "presets": [{"name": "christmas_day"}],
    "default_action": "transfer:*99101 XML store.pbx.example.com"
  }'
```

`201`

```json
{
  "data": {
    "dialplan_uuid": "5c0d6f3e-2b1a-4c7d-8e9f-0a1b2c3d4e5f",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "name": "Business Hours",
    "extension": "7000",
    "context": "store.pbx.example.com",
    "order": "300",
    "time_zone": "America/Los_Angeles",
    "enabled": true,
    "description": null,
    "rules": [
      {
        "group": 500,
        "conditions": [
          {"variable": "wday", "start": "2", "stop": "6"},
          {"variable": "time-of-day", "start": "09:00", "stop": "17:00"}
        ],
        "action": "transfer:6000 XML store.pbx.example.com"
      }
    ],
    "presets": [
      {
        "name": "christmas_day",
        "conditions": [
          {"variable": "mday", "start": "25", "stop": null},
          {"variable": "mon", "start": "12", "stop": null}
        ],
        "action": "transfer:*99101 XML store.pbx.example.com"
      }
    ],
    "default_action": "transfer:*99101 XML store.pbx.example.com",
    "editable": true,
    "date_time_zone": "America/Los_Angeles",
    "insert_date": "2026-11-27 20:31:02.118000+00",
    "update_date": null
  }
}
```

### Update

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/time_conditions/5c0d6f3e-2b1a-4c7d-8e9f-0a1b2c3d4e5f?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"default_action": "transfer:6000 XML store.pbx.example.com"}'
```

Only the fields that are sent change; `rules` and `presets` are each replaced
as a whole when sent and kept when left out. Rules and presets that are kept
are not validated again, so a kept action whose target has since been
deleted stays as it is. As in the GUI, every update deletes the dialplan's
details and writes them again.

A time condition made in the GUI is read back from its dialplan details. If
they hold something this API would not write back exactly (details added or
changed in the Dialplan Manager, a preset with changed conditions, a preset
of another region, a disabled detail, a condition variable or value the GUI
does not offer) it is returned with `"editable": false`, showing what could
be read, and an update gives `409` `unsupported`. It can still be deleted.

A rule whose conditions are the same as a holiday preset's stays a rule
here; the GUI shows it as that preset when the time condition is opened
there, and stores it as the preset when it is saved there.

### Delete

`204`. Removes the dialplan and its details. Destinations, ring groups or
IVR menus that still transfer to its number are not changed.

---

## Call flows

An extension number that sends calls to one of two destinations, such as day
and night mode. Dialing the feature code switches between the two. Permission
prefix: `call_flow_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/call_flows` | `call_flow_view` |
| `GET` | `/v1/call_flows/{uuid}` | `call_flow_view` |
| `POST` | `/v1/call_flows` | `call_flow_add` |
| `PUT`/`PATCH` | `/v1/call_flows/{uuid}` | `call_flow_edit` |
| `DELETE` | `/v1/call_flows/{uuid}` | `call_flow_delete` |

The list accepts `search`, which matches the name, extension, feature code
and description.

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `call_flow_name` | string | | Required on create |
| `call_flow_extension` | string | | Required on create. Digits, `*` and `#`. Must not be an extension, alias, ring group, IVR menu or the number or feature code of another call flow in the domain. |
| `call_flow_feature_code` | string | | Dialed to switch the status, for example `*30`. Digits, `*` and `#`, optionally after `flow+`. Unique in the same way as the extension, and different from it. Phones can watch `flow+<feature code>` with a BLF key. |
| `call_flow_status` | boolean | | `true`: calls go to `destination`. `false`: calls go to `alternate_destination`. Default `true`. |
| `call_flow_pin_number` | string | | Digits. Asked for before the status is switched. Only returned to users with `call_flow_edit`. |
| `call_flow_label` | string | | Name of the `true` status, for example `Day` |
| `call_flow_sound` | string | | Played when the status is switched to `true`; see below |
| `destination` | string | | Required on create. Where calls go while the status is `true`, as `app:data`; see below. |
| `call_flow_alternate_label` | string | | Name of the `false` status, for example `Night` |
| `call_flow_alternate_sound` | string | | Played when the status is switched to `false`; see below |
| `alternate_destination` | string | | Where calls go while the status is `false`, as `app:data`. `null` clears it. |
| `call_flow_context` | string | `call_flow_context` | Default the domain name |
| `call_flow_enabled` | boolean | | Default `true` |
| `call_flow_description` | string | | |

Read-only: `call_flow_uuid`, `domain_uuid`, `dialplan_uuid`, `call_flow_app`,
`call_flow_data` (the stored form of `destination`),
`call_flow_alternate_app`, `call_flow_alternate_data` (the stored form of
`alternate_destination`), `insert_date`, `update_date`.

`destination` and `alternate_destination` must be destinations FusionPBX
offers for the domain, in the same form the GUI uses, for example
`"transfer:6000 XML store.pbx.example.com"` for ring group 6000 or
`"transfer:*99101 XML store.pbx.example.com"` for the voicemail box of 101.
The target must already exist.

`call_flow_sound` and `call_flow_alternate_sound` name something that already
exists: a recording of the domain by its file name, a phrase of the domain as
`phrase:<phrase uuid>`, or a sound file of the switch such as
`ivr/ivr-day_mode.wav`. Other values are rejected.

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/call_flows?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "call_flow_name": "Day Night",
    "call_flow_extension": "30",
    "call_flow_feature_code": "*30",
    "call_flow_label": "Day",
    "call_flow_sound": "ivr/ivr-day_mode.wav",
    "destination": "transfer:6000 XML store.pbx.example.com",
    "call_flow_alternate_label": "Night",
    "call_flow_alternate_sound": "ivr/ivr-night_mode.wav",
    "alternate_destination": "transfer:*99101 XML store.pbx.example.com"
  }'
```

`201`

```json
{
  "data": {
    "call_flow_uuid": "6efcb8db-c0cb-4506-8867-66651b849c61",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "dialplan_uuid": "dec000c9-09d9-4469-8a0f-9ca8620fdc8b",
    "call_flow_app": "transfer",
    "call_flow_data": "6000 XML store.pbx.example.com",
    "call_flow_alternate_app": "transfer",
    "call_flow_alternate_data": "*99101 XML store.pbx.example.com",
    "insert_date": "2026-11-27 20:07:45.310000+00",
    "update_date": null,
    "call_flow_name": "Day Night",
    "call_flow_extension": "30",
    "call_flow_feature_code": "*30",
    "call_flow_status": true,
    "call_flow_pin_number": null,
    "call_flow_label": "Day",
    "call_flow_sound": "ivr/ivr-day_mode.wav",
    "call_flow_alternate_label": "Night",
    "call_flow_alternate_sound": "ivr/ivr-night_mode.wav",
    "call_flow_context": "store.pbx.example.com",
    "call_flow_enabled": true,
    "call_flow_description": null,
    "destination": "transfer:6000 XML store.pbx.example.com",
    "alternate_destination": "transfer:*99101 XML store.pbx.example.com"
  }
}
```

A dialplan entry for the extension and the feature code is created in the
call flow's context. `409 conflict` when the extension or the feature code is
in use.

### Update

Only the fields that are sent are changed. To switch to night mode:

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/call_flows/6efcb8db-c0cb-4506-8867-66651b849c61?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"call_flow_status": false}'
```

The dialplan entry is rebuilt and the cached dialplan is cleared. When the
call flow has a feature code, every create and update also sends the presence
event that sets the BLF lamp of phones watching `flow+<feature code>`, as the
GUI does. The status can also be changed from a phone with the feature code,
so read it before relying on it.

### Delete

`204`. Removes the call flow with its dialplan. Destinations that still
transfer to its number are not changed.

---

## Fax servers

A virtual fax machine: an extension number that receives faxes, stores them
and sends them on by email. Resource name `fax`. Permission prefix:
`fax_extension_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/fax` | `fax_extension_view` |
| `GET` | `/v1/fax/{uuid}` | `fax_extension_view` |
| `POST` | `/v1/fax` | `fax_extension_add` (and `fax_extension`, needed to set the number) |
| `PUT`/`PATCH` | `/v1/fax/{uuid}` | `fax_extension_edit` |
| `DELETE` | `/v1/fax/{uuid}` | `fax_extension_delete` |

As in the GUI, a user without `fax_extension_view_domain` (or
`fax_extension_view_all`) only sees, and can only change, the fax servers
they are assigned to; any other uuid gives `404`. The API does not assign
users to fax servers.

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `fax_name` | string | | Required on create. At most 30 characters. Spaces are stored as dashes, as the GUI does. |
| `fax_extension` | string | `fax_extension` | Required on create. Digits only, at most 15. Must not be an extension, alias, ring group or the number of another fax server in the domain. |
| `fax_destination_number` | string | `fax_destination_number` | The number the dialplan answers on. Digits only. Default: the fax extension. Same uniqueness rule. |
| `accountcode` | string | `fax_accountcode` | At most 80 characters: letters, digits, `.`, `_`, `@`, `-` |
| `fax_prefix` | string | `fax_prefix` | Dialed before outbound fax numbers. At most 12 characters: digits, `+`, `*`, `#`. |
| `fax_email` | string or list | `fax_email` | Where received faxes are sent. One or more addresses; a list is stored as a comma-separated string. |
| `fax_file` | string | `fax_email` | `attach` or `link`. Default `attach`. |
| `fax_email_confirmation` | string or list | `fax_email_confirmation` | Where send confirmations go. Same form as `fax_email`. |
| `fax_caller_id_name` | string | `fax_caller_id_name` | At most 40 characters. No quotes, brackets, `|`, `,`, `;`, `$` or `\`. |
| `fax_caller_id_number` | string | `fax_caller_id_number` | At most 20 digits, optional leading `+` |
| `fax_forward_number` | string | `fax_forward_number` | At most 20 characters: digits, `+`, `*`, `#`. Spaces and dashes are removed. `null` clears it. |
| `fax_toll_allow` | string | `fax_toll_allow` | At most 20 characters: letters, digits, `_`, `-`, `,` |
| `fax_send_channels` | integer | `fax_send_channels` | Outbound faxes sent at the same time. 1 or more. Default `10`. |
| `fax_description` | string | | |

Read-only: `fax_uuid`, `domain_uuid`, `dialplan_uuid`, `insert_date`,
`update_date`.

Not part of this resource: sending faxes, the fax queue, fax files and logs,
user assignments, and the email-to-fax connection settings
(`fax_email_connection_*`, `fax_email_inbound_subject_tag`,
`fax_email_outbound_*`). Those columns are never returned and are rejected
as unknown fields. There is no limit setting for fax servers.

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/fax?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "fax_name": "Front Office",
    "fax_extension": "300",
    "fax_email": ["office@example.com", "owner@example.com"],
    "fax_caller_id_name": "Example Store",
    "fax_caller_id_number": "+15105550100"
  }'
```

`201`

```json
{
  "data": {
    "fax_uuid": "5b0d6d0e-2f0c-4d0b-8a52-6d5f1c6e7a90",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "dialplan_uuid": "0e9d8c7b-6a5f-4e4d-8c3b-2a1f0e9d8c7b",
    "insert_date": "2026-11-27 20:07:45.310000+00",
    "update_date": null,
    "fax_name": "Front-Office",
    "fax_extension": "300",
    "accountcode": null,
    "fax_destination_number": "300",
    "fax_prefix": null,
    "fax_email": "office@example.com,owner@example.com",
    "fax_file": "attach",
    "fax_email_confirmation": null,
    "fax_caller_id_name": "Example Store",
    "fax_caller_id_number": "+15105550100",
    "fax_forward_number": null,
    "fax_toll_allow": null,
    "fax_send_channels": "10",
    "fax_description": null
  }
}
```

Creating a fax server also creates its dialplan (order 40, in the domain's
context) and the directories `<switch storage>/fax/<domain>/<fax_extension>/`
`inbox`, `sent` and `temp`, and clears the dialplan cache. To receive faxes
from outside, point an inbound destination at the fax number
(`"transfer:300 XML <domain>"`).

### Update

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/fax/5b0d6d0e-2f0c-4d0b-8a52-6d5f1c6e7a90?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"fax_email": "faxes@example.com", "fax_forward_number": "+15105550111"}'
```

The dialplan is rebuilt on every update. Changing `fax_extension` creates the
directories for the new number; the old directories and the faxes in them are
not moved.

### Delete

`204`. Removes the fax server with its user assignments, fax file and log
records, the stored fax files of those records (only files inside the
domain's fax directory) and its dialplan. The directories themselves are
left in place, and queued faxes are not touched.

---

## Conferences

A simple conference room: an extension number that puts every caller in the
same room, with an optional PIN. Permission prefix: `conference_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/conferences` | `conference_view` |
| `GET` | `/v1/conferences/{uuid}` | `conference_view` |
| `POST` | `/v1/conferences` | `conference_add` |
| `PUT`/`PATCH` | `/v1/conferences/{uuid}` | `conference_edit` |
| `DELETE` | `/v1/conferences/{uuid}` | `conference_delete` |

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `conference_name` | string | | Required on create. Letters, digits, spaces and dashes. |
| `conference_extension` | string | | Required on create. Digits only. Must not be an extension, alias, ring group or other conference in the domain. |
| `conference_pin_number` | string | | Digits. `null` for no PIN. Only returned to users with `conference_edit`. |
| `conference_profile` | string | | Name of an enabled conference profile (not `sla`). Default `default`. |
| `conference_flags` | string | | Conference member flags separated by `|`, for example `mute|deaf` |
| `conference_email_address` | string | `conference_email_address` | One email address |
| `conference_account_code` | string | `conference_account_code` | Letters, digits, `.`, `_`, `@`, `-` |
| `conference_order` | integer | | 0 to 999. Default `0`. Stored only; the dialplan order is always 333, as in the GUI. |
| `conference_context` | string | `conference_context` | Dialplan context. Default: the domain name. |
| `conference_enabled` | boolean | | Default `true` |
| `conference_description` | string | | |

Read-only: `conference_uuid`, `domain_uuid`, `dialplan_uuid`, `insert_date`,
`update_date`.

Users assigned to a conference are not part of this resource. There is no
limit setting for conferences.

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/conferences?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "conference_name": "Sales",
    "conference_extension": "200",
    "conference_pin_number": "4821",
    "conference_description": "Weekly sales call"
  }'
```

`201`

```json
{
  "data": {
    "conference_uuid": "c2d3e4f5-a6b7-4c8d-9e0f-1a2b3c4d5e6f",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "dialplan_uuid": "9f8e7d6c-5b4a-4392-8170-6f5e4d3c2b1a",
    "insert_date": "2026-11-27 20:07:45.310000+00",
    "update_date": null,
    "conference_name": "Sales",
    "conference_extension": "200",
    "conference_pin_number": "4821",
    "conference_profile": "default",
    "conference_flags": null,
    "conference_email_address": null,
    "conference_account_code": null,
    "conference_order": "0",
    "conference_context": "store.pbx.example.com",
    "conference_enabled": true,
    "conference_description": "Weekly sales call"
  }
}
```

`conference_pin_number` is left out of every response, including this one,
when the user does not have `conference_edit`.

Creating a conference also creates its dialplan and clears the dialplan
cache.

### Update

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/conferences/c2d3e4f5-a6b7-4c8d-9e0f-1a2b3c4d5e6f?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"conference_pin_number": null, "conference_flags": "mute"}'
```

The dialplan is rebuilt on every update. Fields that are not sent keep their
value, including the context.

### Delete

`204`. Removes the conference with its user assignments and dialplan.

---

## Conference centers

An extension number that asks the caller for a PIN and puts them in the
conference room the PIN belongs to. The rooms are a separate resource, see
[Conference rooms](#conference-rooms). Permission prefix:
`conference_center_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/conference_centers` | `conference_center_view` |
| `GET` | `/v1/conference_centers/{uuid}` | `conference_center_view` |
| `POST` | `/v1/conference_centers` | `conference_center_add` |
| `PUT`/`PATCH` | `/v1/conference_centers/{uuid}` | `conference_center_edit` |
| `DELETE` | `/v1/conference_centers/{uuid}` | `conference_center_delete` |

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `conference_center_name` | string | | Required on create |
| `conference_center_extension` | string | | Required on create. Digits only. Must not be an extension, alias, ring group or other conference center in the domain. |
| `conference_center_greeting` | string | | What is played to ask for the PIN. Must be a value the GUI offers for the domain: a recording (full path of the file), a phrase (`phrase:<uuid>`) or a sound file (for example `conference/conf-pin.wav`). Empty for the default prompt. |
| `conference_center_pin_length` | integer | | 1 to 20. Default `9`. Minimum length of room PINs and the length of generated ones. With 2 or 3 the PIN can also be dialed straight after the number. |
| `conference_center_enabled` | boolean | | Default `true` |
| `conference_center_description` | string | | |

Read-only: `conference_center_uuid`, `domain_uuid`, `dialplan_uuid`,
`insert_date`, `update_date`.

Conference sessions and recordings are not part of the API. There is no
limit setting for conference centers.

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/conference_centers?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "conference_center_name": "Meetings",
    "conference_center_extension": "250",
    "conference_center_pin_length": 6
  }'
```

`201`

```json
{
  "data": {
    "conference_center_uuid": "a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "dialplan_uuid": "4d3c2b1a-0f9e-4d8c-b7a6-5f4e3d2c1b0a",
    "insert_date": "2026-11-27 20:07:45.310000+00",
    "update_date": null,
    "conference_center_name": "Meetings",
    "conference_center_extension": "250",
    "conference_center_greeting": null,
    "conference_center_pin_length": "6",
    "conference_center_enabled": true,
    "conference_center_description": null
  }
}
```

Creating a conference center also creates its dialplan and clears the
dialplan cache. Add at least one room before the number is useful.

### Update

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/conference_centers/a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"conference_center_enabled": false}'
```

The dialplan is rebuilt on every update. Changing the PIN length does not
change the PINs of existing rooms.

### Delete

`204`. Removes the conference center and its dialplan. A conference center
that still has rooms is refused with `409 conflict`; delete the rooms or
move them to another conference center first.

---

## Conference rooms

A room of a conference center. Callers dial the conference center's number
and enter the room's moderator or participant PIN. Permission prefix:
`conference_room_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/conference_rooms` | `conference_room_view` |
| `GET` | `/v1/conference_rooms/{uuid}` | `conference_room_view` |
| `POST` | `/v1/conference_rooms` | `conference_room_add` |
| `PUT`/`PATCH` | `/v1/conference_rooms/{uuid}` | `conference_room_edit` |
| `DELETE` | `/v1/conference_rooms/{uuid}` | `conference_room_delete` |

The list also takes `?conference_center_uuid=<uuid>` to return the rooms of
one conference center.

As in the GUI, a user without `conference_room_view_all` only sees, and can
only change, the rooms they are assigned to; any other uuid gives `404`.
The user who creates a room is assigned to it. The API does not otherwise
manage room users.

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `conference_center_uuid` | string | | Required on create. A conference center in the domain. |
| `conference_room_name` | string | | |
| `moderator_pin`, `participant_pin` | string | | Digits, at most 30. Generated with the conference center's PIN length when not sent or sent empty. See below. Only returned to users with `conference_room_edit`. |
| `profile` | string | `conference_room_profile` | Name of an enabled conference profile (not `sla`). Default `default`. |
| `record` | boolean | `conference_room_record` | Record the conference. Default `false`. |
| `max_members` | integer | `conference_room_max_members` | `0` for no maximum. Default `0`. |
| `start_datetime`, `stop_datetime` | string | | `YYYY-MM-DD HH:MM` in the server's time zone; the room can only be joined between them. `null` for no restriction. |
| `wait_mod` | boolean | `conference_room_wait_mod` | Participants wait for the moderator. Default `true`. |
| `moderator_endconf` | boolean | `conference_room_moderator_endconf` | The conference ends when the moderator leaves. Default `false`. |
| `announce_name` | boolean | `conference_room_announce_name` | Default `true` |
| `announce_count` | boolean | `conference_room_announce_count` | Default `true` |
| `announce_recording` | boolean | `conference_room_announce_recording` | Default `true` |
| `mute` | boolean | `conference_room_mute` | Participants join muted. Default `false`. |
| `sounds` | boolean | `conference_room_sounds` | Play enter and exit sounds. Default `false`. |
| `email_address` | string | `conference_room_email_address` | One email address |
| `account_code` | string | `conference_room_account_code` | Letters, digits, `.`, `_`, `@`, `-` |
| `enabled` | boolean | `conference_room_enabled` | Default `true` |
| `description` | string | | |

Read-only: `conference_room_uuid`, `domain_uuid`, `created`, `created_by`,
`insert_date`, `update_date`.

PIN rules, the same as in the GUI: a PIN must not be the moderator or
participant PIN of any other room in the domain (`409 conflict`), the two
PINs of a room must differ, and each must be at least as long as the
conference center's `conference_center_pin_length` (`422`). The rules are
checked on create and whenever an update sends a PIN.

There is no limit setting for conference rooms.

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/conference_rooms?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "conference_center_uuid": "a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d",
    "conference_room_name": "Board",
    "max_members": 20,
    "record": true
  }'
```

`201`

```json
{
  "data": {
    "conference_room_uuid": "d4c3b2a1-f6e5-4b7a-9d8c-5d4c3b2a1f0e",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "created": "2026-11-27 20:07:45.310000+00",
    "created_by": "2a6f4b1c-8d3e-4f5a-9b7c-1e0d2c3b4a59",
    "insert_date": "2026-11-27 20:07:45.310000+00",
    "update_date": null,
    "conference_center_uuid": "a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d",
    "conference_room_name": "Board",
    "moderator_pin": "<generated>",
    "participant_pin": "<generated>",
    "profile": "default",
    "record": true,
    "max_members": "20",
    "start_datetime": null,
    "stop_datetime": null,
    "wait_mod": true,
    "moderator_endconf": false,
    "announce_name": true,
    "announce_count": true,
    "announce_recording": true,
    "mute": false,
    "sounds": false,
    "email_address": null,
    "account_code": null,
    "enabled": true,
    "description": null
  }
}
```

The response to a create always has both PINs, because they may have been
generated. Every other response leaves `moderator_pin` and `participant_pin`
out when the user does not have `conference_room_edit`.

A room has no dialplan; it can be joined as soon as it is saved.

### Update

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/conference_rooms/d4c3b2a1-f6e5-4b7a-9d8c-5d4c3b2a1f0e?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"participant_pin": "", "wait_mod": false}'
```

Sending a PIN as `""` or `null` replaces it with a generated one. Sending
`conference_center_uuid` moves the room to another conference center.

### Delete

`204`. Removes the room with its user assignments. Conference session
records and recordings are kept.

---

## Call center queues

An extension number that holds callers and offers them to call center agents
(see [Call center agents](#call-center-agents)). Agents are assigned to a
queue with `tiers`. Permission prefix: `call_center_queue_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/call_center_queues` | `call_center_queue_view` (`call_center_tier_view` to see `tiers`) |
| `GET` | `/v1/call_center_queues/{uuid}` | `call_center_queue_view` (`call_center_tier_view` to see `tiers`) |
| `POST` | `/v1/call_center_queues` | `call_center_queue_add` (and `call_center_tier_add` when `tiers` is not empty) |
| `PUT`/`PATCH` | `/v1/call_center_queues/{uuid}` | `call_center_queue_edit` (and `call_center_tier_add`, `call_center_tier_edit`, `call_center_tier_delete` for the tiers that are added, changed or removed) |
| `DELETE` | `/v1/call_center_queues/{uuid}` | `call_center_queue_delete` |

List parameters: `limit`, `offset`, `search` (name, extension, description).

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `queue_name` | string | | Required on create |
| `queue_extension` | string | | Required on create. Digits only. Must not be an extension, alias, ring group or other queue in the domain. |
| `queue_greeting` | string | | A recording file name, `phrase:<phrase uuid>` or a sound file, as the GUI lists them |
| `queue_language`, `queue_dialect`, `queue_voice` | string | | The installed sounds to use, for example `en`, `us`, `callie`. Set all three or none (none plays `en/us/callie`). |
| `queue_strategy` | string | | `ring-all`, `longest-idle-agent`, `round-robin`, `top-down`, `agent-with-least-talk-time`, `agent-with-fewest-calls`, `sequentially-by-agent-order`, `sequentially-by-next-agent-order` or `random`. Default `longest-idle-agent`. |
| `queue_moh_sound` | string | | `$${hold_music}` (default) or a music on hold, recording, ringtone, tone or stream value as the GUI lists them, for example `local_stream://default` |
| `queue_record_enabled` | boolean | | Record the calls. Default `false`. Stored as `queue_record_template`. |
| `queue_limit` | integer | | Maximum number of calls in the queue. Empty or `0` for no limit. |
| `queue_time_base_score` | string | | `system` (default) or `queue` |
| `queue_time_base_score_sec` | integer | | Seconds added to the caller's base score |
| `queue_max_wait_time` | integer | | Seconds. Default `0` (no maximum). |
| `queue_max_wait_time_with_no_agent` | integer | | Seconds. Default `90`. |
| `queue_max_wait_time_with_no_agent_time_reached` | integer | | Seconds. Default `30`. |
| `queue_timeout_action` | string | | Where the call goes when it leaves the queue unanswered, as `app:data`; see below. `null` clears it. |
| `queue_tier_rules_apply` | boolean | | Default `false` |
| `queue_tier_rule_wait_second` | integer | | Default `30` |
| `queue_tier_rule_wait_multiply_level` | boolean | | Default `true` |
| `queue_tier_rule_no_agent_no_wait` | boolean | | Default `true` |
| `queue_discard_abandoned_after` | integer | | Seconds. Default `900`. |
| `queue_abandoned_resume_allowed` | boolean | | Default `false` |
| `queue_cid_prefix` | string | | Put before the caller ID name. `:` becomes `-`; `"`, `@`, `\` and `/` are removed. |
| `queue_outbound_caller_id_name` | string | `call_center_outbound_caller_id_name` | |
| `queue_outbound_caller_id_number` | string | `call_center_outbound_caller_id_number` | |
| `queue_announce_position` | boolean | `call_center_announce_position` | |
| `queue_announce_sound` | string | `call_center_announce_sound` | Full path of a recording of the domain |
| `queue_announce_frequency` | integer | `call_center_announce_frequency` | Seconds |
| `queue_cc_exit_keys` | string | | Keys a caller can press to leave the queue. Digits, `*` and `#`. |
| `queue_email_address` | string | `call_center_email_address` | |
| `queue_context` | string | `call_center_queue_context` | Default the domain name |
| `queue_description` | string | | |
| `tiers` | list | see methods | See below |
| `reload` | boolean | | Write-only. See "Loading the queue". Default `false`. |

Read-only: `call_center_queue_uuid`, `domain_uuid`, `dialplan_uuid`,
`queue_record_template`, `insert_date`, `update_date`.

`queue_timeout_action` must be a destination FusionPBX offers for the domain,
in the same form the GUI uses, for example
`"transfer:101 XML store.pbx.example.com"` for extension 101 or
`"transfer:*99101 XML store.pbx.example.com"` for the voicemail box of 101.
The target must already exist. Unlike the GUI, which silently drops a value
it does not offer, the API answers `422`.

Sound, music and destination values are checked when they are set or
changed; a value that is sent back unchanged is accepted as it is.

### Tier fields

Each entry of `tiers` puts one agent in the queue:

| Field | Type | Notes |
| --- | --- | --- |
| `call_center_agent_uuid` | string | Required. A call center agent of the domain; once per queue. |
| `tier_level` | integer | `0` to `9`. Default `0`. |
| `tier_position` | integer | `0` to `9`. Default `0`. |

In responses each tier also has `call_center_tier_uuid` and `agent_name`.

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/call_center_queues?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "queue_name": "Sales",
    "queue_extension": "400",
    "queue_strategy": "longest-idle-agent",
    "queue_max_wait_time": 300,
    "queue_timeout_action": "transfer:*99101 XML store.pbx.example.com",
    "tiers": [
      {"call_center_agent_uuid": "5c1f7a52-3d0e-4b7c-9f55-2a8d6e1b4c90", "tier_level": 1, "tier_position": 1}
    ]
  }'
```

`201`

```json
{
  "data": {
    "call_center_queue_uuid": "0d9c8b7a-6f5e-4d3c-8b2a-1f0e9d8c7b6a",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "dialplan_uuid": "c4b3a291-8f7e-4d6c-9b5a-4e3d2c1b0a9f",
    "queue_record_template": null,
    "insert_date": "2026-11-27 20:07:45.310000+00",
    "update_date": null,
    "queue_name": "Sales",
    "queue_extension": "400",
    "queue_greeting": null,
    "queue_language": null,
    "queue_dialect": null,
    "queue_voice": null,
    "queue_strategy": "longest-idle-agent",
    "queue_moh_sound": "$${hold_music}",
    "queue_limit": null,
    "queue_time_base_score": "system",
    "queue_time_base_score_sec": null,
    "queue_max_wait_time": "300",
    "queue_max_wait_time_with_no_agent": "90",
    "queue_max_wait_time_with_no_agent_time_reached": "30",
    "queue_timeout_action": "transfer:*99101 XML store.pbx.example.com",
    "queue_tier_rules_apply": false,
    "queue_tier_rule_wait_second": "30",
    "queue_tier_rule_wait_multiply_level": true,
    "queue_tier_rule_no_agent_no_wait": true,
    "queue_discard_abandoned_after": "900",
    "queue_abandoned_resume_allowed": false,
    "queue_cid_prefix": null,
    "queue_outbound_caller_id_name": null,
    "queue_outbound_caller_id_number": null,
    "queue_announce_position": false,
    "queue_announce_sound": null,
    "queue_announce_frequency": null,
    "queue_cc_exit_keys": null,
    "queue_email_address": null,
    "queue_context": "store.pbx.example.com",
    "queue_description": null,
    "queue_record_enabled": false,
    "tiers": [
      {
        "call_center_tier_uuid": "9e8d7c6b-5a4f-4e3d-8c2b-1a0f9e8d7c6b",
        "call_center_agent_uuid": "5c1f7a52-3d0e-4b7c-9f55-2a8d6e1b4c90",
        "agent_name": "Alice",
        "tier_level": "1",
        "tier_position": "1"
      }
    ]
  }
}
```

`409 limit_reached` when the domain's `limit > call_center_queues` setting is
reached, `409 conflict` when the number is in use.

Creating a queue also creates its dialplan (order 230, in `queue_context`)
and clears the dialplan and call center configuration caches.

### Update

Only the fields that are sent are changed; the dialplan is rebuilt. If
`tiers` is sent it replaces the whole list: agents no longer in it are
removed from the queue, new ones are added, and the level and position of
the others are updated (their `call_center_tier_uuid` is kept).

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/call_center_queues/0d9c8b7a-6f5e-4d3c-8b2a-1f0e9d8c7b6a?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"queue_strategy": "ring-all", "reload": true}'
```

### Loading the queue

mod_callcenter loads a queue the first time it is called, so a new queue
needs nothing more. A queue that is already loaded keeps its old settings
(strategy, music, wait times, ...) until it is reloaded, the same as in the
GUI where saving a queue does not reload it and there is a separate Reload
button. Send `"reload": true` with a create or update to do what that button
does: `reloadxml`, then `callcenter_config queue load` (create),
`queue reload` (update), or `queue unload` of the old number and
`queue load` of the new one when `queue_extension` changed. Reloading a
queue that has callers waiting can disturb them, which is why it is not
done unasked. `{"reload": true}` on its own is a valid update.

Tier changes do not need a reload: for each removed, added or changed tier
the API sends `callcenter_config tier del`, `tier add`, `tier set level` and
`tier set position` to mod_callcenter. If FreeSWITCH cannot be reached the
change is saved and takes effect when the queue is next loaded.

### Delete

`204`. Unloads the queue from mod_callcenter (`callcenter_config queue
unload`) and removes it with its tiers and dialplan. The agents themselves
are kept. Inbound destinations, IVR menus and other routes that still
transfer to its number are not changed.

---

## Call center agents

A person who takes calls from call center queues. An agent is put in a queue
with the `tiers` of [Call center queues](#call-center-queues). Permission
prefix: `call_center_agent_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/call_center_agents` | `call_center_agent_view` |
| `GET` | `/v1/call_center_agents/{uuid}` | `call_center_agent_view` |
| `POST` | `/v1/call_center_agents` | `call_center_agent_add` |
| `PUT`/`PATCH` | `/v1/call_center_agents/{uuid}` | `call_center_agent_edit` |
| `DELETE` | `/v1/call_center_agents/{uuid}` | `call_center_agent_delete` |

List parameters: `limit`, `offset`, `search` (name, agent id, contact).

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `agent_name` | string | | Required on create |
| `agent_type` | string | | `callback` (default) or `uuid-standby` |
| `agent_call_timeout` | integer | | Seconds the agent's phone rings, 1 or more. Default `20`. |
| `user_uuid` | string | | A user of the domain, or `null`. With the `user_edit` permission the user's status is set to `agent_status` as well, as the GUI does. |
| `agent_id` | string | | Digits. What the agent enters on the phone to log in. Must be unique in the domain. |
| `agent_password` | string | | The agent's PIN. Only returned to users with `call_center_agent_edit`. |
| `agent_contact` | string | | Required on create. Where the agent is called; see below. |
| `agent_status` | string | | `Logged Out`, `Available`, `Available (On Demand)`, `On Break` or `null`. Default `null`. |
| `agent_no_answer_delay_time` | integer | | Seconds. Default `30`. |
| `agent_max_no_answer` | integer | | Default `0` |
| `agent_wrap_up_time` | integer | | Seconds. Default `10`. |
| `agent_reject_delay_time` | integer | | Seconds. Default `90`. |
| `agent_busy_delay_time` | integer | | Seconds, 1 or more. Default `90`. |
| `agent_record` | boolean | | Default `false` |

Read-only: `call_center_agent_uuid`, `domain_uuid`, `insert_date`,
`update_date`.

`agent_contact` must be a contact FusionPBX offers for the domain, in the
form the GUI uses:

- an extension of the domain: `"user/101@store.pbx.example.com"`
- a gateway followed by the number to call:
  `"sofia/gateway/<gateway uuid>/15551234567"`

The extension or gateway must already exist. Contacts with channel
variables in braces (`{...}`) cannot be set through the API. Two things
happen to the value, as in the GUI: any `$` is removed, and when the
`call_center > agent_contact_method` setting is `loopback` it is stored as
`loopback/101/store.pbx.example.com`. A contact that is sent back unchanged
is accepted as it is.

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/call_center_agents?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "agent_name": "Alice",
    "agent_id": "101",
    "agent_password": "4821",
    "agent_contact": "user/101@store.pbx.example.com",
    "agent_status": "Logged Out"
  }'
```

`201`

```json
{
  "data": {
    "call_center_agent_uuid": "5c1f7a52-3d0e-4b7c-9f55-2a8d6e1b4c90",
    "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
    "insert_date": "2026-11-27 20:07:45.310000+00",
    "update_date": null,
    "agent_name": "Alice",
    "agent_type": "callback",
    "agent_call_timeout": "20",
    "user_uuid": null,
    "agent_id": "101",
    "agent_password": "4821",
    "agent_contact": "user/101@store.pbx.example.com",
    "agent_status": "Logged Out",
    "agent_no_answer_delay_time": "30",
    "agent_max_no_answer": "0",
    "agent_wrap_up_time": "10",
    "agent_reject_delay_time": "90",
    "agent_busy_delay_time": "90",
    "agent_record": false
  }
}
```

`409 conflict` when the `agent_id` is used by another agent of the domain.

After saving, the call center configuration cache is cleared and the agent
is sent to mod_callcenter (`callcenter_config agent add`, then `agent set`
for the contact, status, and the delay, no-answer and wrap-up values), so
no reload is needed. The contact mod_callcenter gets has the call timeout
and the domain in front, for example
`{call_timeout=20,sip_invite_domain=store.pbx.example.com}user/101@store.pbx.example.com`;
a gateway contact also gets a "press 1 to accept" prompt. If FreeSWITCH
cannot be reached the agent is saved and is loaded with the configuration
later.

To put the agent in a queue, add it to the queue's `tiers`.

### Update

Only the fields that are sent are changed. The whole agent is sent to
mod_callcenter again, as on create. The user's status is only touched when
`agent_status` or `user_uuid` is sent.

```sh
curl -X PATCH "https://pbx.example.com/app/api/v1/call_center_agents/5c1f7a52-3d0e-4b7c-9f55-2a8d6e1b4c90?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"agent_status": "Available", "agent_wrap_up_time": 15}'
```

### Delete

`204`. Removes the agent from mod_callcenter (`callcenter_config agent
del`) and deletes it together with its tiers, so it also leaves every queue
it was in. This is what the GUI does; the API does not refuse to delete an
agent that is still in a queue.

---

## Call records

Call detail records (CDR) of the current domain. Read-only. Permission
prefix: `xml_cdr_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/call_records` | `xml_cdr_view` |
| `GET` | `/v1/call_records/{uuid}` | `xml_cdr_view` |

`{uuid}` is the record's `xml_cdr_uuid`, which is also the UUID the call's
first channel had while it was live (see [Active calls](#active-calls) and
[Calls](#calls)).

The same rules as the Call Detail Records page apply:

- A user without `xml_cdr_domain` only gets the calls of the enabled
  extensions assigned to them (Accounts > Extensions > Users). With no
  assigned extension the list is empty. Fetching another call gives `404`.
- Without `xml_cdr_b_leg` only the first leg (`leg` = `a`) of each call is
  returned.
- Without `xml_cdr_lose_race`, ring group legs that lost the race are left
  out; without `xml_cdr_cc_agent_leg`, call center agent legs are left out.

### List parameters

All are optional. `search` is not supported, and an unknown parameter gives
`400 invalid_parameter`.

| Parameter | Notes |
| --- | --- |
| `start` | Calls that started at or after this time. ISO 8601: `2026-11-27`, `2026-11-27T09:00:00Z`, `2026-11-27T09:00:00-08:00`. Without an offset the domain's time zone is used. Write `+` as `%2B` in a URL. **Default: 24 hours before `end`, or before now.** |
| `end` | Calls that started at or before this time. Default: no upper bound. |
| `direction` | `inbound`, `outbound` or `local` |
| `extension` | An extension number (or number alias) of the domain; calls assigned to that extension. `400` if there is no such extension. |
| `extension_uuid` | The same by UUID. Not together with `extension`. |
| `caller_id_number` | Exact match; `*` matches any characters (`1916*`). Letters, digits and `+ * # . _ @ -`. |
| `destination_number` | As `caller_id_number` |
| `status` | `answered`, `missed`, `no_answer`, `voicemail`, `cancelled`, `busy` or `failed` |
| `hangup_cause` | Exact hangup cause, for example `NORMAL_CLEARING`, `ORIGINATOR_CANCEL`, `USER_BUSY` |
| `missed` | `true`: missed calls only. `false`: all other calls. |
| `duration_min`, `duration_max` | Seconds, compared with `billsec` (the talk time, as on the GUI page) |
| `order` | `desc` (default, newest first) or `asc`, by `start_stamp` |
| `limit` | 1 to 500, default `50` |
| `offset` | Default `0` |

Filtering on a field needs the permission of that field (see below);
without it the request gives `403`.

### Fields

| Field | Type | Permission | Notes |
| --- | --- | --- | --- |
| `xml_cdr_uuid` | string | | |
| `domain_uuid` | string | | |
| `direction` | string | `xml_cdr_direction` | `inbound`, `outbound`, `local` |
| `leg` | string | | `a` or `b` |
| `extension_uuid`, `extension` | string | `xml_cdr_extension` | The extension the call belongs to; `null` when none (for example an unanswered call to a ring group) or when it has been deleted |
| `caller_id_name`, `caller_id_number` | string | `xml_cdr_caller_id_name`, `xml_cdr_caller_id_number` | |
| `caller_destination` | string | `xml_cdr_caller_destination` | The number the caller dialed |
| `destination_number` | string | `xml_cdr_destination` | Where the call went |
| `start_stamp`, `answer_stamp`, `end_stamp` | timestamp | `xml_cdr_start` | `answer_stamp` is `1970-01-01 00:00:00+00` or `null` when the call was not answered |
| `duration`, `billsec` | string | `xml_cdr_duration` | Seconds: whole call, and from answer to hangup |
| `status` | string | `xml_cdr_status` | See the `status` parameter |
| `missed_call` | boolean | `xml_cdr_status` | `null` counts as not missed |
| `hangup_cause` | string | `xml_cdr_hangup_cause` | |
| `recording` | boolean | `xml_cdr_recording` | Whether the record has a recording. The file itself is not served by the API. |
| `pdd_ms` | string | `xml_cdr_pdd` | Post dial delay in milliseconds |
| `rtp_audio_in_mos` | string | `xml_cdr_mos` | Audio quality score, `null` when there was no audio |
| `read_codec`, `write_codec` | string | `xml_cdr_codecs` | |
| `accountcode` | string | `xml_cdr_account_code` | |
| `bridge_uuid` | string | | The channel this leg was bridged to |

A field whose permission the user lacks is left out of the response.

Not returned: the raw XML/JSON record, the call flow, call logs,
transcripts, and custom `cdr > field` columns. Records in an archive
database (`cdr > archive_database`) are not searched.

### Paging and `meta`

```json
"meta": {"total": 64, "limit": 2, "offset": 0, "total_capped": false, "has_more": true,
         "start": "2026-11-14T00:00:00-08:00", "end": null}
```

- `start` and `end` are the window that was used.
- `total` is counted only up to the `cdr > limit` setting (800 on a stock
  install), as the GUI pages up to that many rows. When the count stops
  there `total_capped` is `true` and the real number is higher.
- `has_more` is exact: `true` when a row exists after this page. Page with
  `offset` until it is `false`, or narrow the window.

### Example

```sh
curl "https://pbx.example.com/app/api/v1/call_records?start=2026-11-26T00:00:00Z&direction=inbound&missed=true&limit=2" \
  -H "Authorization: Bearer $KEY"
```

`200`

```json
{
  "data": [
    {
      "xml_cdr_uuid": "248d2a31-153f-45be-97a9-0427a5b72e5c",
      "domain_uuid": "7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10",
      "direction": "inbound",
      "leg": "a",
      "extension_uuid": null,
      "extension": null,
      "caller_id_name": "JANE DOE",
      "caller_id_number": "19165550123",
      "caller_destination": "+15105550100",
      "destination_number": "6000",
      "start_stamp": "2026-11-26 18:39:07+00",
      "answer_stamp": "1970-01-01 00:00:00+00",
      "end_stamp": "2026-11-26 18:39:10+00",
      "duration": "0",
      "billsec": "0",
      "status": "missed",
      "missed_call": true,
      "hangup_cause": "ORIGINATOR_CANCEL",
      "recording": false,
      "pdd_ms": "40",
      "rtp_audio_in_mos": null,
      "read_codec": "PCMU",
      "write_codec": "PCMU",
      "accountcode": null,
      "bridge_uuid": null
    }
  ],
  "meta": {"total": 1, "limit": 2, "offset": 0, "total_capped": false, "has_more": false,
           "start": "2026-11-26T00:00:00+00:00", "end": null}
}
```

`GET /v1/call_records/{uuid}` returns one record with the same fields. It
does not need a time window.

`POST`, `PUT`, `PATCH` and `DELETE` give `405`.

---

## Active calls

The live channels of the current domain, and hanging one up. Each leg of a
call is a channel of its own, so a call between two phones is two entries
with the same `call_uuid`. Permission prefix: `call_active_`.

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/active_calls` | `call_active_view` |
| `GET` | `/v1/active_calls/{uuid}` | `call_active_view` |
| `DELETE` | `/v1/active_calls/{uuid}` | `call_active_view` and `call_active_hangup` |

The list is read from FreeSWITCH (`show channels`) on every request; nothing
is stored. A channel belongs to the domain when its dialplan context is the
domain or, while it is in the `public` context, when its presence id ends in
`@<domain>`. This is the rule the Active Calls page uses. Channels of other
domains are never returned, also not to users with `call_active_all`.

`limit` (1 to 500, default `50`) and `offset` are supported; `search` is not.

If the event socket is not connected, or FreeSWITCH does not answer, every
method gives `503` with code `switch_unavailable`.

### Fields

All values are strings, or `null` when empty.

| Field | Permission | Notes |
| --- | --- | --- |
| `uuid` | | The channel's UUID; use it in the path |
| `call_uuid` | | The same on both legs of a bridged call |
| `direction` | | `inbound` (towards the PBX) or `outbound` (from the PBX to a phone or trunk) |
| `created`, `created_epoch` | | When the channel started: server local time, and Unix time |
| `state` | | Channel state, for example `CS_EXECUTE`, `CS_EXCHANGE_MEDIA` |
| `call_state` | | `RINGING`, `EARLY`, `ACTIVE`, `HELD`, `HANGUP`, ... |
| `caller_id_name`, `caller_id_number` | | |
| `destination` | | The dialed number |
| `callee_name`, `callee_number` | | The other party, once known |
| `presence_id` | | `<extension>@<domain>` of the extension on this channel, when it has one |
| `context` | | Dialplan context |
| `name` | `call_active_profile` | Channel name, for example `sofia/internal/101@store.pbx.example.com` |
| `application`, `application_data` | `call_active_application` | The dialplan application that is running |
| `read_codec`, `read_rate`, `write_codec`, `write_rate` | `call_active_codec` | |
| `secure` | `call_active_secure` | Media encryption as FreeSWITCH reports it |

A field whose permission the user lacks is left out.

### List

```sh
curl "https://pbx.example.com/app/api/v1/active_calls" -H "Authorization: Bearer $KEY"
```

`200`

```json
{
  "data": [
    {
      "uuid": "6c1f7a52-0f4e-4f0c-9d55-0a4f4d7e8b21",
      "call_uuid": "6c1f7a52-0f4e-4f0c-9d55-0a4f4d7e8b21",
      "direction": "inbound",
      "created": "2026-11-27 12:04:11",
      "created_epoch": "1795867451",
      "state": "CS_EXECUTE",
      "call_state": "ACTIVE",
      "caller_id_name": "Front Desk",
      "caller_id_number": "101",
      "destination": "102",
      "callee_name": "Workshop",
      "callee_number": "102",
      "presence_id": "101@store.pbx.example.com",
      "context": "store.pbx.example.com",
      "name": "sofia/internal/101@store.pbx.example.com",
      "application": "bridge",
      "application_data": "user/102@store.pbx.example.com",
      "read_codec": "PCMU",
      "read_rate": "8000",
      "write_codec": "PCMU",
      "write_rate": "8000",
      "secure": null
    }
  ],
  "meta": {"total": 1, "limit": 50, "offset": 0}
}
```

With no calls in progress `data` is `[]`.

`GET /v1/active_calls/{uuid}` returns one channel, or `404` when no live
channel of this domain has that UUID (the call has ended, or it belongs to
another domain).

### Hang up

```sh
curl -X DELETE "https://pbx.example.com/app/api/v1/active_calls/6c1f7a52-0f4e-4f0c-9d55-0a4f4d7e8b21" \
  -H "Authorization: Bearer $KEY"
```

`204` when FreeSWITCH confirmed the hangup (`uuid_kill`). The UUID must be
a live channel of the current domain, otherwise `404` and nothing is sent to
FreeSWITCH. `404` is also returned when the call ended in between.

Hanging up one leg normally ends the whole call. Once it has ended the call
appears in [Call records](#call-records).

`POST`, `PUT` and `PATCH` give `405`. Eavesdrop, transfer, park and record
are not available.

---

## Calls

Click to call: the PBX rings an extension and, when it answers, sends that
call to a number through the domain's dialplan, exactly as if the extension
had dialed it (so outbound routes, call recording rules and so on apply).
Permission prefix: `click_to_call_`.

| Method | Path | Permission |
| --- | --- | --- |
| `POST` | `/v1/calls` | `click_to_call_view` and `click_to_call_call` |

There is nothing to list or fetch here: follow a call with
[Active calls](#active-calls) while it is live and find it in
[Call records](#call-records) afterwards. `GET`, `PUT`, `PATCH` and `DELETE`
give `405`; to end a call use `DELETE /v1/active_calls/{uuid}`.

### Fields

| Field | Type | Notes |
| --- | --- | --- |
| `source` | string | Required. The number (or number alias) of an enabled extension in the current domain. Its phones ring first. |
| `destination` | string | Required. The number to call once the source answers: digits, `*` and `#`, with an optional leading `+`; 32 characters at most. An extension, a ring group or an outside number. |
| `auto_answer` | boolean | Ask the source phone to answer by itself (speakerphone or headset). Default `false`. The phone must allow it. |
| `caller_id_name` | string | What the source phone shows while it rings. Letters, digits and `+ * # . _ -`, no spaces, 32 at most. Default: the destination. |
| `caller_id_number` | string | The same for the number. Digits, `*`, `#`, optional leading `+`. Default: the destination. |
| `timeout` | integer | Seconds to ring the source before giving up, 5 to 120. Default `60`. |
| `ringback` | string | What the source hears while the destination rings: `us-ring` (default), `uk-ring`, `fr-ring`, `pt-ring`, `rs-ring`, `it-ring`, `de-ring` or `music`. |

Anything else is refused with `422`. Apart from trimming spaces at the ends,
no value is rewritten to make it fit (the GUI strips brackets, dots and
dashes from numbers; the API does not). `caller_id_name` and `caller_id_number` only change what the
source phone displays. The caller ID the destination sees is decided by the
dialplan and the outbound route, as for any call from that extension.

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/calls?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{"source": "101", "destination": "+15105550100", "auto_answer": true, "timeout": 30}'
```

`201`

```json
{
  "data": {
    "uuid": "0d0f3c6e-2a58-4b0e-9c57-3c1f0c6f9a44",
    "source": "101",
    "destination": "+15105550100",
    "direction": "outbound",
    "context": "store.pbx.example.com",
    "auto_answer": true,
    "caller_id_name": "+15105550100",
    "caller_id_number": "+15105550100",
    "timeout": 30,
    "ringback": "us-ring",
    "status": "+OK Job-UUID: 5b0c9a0e-7d0b-4c59-a8c5-2f4e6a1d3b77",
    "job_uuid": "5b0c9a0e-7d0b-4c59-a8c5-2f4e6a1d3b77"
  }
}
```

- `uuid` is the UUID of the channel to the source extension. Use it with
  `GET` or `DELETE /v1/active_calls/{uuid}`, and later as
  `/v1/call_records/{uuid}`.
- `status` is FreeSWITCH's reply to the command. The call is started in the
  background, so `201` means FreeSWITCH accepted the request, **not** that
  a phone rang or anyone answered. If the extension has no registered
  phone, is busy or does not answer within `timeout`, the call simply never
  appears in active calls.
- `direction` is `local` when the destination is an extension of the
  domain, otherwise `outbound`. `context` is the source extension's context.

### Errors

| Status | `code` | When |
| --- | --- | --- |
| `422` | `validation_failed` | A field is missing or has a character that is not allowed; `source` is not an extension of the domain or is disabled |
| `409` | `unsupported` | The extension's number or context, or the domain name, has characters that cannot be used safely in the command |
| `502` | `switch_error` | FreeSWITCH refused the command; the message has its reply |
| `503` | `switch_unavailable` | The event socket is not connected or did not answer |

Not available: recording the call from the request (`rec` in the GUI), SIP
URI destinations, and an outside number as the source.

---

## Worked example: a complete tenant

Two phones that ring together on one inbound number, with outbound calling
through the tenant's own trunk. Create things in this order; later steps
refer to earlier ones.

```sh
API=https://pbx.example.com/app/api/v1
AUTH="Authorization: Bearer $KEY"       # a superadmin's key
NAME=store.pbx.example.com

# 1. The domain. Note domain_uuid in the response.
curl -X POST $API/domains -H "$AUTH" \
  -d '{"domain_name": "'$NAME'", "domain_description": "Example Store"}'
Q="?domain_uuid=7b1c1f0e-6f0a-4d3e-9a51-0c2c8d2f4a10"

# 2. Extensions, each with a voicemail box.
curl -X POST "$API/extensions$Q" -H "$AUTH" -d '{"extension": "101",
  "effective_caller_id_name": "Front Desk", "effective_caller_id_number": "101",
  "outbound_caller_id_name": "Example Store", "outbound_caller_id_number": "+15105550100",
  "emergency_caller_id_name": "Example Store", "emergency_caller_id_number": "+15105550100"}'
curl -X POST "$API/extensions$Q" -H "$AUTH" -d '{"extension": "102",
  "effective_caller_id_name": "Back Office", "effective_caller_id_number": "102",
  "outbound_caller_id_name": "Example Store", "outbound_caller_id_number": "+15105550100",
  "emergency_caller_id_name": "Example Store", "emergency_caller_id_number": "+15105550100"}'

# 3. Phones. Each line picks up its extension's SIP password.
curl -X POST "$API/devices$Q" -H "$AUTH" -d '{"device_address": "80:5E:C0:12:34:56",
  "device_template": "yealink/t27g", "lines": [{"extension": "101"}]}'
curl -X POST "$API/devices$Q" -H "$AUTH" -d '{"device_address": "80:5E:C0:65:43:21",
  "device_template": "yealink/t85w", "lines": [{"extension": "102"}]}'

# 4. A ring group that rings both, then goes to 101's voicemail.
curl -X POST "$API/ring_groups$Q" -H "$AUTH" -d '{"ring_group_name": "Main",
  "ring_group_extension": "6000", "timeout_action": "transfer:*99101 XML '$NAME'",
  "destinations": [{"destination_number": "101"}, {"destination_number": "102"}]}'

# 5. The trunk. Note gateway_uuid in the response.
curl -X POST "$API/gateways$Q" -H "$AUTH" \
  -d '{"gateway": "store-twilio", "proxy": "example-store.pstn.twilio.com"}'
GW=a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d

# 6. The inbound number, sent to the ring group.
curl -X POST "$API/destinations$Q" -H "$AUTH" -d '{"destination_number": "+15105550100",
  "destination_actions": [{"destination_app": "transfer", "destination_data": "6000 XML '$NAME'"}]}'

# 7. Outbound routes through the tenant's trunk.
curl -X POST "$API/outbound_routes$Q" -H "$AUTH" -d '{"gateway_uuid": "'$GW'",
  "dialplan_expression": "^\\+?1?([2-9]\\d{9})$", "prefix_number": "+1"}'
curl -X POST "$API/outbound_routes$Q" -H "$AUTH" -d '{"gateway_uuid": "'$GW'",
  "dialplan_expression": "^(911|933)$", "emergency": true, "dialplan_description": "Emergency"}'
```

Outside the API: point the domain name at the server, make sure the TLS
certificate covers it, point the carrier's inbound number at the PBX, and
allow the PBX's address on the carrier side.

---

## Not covered by v1

- Recordings and music on hold (uploading audio), phrases, and creating
  greetings from text.
- Groups and permissions themselves (users can be put in existing groups).
- Contacts, user settings, passkeys and two-factor secrets.
- Default and domain settings.
- Sending faxes, the fax queue and received fax files.
- Voicemail messages and greetings.
- Conference users, sessions and recordings.
- Call recordings (listing or downloading) and call record details beyond
  the summary columns.
- Bridges, call block, call broadcast, paging, follow me and call forward
  settings on extensions.
- Number ranges and patterns on destinations; the enum, freetdm and xmpp
  outbound route types.
- Gateways on installs that load them from XML files (the
  `switch > sip_profiles` setting).

Each section above, and the comment at the top of each class in
`resources/classes`, lists what that resource leaves out.
