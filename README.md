# FusionPBX REST API

A stateless JSON API for FusionPBX, packaged as a standard FusionPBX app.
It changes no core files.

## Install

```sh
cd /var/www/fusionpbx/app
git clone <this repo> api
cd /var/www/fusionpbx
php core/upgrade/upgrade.php --permissions   # registers the api_access permission
```

The stock FusionPBX nginx config already routes `/app/api/...` to this app
(the `#REST api` rewrite rule).

## Authentication

1. Give the user's group the `api_access` permission (superadmin has it by
   default after the step above).
2. Set an API key on the user (Accounts > Users > edit > API Key).
3. Send the key in a header:

```sh
curl https://pbx.example.com/app/api/v1/extensions \
  -H "Authorization: Bearer <api key>"
```

`X-API-Key: <api key>` also works. The key is not accepted in the query string.

A request runs as the key's user: same domain and same permissions as in the
GUI. Users with the `domain_select` permission can add `?domain_uuid=<uuid>`
to work in another domain.

## Endpoints

The full specification, with every field and an example for each call, is in
[docs/API.md](docs/API.md).

Every resource supports `GET /v1/<resource>` (list, with `limit`, `offset`
and usually `search`) and `GET /v1/<resource>/{uuid}`. Writes:

| Resource | POST | PUT/PATCH | DELETE | Permission prefix |
| --- | --- | --- | --- | --- |
| `domains` | yes | description, enabled | no | `domain_` (`domain_all` to see other domains) |
| `extensions` | yes | yes | yes | `extension_` |
| `voicemails` | no (made with the extension) | yes | no (removed with the extension) | `voicemail_` + `voicemail_domain` |
| `devices` | yes | yes | yes | `device_` + `device_domain_all` |
| `ring_groups` | yes | yes | yes | `ring_group_` |
| `destinations` | yes | yes | yes | `destination_` |
| `gateways` | yes | yes | yes | `gateway_` |
| `outbound_routes` | yes | order, enabled, description | yes | `outbound_route_` |

Each action needs `<prefix>view`, `add`, `edit` or `delete`. Individual
fields need the same permission the GUI asks for (for example an extension's
`password` needs `extension_password`); see the `fields` constant at the top
of each class in `resources/classes`, which is also the list of accepted
fields.

`PUT` and `PATCH` are the same: only the fields that are sent are changed.
Nested lists (`lines`, `destinations`, `destination_actions`) are replaced as
a whole when sent.

## Setting up a tenant

Create the domain with a superadmin key, then pass its `domain_uuid` on
every later call (`K` is the `Authorization: Bearer <api key>` header).

```sh
API=https://pbx.example.com/app/api/v1

# 1. domain (also imports the default dialplans)
curl -X POST $API/domains -H "$K" -d '{"domain_name": "store.pbx.example.com", "domain_description": "Store"}'
Q="?domain_uuid=<domain_uuid from the response>"

# 2. extensions; each gets a voicemail box, the response has both passwords
curl -X POST "$API/extensions$Q" -H "$K" -d '{"extension": "101", "effective_caller_id_name": "Front Desk",
  "outbound_caller_id_number": "+15105550100", "voicemail": {"voicemail_mail_to": "store@example.com"}}'

# 3. phones; a line takes its SIP user and password from the extension
curl -X POST "$API/devices$Q" -H "$K" -d '{"device_address": "80:5E:C0:12:34:56",
  "device_template": "yealink/t27g", "lines": [{"extension": "101"}]}'

# 4. ring group
curl -X POST "$API/ring_groups$Q" -H "$K" -d '{"ring_group_name": "Main", "ring_group_extension": "6000",
  "destinations": [{"destination_number": "101"}, {"destination_number": "102"}]}'

# 5. trunk
curl -X POST "$API/gateways$Q" -H "$K" -d '{"gateway": "store-twilio", "proxy": "example.pstn.twilio.com"}'

# 6. inbound number -> ring group
curl -X POST "$API/destinations$Q" -H "$K" -d '{"destination_number": "+15105550100",
  "destination_actions": [{"destination_app": "transfer", "destination_data": "6000 XML store.pbx.example.com"}]}'

# 7. outbound routes through the tenant's trunk
curl -X POST "$API/outbound_routes$Q" -H "$K" -d '{"gateway_uuid": "<gateway_uuid>",
  "dialplan_expression": "^\\+?1?([2-9]\\d{9})$", "prefix_number": "+1"}'
curl -X POST "$API/outbound_routes$Q" -H "$K" -d '{"gateway_uuid": "<gateway_uuid>",
  "dialplan_expression": "^(911|933)$", "emergency": true, "dialplan_description": "Emergency"}'
```

Notes:

- A destination action must be something the GUI would offer in its
  destination list for that domain, such as an extension, ring group or
  voicemail box that already exists. Create the target first.
- An inbound number and a device MAC address can each be used only once
  across all domains.
- The domain name must resolve to the server and be covered by its TLS
  certificate before phones can register or provision.

## Responses

```json
{"data": {...}}
{"data": [...], "meta": {"total": 12, "limit": 50, "offset": 0}}
{"error": {"code": "validation_failed", "message": "...", "details": {...}}}
```

## Adding a resource

1. Create `resources/classes/api_<name>.php` with a class that extends
   `api_resource` and overrides `index`, `show`, `create`, `update`, `delete`
   as needed. `api_extensions.php` is the reference.
2. Register it in `api_router::resources`.

Write through `$this->save()` so FusionPBX enforces permissions and records
the change, then do whatever the matching GUI page does after saving (clear
the cache, reload over the event socket), or FreeSWITCH will not see it.

## Not covered

- Renaming or deleting a domain.
- Users and assigning them to extensions, devices or ring groups.
- Device keys, settings and profiles.
- IVR menus, time conditions, call flows, fax.
- On destinations: caller ID conditions, number ranges, custom ringback.
- On outbound routes: alternate gateways and PIN numbers.
- Gateways on installs that load them from XML files (the
  `switch > sip_profiles` setting).

Each class comment in `resources/classes` lists what that resource leaves out.
