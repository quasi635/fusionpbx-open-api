# FusionPBX REST API — Specification (v1)

A JSON API for creating tenants (domains) on FusionPBX and setting up a phone
system in each one.

- [Conventions](#conventions)
- [Errors](#errors)
- [API root](#api-root)
- [Domains](#domains)
- [Extensions](#extensions)
- [Voicemails](#voicemails)
- [Devices](#devices)
- [Ring groups](#ring-groups)
- [Destinations](#destinations) (inbound numbers)
- [Gateways](#gateways) (trunks)
- [Outbound routes](#outbound-routes)
- [Worked example: a complete tenant](#worked-example-a-complete-tenant)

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
- Nested lists (`lines`, `destinations`, `destination_actions`) are replaced
  as a whole when sent, and left alone when omitted.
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
| `search` | | Case-insensitive match on the resource's main text fields. Not on `outbound_routes`. |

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
    "resources": ["domains", "extensions", "voicemails", "devices", "ring_groups", "destinations", "gateways", "outbound_routes"]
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

Deleting and renaming a domain are not available through the API.

### Fields

| Field | Type | Create | Update | Notes |
| --- | --- | --- | --- | --- |
| `domain_name` | string | required | cannot change | A host name, stored in lower case. Must be unique. |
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
| an object | A voicemail box is created with these [voicemail fields](#fields-2) |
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
to extensions. Permission prefix: `device_`; every action also needs
`device_domain_all` (or `device_all`).

| Method | Path | Permission |
| --- | --- | --- |
| `GET` | `/v1/devices` | `device_view` |
| `GET` | `/v1/devices/{uuid}` | `device_view` |
| `POST` | `/v1/devices` | `device_add` (and `device_line_add` for lines) |
| `PUT`/`PATCH` | `/v1/devices/{uuid}` | `device_edit` (and `device_line_add`, `device_line_delete` to replace lines) |
| `DELETE` | `/v1/devices/{uuid}` | `device_delete` |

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
| `lines` | list | | See below |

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

### Create

```sh
curl -X POST "https://pbx.example.com/app/api/v1/devices?domain_uuid=$DOMAIN" \
  -H "Authorization: Bearer $KEY" \
  -d '{
    "device_address": "80:5E:C0:12:34:56",
    "device_template": "yealink/t27g",
    "lines": [{"extension": "101", "sip_transport": "udp"}]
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

`"lines": []` removes every line.

### Delete

`204`. Removes the device with its lines, keys and settings.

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

## Destinations

An inbound destination is a phone number (DID) and where calls to it go.
Permission prefix: `destination_`. Only inbound destinations are handled.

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
| `destination_actions` | list | | Where the call goes; see below |
| `destination_caller_id_name`, `destination_caller_id_number` | string | same as field name | Caller ID for calls out from this number |
| `destination_cid_name_prefix` | string | `destination_cid_name_prefix` | Text put before the caller's name on phones |
| `destination_hold_music` | string | `destination_hold_music` | |
| `destination_record` | boolean | `destination_record` | Record calls to this number. Default `false`. |
| `destination_accountcode` | string | `destination_accountcode` | |
| `destination_order` | integer | | 0 to 999. Default `100`. |
| `destination_enabled` | boolean | | Default `true` |
| `destination_description` | string | | |

Read-only: `destination_uuid`, `domain_uuid`, `dialplan_uuid`,
`destination_type` (`inbound`), `destination_context` (`public`),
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
on the destination in the GUI that the API does not handle (caller ID
conditions, fax detection, custom ringback) are dropped from the dialplan by
an API update.

### Delete

`204`. Removes the destination and its dialplan.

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
| `gateway_uuid` | string | required | no | A gateway in the current domain |
| `dialplan_expression` | string | required | no | A regular expression matched against the dialed number. It must contain a `(group)`: the part of the number inside it is what is sent to the gateway. |
| `prefix_number` | string | optional | no | Digits, optionally starting with `+`, put in front of the captured part |
| `emergency` | boolean | default `false` | no | Use the extension's emergency caller ID instead of its outbound caller ID |
| `limit` | integer | optional | no | Maximum simultaneous outbound calls for the domain on this route |
| `toll_allow` | string | optional | no | Only extensions whose `toll_allow` matches may use the route |
| `dialplan_order` | integer | default `100` | yes | 100 to 300. Lower runs first; give narrower routes (such as 911) a lower number than broad ones. |
| `dialplan_enabled` | boolean | default `true` | yes | |
| `dialplan_description` | string | optional | yes | |

Read-only: `dialplan_uuid` (the route's id), `domain_uuid`, `dialplan_name`
(`<gateway name>.<expression letters and digits>`), `dialplan_context`,
`bridges` (where calls are sent), `gateway_uuids`, `insert_date`,
`update_date`.

To change a route's gateway or expression, delete it and create a new one.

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

- Renaming or deleting a domain.
- Users, and assigning them to extensions, devices or ring groups.
- Device keys, settings and profiles.
- IVR menus, time conditions, call flows, fax, conferences, call centers.
- Call records and live call control.
- On destinations: outbound and local destinations, caller ID conditions,
  number ranges, fax detection, custom ringback.
- On ring groups: greetings, call forwarding, missed call notifications.
- On outbound routes: alternate gateways, PIN numbers, routes to anything
  other than a gateway.
