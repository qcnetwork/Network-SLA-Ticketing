# REST API (v1)

Base URL: `https://<domain>/api/v1`. Every request sends `Authorization: Bearer <token>` and `Accept: application/json`.
Tokens come from `CUSTOMER_API_TOKENS` (read) and `CUSTOMER_API_WRITE_TOKENS` (read + write) in `.env`, comma-separated,
at least 32 characters each (`php -r "echo bin2hex(random_bytes(24));"`). Limit: 120 requests per minute.

Lists are paged: `?page=`, `?per_page=` (1–500, default 100), response `{ data, meta: {page, per_page, total, last_page}, links: {next, prev} }`.
Errors: 401 bad token, 403 read-only token on a write, 404 not found, 422 bad filter.

| Method | Path | Filters / notes |
|---|---|---|
| GET | `/customers` | `q`, `updated_since`, `has_location`, `olt`, `odp` |
| GET | `/customers/{id}` | |
| PATCH | `/customers/{id}/network`, `/customers/network` | write token; OLT/ODC/ODP/port |
| GET | `/tickets` | `kind` (GANGGUAN/PSB), `status`, `open` (1/0), `customer_id`, `incident`, `q`, `created_from`, `created_to`, `updated_since` |
| GET | `/tickets/{number}` | adds `notes` and `history` |
| GET | `/incidents` | `status` (AKTIF/PERBAIKAN/SELESAI), `open`, `updated_since` |
| GET | `/incidents/{number}` | adds `tickets` and `updates` |
| GET | `/inventory/categories` | |
| GET | `/inventory/items` | `q`, `category`, `active`, `low=1`, `updated_since`; stock in main warehouse and with technicians |
| GET | `/inventory/items/{code}` | adds stock per warehouse |
| GET | `/inventory/warehouses` | every warehouse with what it holds |
| GET | `/reference/ticket-statuses` | value, label, kind, is_final |
| GET | `/reference/ticket-categories` | |
| GET | `/reference/packages` | |

To keep a copy in sync, store the time of the last pull and request `?updated_since=<that time>` next time.

```bash
curl -H "Authorization: Bearer $TOKEN" -H "Accept: application/json" \
  "https://<domain>/api/v1/tickets?open=1&kind=GANGGUAN"
```
