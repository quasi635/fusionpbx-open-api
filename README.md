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

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/v1` | |
| GET | `/v1/extensions` | `extension_view` |
| POST | `/v1/extensions` | `extension_add` |
| GET | `/v1/extensions/{uuid}` | `extension_view` |
| PUT, PATCH | `/v1/extensions/{uuid}` | `extension_edit` |
| DELETE | `/v1/extensions/{uuid}` | `extension_delete` |

List parameters: `limit` (default 50, max 500), `offset`, `search`, `enabled`.

Individual fields need the same permission the GUI asks for (for example
`password` needs `extension_password`); see `api_extensions::fields`.

```sh
curl -X POST https://pbx.example.com/app/api/v1/extensions \
  -H "Authorization: Bearer <api key>" \
  -d '{"extension": "1001", "effective_caller_id_name": "Front Desk"}'
```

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

## Not yet covered by the extensions endpoint

The voicemail box, user assignment and device lines that the GUI can create
together with an extension. Deleting an extension leaves its voicemail box.
